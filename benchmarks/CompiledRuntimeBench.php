<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use Infocyph\InterMix\DI\Build\DefinitionGraph;
use Infocyph\InterMix\DI\Build\StaticRuntimeGenerator;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\ProductionContainer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;
use Psr\Container\ContainerInterface;

#[AfterMethods('verifyResult')]
#[Iterations(5)]
#[Warmup(1)]
final class CompiledRuntimeBench
{
    private int $sequence = 0;

    private mixed $sink = null;

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Throwable
     */
    #[Revs(1000)]
    public function benchArrayMapTransientGraph(): void
    {
        /** @var CompiledBenchArrayMapContainer|null $container */
        static $container;
        $container ??= new CompiledBenchArrayMapContainer();
        $this->sink = $container->get('root');
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[Revs(1000)]
    public function benchCompiledTransientGraph(): void
    {
        /** @var ConfigurationContainer|null $container */
        static $container;
        $container ??= $this->compiledTransientContainer();
        $this->sink = $container->get('root');
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[Revs(1000)]
    public function benchCompiledWarmSingleton(): void
    {
        /** @var ConfigurationContainer|null $container */
        static $container;
        $container ??= $this->compiledSingletonContainer();
        $this->sink = $container->get('root');
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[Revs(1000)]
    public function benchDynamicTransientGraph(): void
    {
        /** @var ConfigurationContainer|null $container */
        static $container;
        $container ??= $this->dynamicTransientContainer();
        $this->sink = $container->get('root');
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[Revs(1000)]
    public function benchDynamicWarmSingleton(): void
    {
        /** @var ConfigurationContainer|null $container */
        static $container;
        $container ??= $this->dynamicSingletonContainer();
        $this->sink = $container->get('root');
    }

    #[Revs(1000)]
    public function benchNativeTransientGraph(): void
    {
        $this->sink = new CompiledBenchRoot(
            new CompiledBenchMiddle(new CompiledBenchLeaf()),
        );
    }

    /**
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    #[Revs(1000)]
    public function benchStaticTransientGraph(): void
    {
        /** @var ContainerInterface|null $container */
        static $container;
        $container ??= $this->staticTransientContainer();
        $this->sink = $container->get('root');
    }

    /**
     * @throws \Psr\Container\ContainerExceptionInterface
     * @throws \Psr\Container\NotFoundExceptionInterface
     */
    #[Revs(1000)]
    public function benchStaticWarmSingleton(): void
    {
        /** @var ContainerInterface|null $container */
        static $container;
        $container ??= $this->staticSingletonContainer();
        $this->sink = $container->get('root');
    }

    /** @throws \RuntimeException */
    public function verifyResult(): void
    {
        if (!$this->sink instanceof CompiledBenchRoot) {
            throw new \RuntimeException('Benchmark did not produce the expected result.');
        }
        $this->sink = null;
    }

    private function alias(string $purpose): string
    {
        return '__compiled_runtime_' . $purpose . '_' . (++$this->sequence);
    }

    private function compiledPath(): string
    {
        return sys_get_temp_dir() . '/intermix-bench-' . bin2hex(random_bytes(8)) . '.php';
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function compiledSingletonContainer(): ConfigurationContainer
    {
        $container = $this->registeredGraph('compiled-singleton', LifetimeEnum::Singleton);
        $path = $this->compiledPath();
        $container->compileTo($path, load: true);
        $container->get('root');
        $this->removeCompiledPath($path);

        return $container;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function compiledTransientContainer(): ConfigurationContainer
    {
        $container = $this->registeredGraph('compiled-transient', LifetimeEnum::Transient);
        $path = $this->compiledPath();
        $container->compileTo($path, load: true);
        $this->removeCompiledPath($path);

        return $container;
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function dynamicSingletonContainer(): ConfigurationContainer
    {
        $container = $this->registeredGraph('dynamic-singleton', LifetimeEnum::Singleton);
        $container->get('root');

        return $container;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    private function dynamicTransientContainer(): ConfigurationContainer
    {
        return $this->registeredGraph('dynamic-transient', LifetimeEnum::Transient);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    private function registeredGraph(string $purpose, LifetimeEnum $lifetime): ConfigurationContainer
    {
        $container = new ConfigurationContainer($this->alias($purpose));
        $container->bind(CompiledBenchLeaf::class, CompiledBenchLeaf::class, $lifetime);
        $container->bind(CompiledBenchMiddle::class, CompiledBenchMiddle::class, $lifetime);
        $container->bind('root', CompiledBenchRoot::class, $lifetime);

        return $container;
    }

    private function removeCompiledPath(string $path): void
    {
        foreach ([$path, $path . '.meta.json'] as $artifact) {
            if (is_file($artifact)) {
                unlink($artifact);
            }
        }
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function staticRuntime(string $purpose, LifetimeEnum $lifetime): ContainerInterface
    {
        $source = $this->registeredGraph($purpose, $lifetime);
        $path = $this->compiledPath();
        $runtime = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($source->getRepository()),
            $path,
        )['runtime'];
        $this->removeCompiledPath($path);

        return $runtime;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function staticSingletonContainer(): ContainerInterface
    {
        return $this->staticRuntime('static-singleton', LifetimeEnum::Singleton);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \RuntimeException
     */
    private function staticTransientContainer(): ContainerInterface
    {
        return $this->staticRuntime('static-transient', LifetimeEnum::Transient);
    }
}

final class CompiledBenchArrayMapContainer extends ProductionContainer
{
    private const array SLOTS = [
        'root' => 0,
        CompiledBenchMiddle::class => 1,
        CompiledBenchLeaf::class => 2,
    ];

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function get(string $id): mixed
    {
        if ($this->isDeoptimized()) {
            return $this->fallbackGet($id);
        }

        return match (self::SLOTS[$id] ?? null) {
            0 => $this->s0(),
            1 => $this->s1(),
            2 => $this->s2(),
            default => $this->fallbackGet($id),
        };
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    #[\Override]
    public function has(string $id): bool
    {
        if ($this->isDeoptimized()) {
            return $this->fallbackHas($id);
        }

        return isset(self::SLOTS[$id]);
    }

    #[\Override]
    protected function slotFor(string $id): ?int
    {
        return self::SLOTS[$id] ?? null;
    }

    private function s0(): CompiledBenchRoot
    {
        return new CompiledBenchRoot($this->s1());
    }

    private function s1(): CompiledBenchMiddle
    {
        return new CompiledBenchMiddle($this->s2());
    }

    private function s2(): CompiledBenchLeaf
    {
        return new CompiledBenchLeaf();
    }
}

final class CompiledBenchLeaf {}

final readonly class CompiledBenchMiddle
{
    public function __construct(public CompiledBenchLeaf $leaf) {}
}

final readonly class CompiledBenchRoot
{
    public function __construct(public CompiledBenchMiddle $middle) {}
}
