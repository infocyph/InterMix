<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use Fiber;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\ProductionContainer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use RuntimeException;

require_once __DIR__ . '/BenchmarkInput.php';

final class ReleaseRegressionLeaf {}

final class ReleaseRegression
{
    private const int FIBER_ITERATIONS = 5000;

    private const int SAMPLES = 7;

    private const int SEQUENTIAL_ITERATIONS = 250000;

    /**
     * @param array<int, string> $arguments
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @throws \Throwable
     */
    public static function main(array $arguments): void
    {
        if (in_array('--compare', $arguments, true)) {
            $payload = BenchmarkInput::read();
            self::compare(
                BenchmarkInput::group($payload, 'baseline'),
                BenchmarkInput::group($payload, 'current'),
                self::floatOption($arguments, 'max-sequential', 3.0),
                self::floatOption($arguments, 'max-fiber', 5.0),
            );

            return;
        }

        if (!class_exists(ContainerBuilder::class)) {
            throw new RuntimeException('Preload the selected Composer autoloader with PHP auto_prepend_file.');
        }

        $result = self::measure();
        $encoded = json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";

        fwrite(STDOUT, $encoded);
    }

    /**
     * @param non-empty-list<mixed> $baselineResults
     * @param non-empty-list<mixed> $currentResults
     * @throws \RuntimeException
     */
    private static function compare(
        array $baselineResults,
        array $currentResults,
        float $maxSequential,
        float $maxFiber,
    ): void {
        if (count($baselineResults) !== count($currentResults)) {
            throw new RuntimeException('Baseline and current must have the same number of paired samples.');
        }

        $baseline = array_map(self::readResult(...), $baselineResults, array_keys($baselineResults));
        $current = array_map(self::readResult(...), $currentResults, array_keys($currentResults));
        $php = $baseline[0]['php'];
        $sequentialPairs = [];
        $fiberPairs = [];
        foreach ($baseline as $index => $sample) {
            $candidate = $current[$index];
            if ($sample['php'] !== $php || $candidate['php'] !== $php) {
                throw new RuntimeException('Baseline and current results must use the same PHP version.');
            }
            $sequentialPairs[] = self::regression($sample['sequential_production_ns'], $candidate['sequential_production_ns']);
            $fiberPairs[] = self::regression($sample['fiber_isolated_ns'], $candidate['fiber_isolated_ns']);
        }
        $sequential = self::median($sequentialPairs);
        $fiber = self::median($fiberPairs);

        fwrite(
            STDOUT,
            sprintf(
                "PHP %s release regression comparison (%d paired process samples)\nsequential production: %.3f ns -> %.3f ns (paired median %+.2f%%, limit %.2f%%)\nisolated Fiber: %.3f ns -> %.3f ns (paired median %+.2f%%, limit %.2f%%)\n",
                $php,
                count($baseline),
                self::median(array_column($baseline, 'sequential_production_ns')),
                self::median(array_column($current, 'sequential_production_ns')),
                $sequential,
                $maxSequential,
                self::median(array_column($baseline, 'fiber_isolated_ns')),
                self::median(array_column($current, 'fiber_isolated_ns')),
                $fiber,
                $maxFiber,
            ),
        );

        if ($sequential > $maxSequential || $fiber > $maxFiber) {
            throw new RuntimeException('Release performance regression budget exceeded.');
        }
    }

    /**
     * @param array<int, string> $arguments
     * @throws \RuntimeException
     */
    private static function floatOption(array $arguments, string $name, float $default): float
    {
        $value = self::option($arguments, $name);
        if ($value === null) {
            return $default;
        }
        if (!is_numeric($value)) {
            throw new RuntimeException("Option --{$name} must be numeric.");
        }

        return (float) $value;
    }

    /**
     * @return array{php: string, sequential_production_ns: float, fiber_isolated_ns: float}
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     * @throws \Throwable
     */
    private static function measure(): array
    {
        $artifact = sys_get_temp_dir() . '/intermix-release-regression-' . bin2hex(random_bytes(8)) . '.php';

        try {
            $builder = ContainerBuilder::create('__release_regression_' . bin2hex(random_bytes(4)));
            if (new \ReflectionClass($builder)->hasMethod('autowire')) {
                $builder->autowire('leaf', ReleaseRegressionLeaf::class, lifetime: LifetimeEnum::Scoped);
            } else {
                new \ReflectionMethod($builder, 'scoped')->invoke($builder, 'leaf', ReleaseRegressionLeaf::class);
            }
            $builder->compile($artifact);
            $production = $builder->production($artifact);

            if (new \ReflectionClass($builder)->hasMethod('build')) {
                $dynamic = ContainerBuilder::create(
                    '__release_regression_fiber_' . bin2hex(random_bytes(4)),
                )
                    ->autowire('leaf', ReleaseRegressionLeaf::class, lifetime: LifetimeEnum::Scoped)
                    ->build();
            } else {
                $dynamic = new Container('__release_regression_fiber_' . bin2hex(random_bytes(4)));
                new \ReflectionMethod($dynamic, 'scoped')->invoke($dynamic, 'leaf', ReleaseRegressionLeaf::class);
            }

            self::warmSequential($production);
            self::warmFiber($dynamic);

            return [
                'php' => PHP_VERSION,
                'sequential_production_ns' => self::measureSequential($production),
                'fiber_isolated_ns' => self::measureFiber($dynamic),
            ];
        } finally {
            foreach ([$artifact, $artifact . '.meta.json'] as $path) {
                if (is_file($path)) {
                    unlink($path);
                }
            }
        }
    }

    /**
     * @throws \RuntimeException
     */
    private static function measureFiber(Container $container): float
    {
        $samples = [];
        $sink = null;
        for ($sample = 0; $sample < self::SAMPLES; ++$sample) {
            $started = hrtime(true);
            for ($iteration = 0; $iteration < self::FIBER_ITERATIONS; ++$iteration) {
                $fiber = new Fiber(
                    static fn(): mixed => $container->withinScope(
                        'request',
                        static fn(Container $active): mixed => $active->get('leaf'),
                    ),
                );
                $fiber->start();
                $sink = $fiber->getReturn();
            }
            $samples[] = (hrtime(true) - $started) / self::FIBER_ITERATIONS;
        }
        if (!$sink instanceof ReleaseRegressionLeaf) {
            throw new RuntimeException('Fiber benchmark did not resolve the expected scoped service.');
        }

        return self::median($samples);
    }

    /**
     * @throws \Throwable
     */
    private static function measureSequential(ProductionContainer $container): float
    {
        return $container->withinScope(
            'request',
            static function (ProductionContainer $active): float {
                $samples = [];
                $sink = null;
                for ($sample = 0; $sample < self::SAMPLES; ++$sample) {
                    $started = hrtime(true);
                    for ($iteration = 0; $iteration < self::SEQUENTIAL_ITERATIONS; ++$iteration) {
                        $sink = $active->get('leaf');
                    }
                    $samples[] = (hrtime(true) - $started) / self::SEQUENTIAL_ITERATIONS;
                }
                if (!$sink instanceof ReleaseRegressionLeaf) {
                    throw new RuntimeException(
                        'Sequential benchmark did not resolve the expected scoped service.',
                    );
                }

                return self::median($samples);
            },
        );
    }

    /** @param list<float> $values */
    private static function median(array $values): float
    {
        sort($values, SORT_NUMERIC);

        return $values[intdiv(count($values), 2)];
    }

    /** @param array<int, string> $arguments */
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
     * @return array{php: string, sequential_production_ns: float, fiber_isolated_ns: float}
     * @throws \RuntimeException
     */
    private static function readResult(mixed $decoded, int $index): array
    {
        if (!is_array($decoded)
            || !isset($decoded['php'], $decoded['sequential_production_ns'], $decoded['fiber_isolated_ns'])
            || !is_numeric($decoded['sequential_production_ns'])
            || !is_numeric($decoded['fiber_isolated_ns'])
        ) {
            throw new RuntimeException("Invalid benchmark result at sample {$index}.");
        }

        return [
            'php' => BenchmarkInput::phpVersion($decoded['php']),
            'sequential_production_ns' => (float) $decoded['sequential_production_ns'],
            'fiber_isolated_ns' => (float) $decoded['fiber_isolated_ns'],
        ];
    }

    /**
     * @throws \RuntimeException
     */
    private static function regression(float $baseline, float $current): float
    {
        if ($baseline <= 0.0 || $current <= 0.0 || !is_finite($baseline) || !is_finite($current)) {
            throw new RuntimeException('Benchmark timings must be finite and greater than zero.');
        }

        return (($current / $baseline) - 1.0) * 100.0;
    }

    private static function warmFiber(Container $container): void
    {
        for ($iteration = 0; $iteration < 250; ++$iteration) {
            $fiber = new Fiber(
                static fn(): mixed => $container->withinScope(
                    'request',
                    static fn(Container $active): mixed => $active->get('leaf'),
                ),
            );
            $fiber->start();
        }
    }

    /**
     * @throws \Throwable
     */
    private static function warmSequential(ProductionContainer $container): void
    {
        $container->withinScope(
            'request',
            static function (ProductionContainer $active): void {
                for ($iteration = 0; $iteration < 50000; ++$iteration) {
                    $active->get('leaf');
                }
            },
        );
    }
}

$script = $_SERVER['SCRIPT_FILENAME'] ?? null;
if (is_string($script) && realpath($script) === __FILE__) {
    ReleaseRegression::main($argv ?? []);
}
