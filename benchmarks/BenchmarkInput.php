<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use JsonException;
use RuntimeException;

/** Read bounded comparison data from standard input, never from caller-selected paths. */
final class BenchmarkInput
{
    private const int MAX_BYTES = 1_048_576;

    /**
     * @return array<array-key, mixed>
     * @throws \RuntimeException
     */
    public static function decode(string $json): array
    {
        if (strlen($json) > self::MAX_BYTES) {
            throw new RuntimeException('Benchmark comparison input exceeds its size limit.');
        }

        try {
            $payload = json_decode($json, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new RuntimeException('Invalid benchmark comparison JSON.', previous: $exception);
        }
        if (!is_array($payload) || array_is_list($payload)) {
            throw new RuntimeException('Benchmark comparison input must be a JSON object.');
        }

        return $payload;
    }

    /**
     * @param array<array-key, mixed> $payload
     * @return non-empty-list<mixed>
     * @throws \RuntimeException
     */
    public static function group(array $payload, string $name): array
    {
        $samples = $payload[$name] ?? null;
        if (!is_array($samples) || !array_is_list($samples) || $samples === []) {
            throw new RuntimeException("Benchmark comparison group '{$name}' must be a non-empty list.");
        }

        return $samples;
    }

    /** @throws \RuntimeException */
    public static function mode(mixed $mode): string
    {
        return match ($mode) {
            'dynamic' => 'dynamic',
            'production' => 'production',
            'hybrid' => 'hybrid',
            default => throw new RuntimeException('Invalid benchmark execution mode.'),
        };
    }

    /** @throws \RuntimeException */
    public static function phpVersion(mixed $version): string
    {
        if (!is_string($version) || preg_match('/^[0-9]+\.[0-9]+\.[0-9]+[A-Za-z0-9.+~-]*$/D', $version) !== 1) {
            throw new RuntimeException('Invalid benchmark PHP version.');
        }

        return $version;
    }

    /**
     * @return array<array-key, mixed>
     * @throws \RuntimeException
     */
    public static function read(): array
    {
        $json = stream_get_contents(STDIN, self::MAX_BYTES + 1);
        if (!is_string($json)) {
            throw new RuntimeException('Unable to read benchmark comparison input.');
        }

        return self::decode($json);
    }
}
