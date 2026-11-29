<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use RuntimeException;

/**
 * @phpstan-type HostAcceptanceResult array{php: string, mode: string, concurrency: int, duration_seconds: float, successful: int, unexpected_failures: int, wrong_outputs: int, rps: float, rpm: float, p99_ms: float, rss_peak_bytes: int, php_memory_peak_bytes: int, soak: bool, expected_failures: int, expected_cancellations: int, idle_windows: int, rss_growth_bytes: int, php_memory_growth_bytes: int}
 * @psalm-type HostAcceptanceResult = array{php: string, mode: string, concurrency: int, duration_seconds: float, successful: int, unexpected_failures: int, wrong_outputs: int, rps: float, rpm: float, p99_ms: float, rss_peak_bytes: int, php_memory_peak_bytes: int, soak: bool, expected_failures: int, expected_cancellations: int, idle_windows: int, rss_growth_bytes: int, php_memory_growth_bytes: int}
 */
final class HostAcceptanceCompare
{
    /**
     * @param list<string> $arguments
     * @throws \RuntimeException
     */
    public static function main(array $arguments): void
    {
        $soak = self::option($arguments, 'assert-soak');
        if ($soak !== null) {
            self::assertSoak(
                self::read($soak),
                self::floatOption($arguments, 'max-rss-growth-mb', 8.0),
                self::floatOption($arguments, 'max-php-growth-mb', 4.0),
            );

            return;
        }

        $baseline = self::readMany(self::requiredOption($arguments, 'baseline'));
        $current = self::readMany(self::requiredOption($arguments, 'current'));
        $baselineLong = self::readMany(self::requiredOption($arguments, 'baseline-long'));
        $currentLong = self::readMany(self::requiredOption($arguments, 'current-long'));

        self::assertComparable($baseline, $current, $baselineLong, $currentLong);
        self::assertCorrect($baseline);
        self::assertCorrect($current);
        self::assertCorrect([...$baselineLong, ...$currentLong]);
        self::assertLongDuration($baselineLong, $currentLong);

        $baselineRps = self::median(array_column($baseline, 'rps'));
        $currentRps = self::median(array_column($current, 'rps'));
        $pairRegressions = [];
        foreach ($baseline as $index => $baselineResult) {
            $baselinePairRps = $baselineResult['rps'];
            $currentPairRps = $current[$index]['rps'];
            $pairRegressions[] = (($baselinePairRps / max($currentPairRps, 0.000001)) - 1.0) * 100.0;
        }
        $regression = self::median($pairRegressions);

        $longRegressions = [];
        foreach ($baselineLong as $index => $baselineLongResult) {
            $baselineLongRps = $baselineLongResult['rps'];
            $currentLongRps = $currentLong[$index]['rps'];
            $longRegressions[] = (($baselineLongRps / max($currentLongRps, 0.000001)) - 1.0) * 100.0;
        }
        $longRegression = self::median($longRegressions);
        $baselineLongRps = self::median(array_column($baselineLong, 'rps'));
        $currentLongRps = self::median(array_column($currentLong, 'rps'));
        $maxRegression = self::floatOption($arguments, 'max-rpm-regression', 2.0);

        $baselineP99 = max(array_column($baselineLong, 'p99_ms'));
        $currentP99 = max(array_column($currentLong, 'p99_ms'));
        $baselineRss = max(array_column($baselineLong, 'rss_peak_bytes'));
        $currentRss = max(array_column($currentLong, 'rss_peak_bytes'));
        $baselinePhp = max(array_column($baselineLong, 'php_memory_peak_bytes'));
        $currentPhp = max(array_column($currentLong, 'php_memory_peak_bytes'));

        $p99Ceiling = max(0.001, $baselineP99 * 1.15);
        $rssCeiling = $baselineRss + max(8 * 1024 * 1024, (int) ((float) $baselineRss * 0.15));
        $phpCeiling = $baselinePhp + max(4 * 1024 * 1024, (int) ((float) $baselinePhp * 0.15));

        printf(
            "PHP %s host acceptance [%s], concurrency %d\n"
            . "median successful RPM: %.2f -> %.2f (paired median %+.2f%% regression, max %.2f%%)\n"
            . "five-minute paired median RPM: %.2f -> %.2f (%+.2f%% regression, max %.2f%%)\n"
            . "long-run worst p99: %.6f ms -> %.6f ms (candidate ceiling %.6f ms)\n"
            . "long-run peak RSS: %d -> %d bytes (candidate ceiling %d)\n"
            . "long-run PHP peak: %d -> %d bytes (candidate ceiling %d)\n",
            $currentLong[0]['php'],
            $currentLong[0]['mode'],
            $currentLong[0]['concurrency'],
            $baselineRps * 60.0,
            $currentRps * 60.0,
            $regression,
            $maxRegression,
            $baselineLongRps * 60.0,
            $currentLongRps * 60.0,
            $longRegression,
            $maxRegression,
            $baselineP99,
            $currentP99,
            $p99Ceiling,
            $baselineRss,
            $currentRss,
            $rssCeiling,
            $baselinePhp,
            $currentPhp,
            $phpCeiling,
        );

        if ($regression > $maxRegression) {
            throw new RuntimeException('Representative host paired RPM regression budget exceeded.');
        }
        if ($longRegression > $maxRegression) {
            throw new RuntimeException('Representative host five-minute RPM regression budget exceeded.');
        }
        if ($currentP99 > $p99Ceiling) {
            throw new RuntimeException('Representative host p99 latency ceiling exceeded.');
        }
        if ($currentRss > $rssCeiling) {
            throw new RuntimeException('Representative host RSS ceiling exceeded.');
        }
        if ($currentPhp > $phpCeiling) {
            throw new RuntimeException('Representative host PHP memory ceiling exceeded.');
        }
    }

    /**
     * @param non-empty-list<HostAcceptanceResult> $baseline
     * @param non-empty-list<HostAcceptanceResult> $current
     * @param non-empty-list<HostAcceptanceResult> $baselineLong
     * @param non-empty-list<HostAcceptanceResult> $currentLong
     * @throws \RuntimeException
     */
    private static function assertComparable(
        array $baseline,
        array $current,
        array $baselineLong,
        array $currentLong,
    ): void {
        if (count($baseline) < 5 || count($current) < 5) {
            throw new RuntimeException('At least five baseline/candidate samples are required.');
        }
        if (count($baseline) !== count($current)) {
            throw new RuntimeException('Baseline and candidate host samples must form complete pairs.');
        }
        if (count($baselineLong) < 2 || count($currentLong) < 2) {
            throw new RuntimeException('At least two five-minute baseline/candidate pairs are required.');
        }
        if (count($baselineLong) !== count($currentLong)) {
            throw new RuntimeException('Five-minute baseline and candidate samples must form complete pairs.');
        }

        $php = $baselineLong[0]['php'];
        $concurrency = $baselineLong[0]['concurrency'];
        $mode = $baselineLong[0]['mode'];
        foreach ([...$baseline, ...$current, ...$baselineLong, ...$currentLong] as $result) {
            if ($result['php'] !== $php
                || $result['concurrency'] !== $concurrency
                || $result['mode'] !== $mode
            ) {
                throw new RuntimeException('Host acceptance results must use the same PHP version and concurrency.');
            }
        }
    }

    /**
     * @param list<HostAcceptanceResult> $results
     * @throws \RuntimeException
     */
    private static function assertCorrect(array $results): void
    {
        foreach ($results as $result) {
            if ($result['unexpected_failures'] !== 0
                || $result['wrong_outputs'] !== 0
            ) {
                throw new RuntimeException('Host workload produced unexpected failures or wrong outputs.');
            }
            if ($result['successful'] < 1) {
                throw new RuntimeException('Host workload produced no successful requests.');
            }
        }
    }

    /**
     * @param list<HostAcceptanceResult> $baseline
     * @param list<HostAcceptanceResult> $current
     * @throws \RuntimeException
     */
    private static function assertLongDuration(array $baseline, array $current): void
    {
        foreach ([...$baseline, ...$current] as $result) {
            if ($result['duration_seconds'] < 300.0) {
                throw new RuntimeException('Five-minute host evidence must measure at least 300 seconds.');
            }
        }
    }

    /**
     * @param HostAcceptanceResult $result
     * @throws \RuntimeException
     */
    private static function assertSoak(array $result, float $maxRssGrowthMb, float $maxPhpGrowthMb): void
    {
        self::assertCorrect([$result]);

        if ($result['soak'] !== true) {
            throw new RuntimeException('Soak assertion requires a soak result.');
        }
        if ($result['expected_failures'] < 1
            || $result['expected_cancellations'] < 1
        ) {
            throw new RuntimeException('Soak did not exercise expected failure and cancellation paths.');
        }
        if ($result['idle_windows'] < 1) {
            throw new RuntimeException('Soak did not exercise an idle/GC window.');
        }

        $rssLimit = (int) round($maxRssGrowthMb * 1024.0 * 1024.0);
        $phpLimit = (int) round($maxPhpGrowthMb * 1024.0 * 1024.0);
        $rssGrowth = max(0, $result['rss_growth_bytes']);
        $phpGrowth = max(0, $result['php_memory_growth_bytes']);

        printf(
            "PHP %s soak: successful RPM %.2f, p99 %.6f ms, RSS growth %d/%d, PHP growth %d/%d, failures %d, cancellations %d, idle windows %d\n",
            $result['php'],
            $result['rpm'],
            $result['p99_ms'],
            $rssGrowth,
            $rssLimit,
            $phpGrowth,
            $phpLimit,
            $result['expected_failures'],
            $result['expected_cancellations'],
            $result['idle_windows'],
        );

        if ($rssGrowth > $rssLimit) {
            throw new RuntimeException('Persistent-host RSS growth ceiling exceeded.');
        }
        if ($phpGrowth > $phpLimit) {
            throw new RuntimeException('Persistent-host PHP memory growth ceiling exceeded.');
        }
    }

    /** @param list<string> $arguments */
    private static function floatOption(array $arguments, string $name, float $default): float
    {
        $value = self::option($arguments, $name);

        return $value === null ? $default : (float) $value;
    }

    /**
     * @param list<float> $values
     * @throws \RuntimeException
     */
    private static function median(array $values): float
    {
        $normalized = $values;
        sort($normalized, SORT_NUMERIC);
        $count = count($normalized);
        if ($count === 0) {
            throw new RuntimeException('Cannot calculate a median from an empty sample.');
        }

        $middle = intdiv($count, 2);
        if (($count % 2) === 1) {
            return $normalized[$middle];
        }

        return ($normalized[$middle - 1] + $normalized[$middle]) / 2.0;
    }

    /** @param list<string> $arguments */
    private static function option(array $arguments, string $name): ?string
    {
        $prefix = '--' . $name . '=';
        foreach ($arguments as $argument) {
            if (str_starts_with($argument, $prefix)) {
                return substr($argument, strlen($prefix));
            }
        }

        return null;
    }

    /**
     * @return HostAcceptanceResult
     * @throws \RuntimeException
     */
    private static function read(string $path): array
    {
        $contents = file_get_contents($path);
        if (!is_string($contents)) {
            throw new RuntimeException("Unable to read acceptance result: {$path}");
        }

        try {
            $decoded = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new RuntimeException("Invalid acceptance result: {$path}", previous: $exception);
        }
        if (!is_array($decoded)) {
            throw new RuntimeException("Invalid acceptance result: {$path}");
        }

        foreach ([
            'php',
            'mode',
            'concurrency',
            'duration_seconds',
            'successful',
            'unexpected_failures',
            'wrong_outputs',
            'rps',
            'rpm',
            'p99_ms',
            'rss_peak_bytes',
            'php_memory_peak_bytes',
        ] as $key) {
            if (!array_key_exists($key, $decoded)) {
                throw new RuntimeException("Acceptance result is missing '{$key}': {$path}");
            }
        }

        if (!is_string($decoded['php'] ?? null) || !is_string($decoded['mode'] ?? null)
            || !is_int($decoded['concurrency'] ?? null) || !is_int($decoded['successful'] ?? null)
            || !is_int($decoded['unexpected_failures'] ?? null) || !is_int($decoded['wrong_outputs'] ?? null)
            || !is_int($decoded['rss_peak_bytes'] ?? null) || !is_int($decoded['php_memory_peak_bytes'] ?? null)
            || !(is_int($decoded['duration_seconds'] ?? null) || is_float($decoded['duration_seconds'] ?? null))
            || !(is_int($decoded['rps'] ?? null) || is_float($decoded['rps'] ?? null))
            || !(is_int($decoded['rpm'] ?? null) || is_float($decoded['rpm'] ?? null))
            || !(is_int($decoded['p99_ms'] ?? null) || is_float($decoded['p99_ms'] ?? null))
        ) {
            throw new RuntimeException("Acceptance result contains invalid metric types: {$path}");
        }

        $soak = $decoded['soak'] ?? false;
        $expectedFailures = $decoded['expected_failures'] ?? 0;
        $expectedCancellations = $decoded['expected_cancellations'] ?? 0;
        $idleWindows = $decoded['idle_windows'] ?? 0;
        $rssGrowth = $decoded['rss_growth_bytes'] ?? PHP_INT_MAX;
        $phpGrowth = $decoded['php_memory_growth_bytes'] ?? PHP_INT_MAX;
        if (!is_bool($soak)
            || !is_int($expectedFailures)
            || !is_int($expectedCancellations)
            || !is_int($idleWindows)
            || !is_int($rssGrowth)
            || !is_int($phpGrowth)
        ) {
            throw new RuntimeException("Acceptance result contains invalid soak metric types: {$path}");
        }

        return [
            'php' => $decoded['php'],
            'mode' => $decoded['mode'],
            'concurrency' => $decoded['concurrency'],
            'duration_seconds' => (float) $decoded['duration_seconds'],
            'successful' => $decoded['successful'],
            'unexpected_failures' => $decoded['unexpected_failures'],
            'wrong_outputs' => $decoded['wrong_outputs'],
            'rps' => (float) $decoded['rps'],
            'rpm' => (float) $decoded['rpm'],
            'p99_ms' => (float) $decoded['p99_ms'],
            'rss_peak_bytes' => $decoded['rss_peak_bytes'],
            'php_memory_peak_bytes' => $decoded['php_memory_peak_bytes'],
            'soak' => $soak,
            'expected_failures' => $expectedFailures,
            'expected_cancellations' => $expectedCancellations,
            'idle_windows' => $idleWindows,
            'rss_growth_bytes' => $rssGrowth,
            'php_memory_growth_bytes' => $phpGrowth,
        ];
    }

    /**
     * @return non-empty-list<HostAcceptanceResult>
     * @throws \RuntimeException
     */
    private static function readMany(string $paths): array
    {
        $results = [];
        foreach (array_filter(array_map('trim', explode(',', $paths))) as $path) {
            $results[] = self::read($path);
        }

        if ($results === []) {
            throw new RuntimeException('At least one acceptance result is required.');
        }

        return $results;
    }

    /**
     * @param list<string> $arguments
     * @throws \RuntimeException
     */
    private static function requiredOption(array $arguments, string $name): string
    {
        $value = self::option($arguments, $name);
        if ($value === null || $value === '') {
            throw new RuntimeException("--{$name} is required.");
        }

        return $value;
    }
}

$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (is_string($script) && realpath($script) === __FILE__) {
    HostAcceptanceCompare::main($argv ?? []);
}
