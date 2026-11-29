<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use RuntimeException;

/**
 * @phpstan-type HostAcceptanceResult array{php: string, mode: string, concurrency: int, duration_seconds: float, successful: int, unexpected_failures: int, wrong_outputs: int, rps: float, rpm: float, p99_ms: float, rss_peak_bytes: int, php_memory_peak_bytes: int, soak: mixed, expected_failures: mixed, expected_cancellations: mixed, idle_windows: mixed, rss_growth_bytes: mixed, php_memory_growth_bytes: mixed}
 * @psalm-type HostAcceptanceResult = array{php: string, mode: string, concurrency: int, duration_seconds: float, successful: int, unexpected_failures: int, wrong_outputs: int, rps: float, rpm: float, p99_ms: float, rss_peak_bytes: int, php_memory_peak_bytes: int, soak: mixed, expected_failures: mixed, expected_cancellations: mixed, idle_windows: mixed, rss_growth_bytes: mixed, php_memory_growth_bytes: mixed}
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
        $rssCeiling = $baselineRss + max(8 * 1024 * 1024, (int) ($baselineRss * 0.15));
        $phpCeiling = $baselinePhp + max(4 * 1024 * 1024, (int) ($baselinePhp * 0.15));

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
            $baselineRps * 60,
            $currentRps * 60,
            $regression,
            $maxRegression,
            $baselineLongRps * 60,
            $currentLongRps * 60,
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

        if (($result['soak'] ?? false) !== true) {
            throw new RuntimeException('Soak assertion requires a soak result.');
        }
        if ((int) ($result['expected_failures'] ?? 0) < 1
            || (int) ($result['expected_cancellations'] ?? 0) < 1
        ) {
            throw new RuntimeException('Soak did not exercise expected failure and cancellation paths.');
        }
        if ((int) ($result['idle_windows'] ?? 0) < 1) {
            throw new RuntimeException('Soak did not exercise an idle/GC window.');
        }

        $rssLimit = (int) round($maxRssGrowthMb * 1024 * 1024);
        $phpLimit = (int) round($maxPhpGrowthMb * 1024 * 1024);
        $rssGrowth = max(0, (int) ($result['rss_growth_bytes'] ?? PHP_INT_MAX));
        $phpGrowth = max(0, (int) ($result['php_memory_growth_bytes'] ?? PHP_INT_MAX));

        printf(
            "PHP %s soak: successful RPM %.2f, p99 %.6f ms, RSS growth %d/%d, PHP growth %d/%d, failures %d, cancellations %d, idle windows %d\n",
            $result['php'],
            $result['rpm'],
            $result['p99_ms'],
            $rssGrowth,
            $rssLimit,
            $phpGrowth,
            $phpLimit,
            (int) ($result['expected_failures'] ?? 0),
            (int) ($result['expected_cancellations'] ?? 0),
            (int) ($result['idle_windows'] ?? 0),
        );

        if ($rssGrowth > $rssLimit) {
            throw new RuntimeException('Persistent-host RSS growth ceiling exceeded.');
        }
        if ($phpGrowth > $phpLimit) {
            throw new RuntimeException('Persistent-host PHP memory growth ceiling exceeded.');
        }
    }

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

        return ($normalized[$middle - 1] + $normalized[$middle]) / 2;
    }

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

        if (!is_string($decoded['php']) || !is_string($decoded['mode'])
            || !is_int($decoded['concurrency']) || !is_int($decoded['successful'])
            || !is_int($decoded['unexpected_failures']) || !is_int($decoded['wrong_outputs'])
            || !is_int($decoded['rss_peak_bytes']) || !is_int($decoded['php_memory_peak_bytes'])
            || !(is_int($decoded['duration_seconds']) || is_float($decoded['duration_seconds']))
            || !(is_int($decoded['rps']) || is_float($decoded['rps']))
            || !(is_int($decoded['rpm']) || is_float($decoded['rpm']))
            || !(is_int($decoded['p99_ms']) || is_float($decoded['p99_ms']))
        ) {
            throw new RuntimeException("Acceptance result contains invalid metric types: {$path}");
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
            'soak' => $decoded['soak'] ?? false,
            'expected_failures' => $decoded['expected_failures'] ?? 0,
            'expected_cancellations' => $decoded['expected_cancellations'] ?? 0,
            'idle_windows' => $decoded['idle_windows'] ?? 0,
            'rss_growth_bytes' => $decoded['rss_growth_bytes'] ?? PHP_INT_MAX,
            'php_memory_growth_bytes' => $decoded['php_memory_growth_bytes'] ?? PHP_INT_MAX,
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

if (realpath($_SERVER['SCRIPT_FILENAME'] ?? '') === __FILE__) {
    HostAcceptanceCompare::main($argv);
}
