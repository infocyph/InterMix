<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Support;

use Closure;
use DateTimeImmutable;

final class DebugTracer
{
    private const int ACTIVE_SPAN_LIMIT = 256;

    private const int CONTEXT_FIELD_LIMIT = 16;

    private const int CONTEXT_KEY_BYTES = 64;

    private const int CONTEXT_VALUE_BYTES = 192;

    private const int EDGE_LIMIT = 4096;

    private const int ENTRY_LIMIT = 4096;

    private const int LABEL_BYTES = 512;

    /**
     * @var array<string, array{
     *   startNs: int,
     *   memStart: int,
     *   name: string,
     *   level: TraceLevelEnum,
     *   context: array<int|string, mixed>,
     *   depth: int
     * }>
     */
    private array $activeSpans = [];

    private int $droppedEdges = 0;

    private int $droppedEntries = 0;

    private int $droppedSpans = 0;

    private bool $enabled;

    /** @var TraceEntry[] */
    private array $entries = [];

    /** @var array<string, array{from:string,to:string,type:string,count:int}> */
    private array $graphEdges = [];

    private int $seq = 0;

    /**
     * Initialize disabled or caller-selected tracing with an optional enabled-state listener.
     */
    public function __construct(
        private TraceLevelEnum $level = TraceLevelEnum::Off,
        private bool $captureLocation = false,
        private readonly ?Closure $stateListener = null,
    ) {
        $this->enabled = $this->level !== TraceLevelEnum::Off;
    }

    /* ----------  spans  -------------------------------------------------- */

    /**
     * Start a level-filtered span and return its completion callback; disabled tracing returns a
     * no-op callback.
     *
     * @param array<int|string, mixed> $context
     */
    public function beginSpan(
        string $name,
        TraceLevelEnum $lvl = TraceLevelEnum::Node,
        #[\SensitiveParameter]
        array $context = [],
    ): Closure {
        if (!$this->enabled || $lvl->value > $this->level->value) {
            return static fn(): null => null;
        }
        if (count($this->activeSpans) >= self::ACTIVE_SPAN_LIMIT) {
            ++$this->droppedSpans;

            return static fn(): null => null;
        }
        $id = 's' . dechex(++$this->seq);
        $depth = \count($this->activeSpans);
        $name = self::boundedText($name, self::LABEL_BYTES);
        $context = self::safeContext($context);

        $this->activeSpans[$id] = [
            'startNs' => (int) hrtime(true),
            'memStart' => memory_get_usage(),
            'name' => $name,
            'level' => $lvl,
            'context' => $context,
            'depth' => $depth,
        ];

        $this->push("▶ start: {$name}", $lvl, ['span_id' => $id, 'depth' => $depth] + $context);

        return function () use ($id): void {
            $this->endSpan($id, $this->activeSpans[$id]['context'] ?? []);
        };
    }

    /**
     * Discard all retained data and invalidate outstanding completion callbacks.
     */
    public function clear(): self
    {
        $this->entries = [];
        $this->activeSpans = [];
        $this->graphEdges = [];
        $this->droppedEntries = 0;
        $this->droppedSpans = 0;
        $this->droppedEdges = 0;

        return $this;
    }

    /**
     * Export dependency graph.
     *
     * @return array{
     *     nodes: array<int, string>,
     *     edges: array<int, array{from:string,to:string,type:string,count:int}>
     * }
     */
    public function dependencyGraph(bool $clear = false): array
    {
        $this->closeActiveSpans();
        $edges = array_values($this->graphEdges);
        $nodes = [];

        foreach ($edges as $edge) {
            $nodes[$edge['from']] = $edge['from'];
            $nodes[$edge['to']] = $edge['to'];
        }

        $graph = [
            'nodes' => array_values($nodes),
            'edges' => $edges,
        ];

        if ($clear) {
            $this->graphEdges = [];
            $this->droppedEdges = 0;
        }

        return $graph;
    }

    /**
     * Finish an active span with additional context; unknown or absent span identifiers are
     * ignored.
     *
     * @param array<int|string, mixed> $context
     */
    public function endSpan(?string $spanId, #[\SensitiveParameter] array $context = []): void
    {
        if ($spanId === null) {
            return;
        }
        if (!isset($this->activeSpans[$spanId])) {
            return;
        }

        $span = $this->activeSpans[$spanId];
        unset($this->activeSpans[$spanId]);

        $durationUs = intdiv(hrtime(true) - $span['startNs'], 1000);
        $memDeltaKb = round((memory_get_usage() - $span['memStart']) / 1024, 1);

        $this->push(
            "◀ end: {$span['name']}",
            $span['level'],
            [
                'span_id' => $spanId,
                'us' => $durationUs,
                'mem_kb' => $memDeltaKb,
                'depth' => $span['depth'],
            ] + $context,
        );
    }

    /* ----------  access / export  --------------------------------------- */

    /**
     * Finish pending spans and expose the recorded entries without clearing the buffer.
     *
     * @return TraceEntry[]
     */
    public function getEntries(): array
    {
        $this->closeActiveSpans();

        return $this->entries;
    }

    /**
     * Format & clear the log via custom callback.
     */
    public function getFormatted(callable $formatter): mixed
    {
        $this->closeActiveSpans();
        $out = $formatter($this->entries);
        $this->clear();

        return $out;
    }

    /**
     * Check whether new trace entries include caller locations.
     */
    public function isCaptureLocationEnabled(): bool
    {
        return $this->captureLocation;
    }

    /**
     * Check whether the current level records any resolution events.
     */
    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    /* --------------------------------------------------------------------- */

    /**
     * Expose the effective verbosity used to filter subsequent events.
     */
    public function level(): TraceLevelEnum
    {
        return $this->level;
    }

    /* --------------------------------------------------------------------- */

    /**
     * Record an event only when its verbosity is enabled.
     *
     * @param array<int|string, mixed> $context
     */
    public function push(
        string $message,
        TraceLevelEnum $lvl = TraceLevelEnum::Node,
        #[\SensitiveParameter]
        array $context = [],
    ): void {
        if (!$this->enabled || $lvl->value > $this->level->value) {
            return;
        }

        if (count($this->entries) >= self::ENTRY_LIMIT) {
            ++$this->droppedEntries;

            return;
        }

        [$file, $line] = $this->captureLocation
            ? (function (): array {
                $bt = debug_backtrace(DEBUG_BACKTRACE_IGNORE_ARGS, 2)[1] ?? [];
                $file = $bt['file'] ?? null;
                $line = $bt['line'] ?? 0;

                return [$file, $line];
            })()
            : [null, 0];

        $this->entries[] = new TraceEntry(
            $lvl,
            self::boundedText($message, self::LABEL_BYTES),
            self::safeContext($context) + ['mem_kb' => round(memory_get_usage() / 1024, 1)],
            new DateTimeImmutable(),
            $file,
            $line,
            memory_get_usage(),
            (int) hrtime(true),
        );
    }

    /**
     * Record a dependency edge for later graph export.
     */
    public function recordDependency(string $from, string $to, string $type = 'service'): void
    {
        if (!$this->enabled || $from === '' || $to === '') {
            return;
        }

        if (max(strlen($from), strlen($to), strlen($type)) > self::LABEL_BYTES) {
            ++$this->droppedEdges;

            return;
        }

        $edgeKey = strlen($type) . ':' . $type . strlen($from) . ':' . $from . $to;
        if (isset($this->graphEdges[$edgeKey])) {
            ++$this->graphEdges[$edgeKey]['count'];

            return;
        }
        if (count($this->graphEdges) >= self::EDGE_LIMIT) {
            ++$this->droppedEdges;

            return;
        }

        $this->graphEdges[$edgeKey] = [
            'from' => $from,
            'to' => $to,
            'type' => $type,
            'count' => 1,
        ];
    }

    /**
     * Inspect retention and dropped-event counts without closing spans or clearing the trace.
     *
     * @return array{entries: int, edges: int, active_spans: int, dropped_entries: int, dropped_edges: int, dropped_spans: int}
     */
    public function retentionStats(): array
    {
        return [
            'entries' => count($this->entries),
            'edges' => count($this->graphEdges),
            'active_spans' => count($this->activeSpans),
            'dropped_entries' => $this->droppedEntries,
            'dropped_edges' => $this->droppedEdges,
            'dropped_spans' => $this->droppedSpans,
        ];
    }

    /**
     * Toggle caller-location capture for subsequently recorded entries.
     */
    public function setCaptureLocation(bool $enabled): self
    {
        $this->captureLocation = $enabled;

        return $this;
    }

    /**
     * Change event verbosity and notify the enabled-state listener.
     */
    public function setLevel(TraceLevelEnum $level): self
    {
        $this->level = $level;
        $this->enabled = $level !== TraceLevelEnum::Off;
        if ($this->stateListener instanceof Closure) {
            ($this->stateListener)($this->enabled);
        }

        return $this;
    }

    /* ----- built-in formatters ------------------------------------------ */

    /**
     * Finish pending spans, export event timing in microseconds and clear the trace buffer.
     *
     * @return array<int, array{
     *   ts: string,
     *   level: string,
     *   msg: string,
     *   ctx: array<int|string, mixed>,
     *   file: ?string,
     *   line: int,
     *   Δus: int
     * }>
     */
    public function toArray(): array
    {
        $this->closeActiveSpans();
        $out = [];
        $previous = null;

        foreach ($this->entries as $entry) {
            $out[] = [
                'ts' => $entry->timestamp->format('c'),
                'level' => $entry->level->name,
                'msg' => $entry->message,
                'ctx' => $entry->context,
                'file' => $entry->file,
                'line' => $entry->line,
                'Δus' => $previous === null
                    ? 0
                    : intdiv($entry->hrtime - $previous->hrtime, 1000),
            ];
            $previous = $entry;
        }

        $this->clear();

        return $out;
    }

    /**
     * Simple colourised CLI dump (clears after use).
     */
    public function toCli(): string
    {
        $this->closeActiveSpans();
        $palette = [
            TraceLevelEnum::Verbose->value => "\033[2m",
            TraceLevelEnum::Node->value => "\033[36m",
            TraceLevelEnum::Info->value => "\033[32m",
            TraceLevelEnum::Warn->value => "\033[33m",
            TraceLevelEnum::Error->value => "\033[31m",
        ];
        $out = '';
        foreach ($this->entries as $entry) {
            $color = $palette[$entry->level->value] ?? '';
            $timestamp = $entry->timestamp->format('H:i:s.v');
            $out .= sprintf(
                "%s[%s] %-7s %s\033[0m\n",
                $color,
                $timestamp,
                $entry->level->name,
                $entry->message,
            );
        }

        $this->clear();

        return $out;
    }

    private static function boundedText(string $text, int $limit): string
    {
        return preg_replace('/[\x00-\x1f\x7f]/', ' ', substr($text, 0, $limit)) ?? '';
    }

    /**
     * @param array<int|string, mixed> $context
     * @return array<int|string, scalar|null>
     */
    private static function safeContext(#[\SensitiveParameter] array $context): array
    {
        $retained = [];
        foreach (array_slice($context, 0, self::CONTEXT_FIELD_LIMIT, true) as $key => $value) {
            if (is_string($key) && strlen($key) > self::CONTEXT_KEY_BYTES) {
                continue;
            }

            $retained[$key] = match (true) {
                is_string($key) && preg_match('/token|secret|pass(?:word|phrase)|authori[sz]ation|cookie|api[_.-]?key/i', $key) === 1 => '[redacted]',
                is_string($value) => self::boundedText($value, self::CONTEXT_VALUE_BYTES),
                $value === null || is_scalar($value) => $value,
                default => '[' . self::boundedText(get_debug_type($value), self::CONTEXT_VALUE_BYTES - 2) . ']',
            };
        }

        return $retained;
    }

    private function closeActiveSpans(): void
    {
        foreach (array_keys($this->activeSpans) as $spanId) {
            $this->endSpan($spanId, ['auto_close' => true]);
        }
    }
}
