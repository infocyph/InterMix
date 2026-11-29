<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use Closure;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceProviderInterface;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\BeforeMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;

#[Revs(200)]
#[Iterations(5)]
#[Warmup(1)]
final class IntermixBench
{
    private Container $container;

    private Closure $diHandler;

    private int $scopeCounter = 0;

    private mixed $sink = null;

    private Closure $zeroArgumentHandler;

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchClosureCallWithDi(): void
    {
        $this->container->invoke($this->diHandler);
    }

    #[BeforeMethods('setUpContainer')]
    public function benchContainerHasHotPath(): void
    {
        $this->container->has('bench.config');
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchDirectFactoryTransientResolution(): void
    {
        $this->container->get('bench.factory.direct');
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchEnvConditionalBindingPath(): void
    {
        $this->container->make(BenchEnvConsumer::class)->tick();
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchInvokerMethodInvoke(): void
    {
        $target = $this->container->make(BenchMethodConsumer::class);
        $this->container->invoke([$target, 'handle'], ['value' => 1]);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchInvokerStaticMethodInvoke(): void
    {
        $this->container->invoke([BenchStaticMethodConsumer::class, 'handle'], ['value' => 1]);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchInvokerZeroArgumentClosure(): void
    {
        $this->container->invoke($this->zeroArgumentHandler);
    }

    #[AfterMethods('verifyResult')]
    public function benchManualObjectGraph(): void
    {
        $this->sink = (new BenchService(new BenchRepository(new BenchConfig(), new BenchLogger())))->handle(1);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchMethodWiringViaRegisterMethod(): void
    {
        $target = $this->container->make(BenchMethodConsumer::class);
        $this->container->invoke([$target, 'handle'], ['value' => 1]);
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    #[AfterMethods('verifyResult')]
    public function benchPropertyWiringViaRegisterProperty(): void
    {
        /** @var BenchPropertyConsumer $consumer */
        $consumer = $this->container->get(BenchPropertyConsumer::class);
        $this->sink = $consumer->value();
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchReflectedFactoryTransientResolution(): void
    {
        $this->container->get('bench.factory.reflected');
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchResolveNowClass(): void
    {
        $this->container->make(BenchService::class);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchResolveNowMethod(): void
    {
        $target = $this->container->make(BenchMethodConsumer::class);
        $this->container->invoke([$target, 'handle'], ['value' => 1]);
    }

    /**
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchScopedLifetimeWithinScope(): void
    {
        $scope = 'scope-' . (++$this->scopeCounter);
        $this->container->withinScope($scope, static function (Container $active): void {
            $active->get('bench.scoped');
            $active->get('bench.scoped');
        });
    }

    /**
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    #[AfterMethods('verifyResult')]
    public function benchSeededScopeWithinScope(): void
    {
        $scope = 'seeded-scope-' . (++$this->scopeCounter);
        $seeded = new BenchScopedToken();
        $this->sink = $this->container->withinScope(
            $scope,
            static fn(Container $container): mixed => $container->get('bench.scoped'),
            ['bench.scoped' => $seeded],
        );
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchServiceProviderPath(): void
    {
        $this->container->get('bench.provider.service');
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    public function benchSingletonGetHotPath(): void
    {
        $this->container->get('bench.config');
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[BeforeMethods('setUpContainer')]
    public function benchTaggedLookupFindByTag(): void
    {
        iterator_to_array($this->container->tagged('bench.pipeline.pre'));
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[BeforeMethods('setUpContainer')]
    #[AfterMethods('verifyResult')]
    public function benchTaggedLookupLazy(): void
    {
        foreach ($this->container->tagged('bench.pipeline.pre') as $service) {
            $this->sink = $service;

            break;
        }
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    #[BeforeMethods('setUpContainer')]
    #[AfterMethods('verifyResult')]
    public function benchTransientMake(): void
    {
        $this->sink = $this->container->make(BenchService::class)->handle(1);
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function setUpContainer(): void
    {
        $builder = ContainerBuilder::create('__intermix_phpbench__' . spl_object_id($this));
        $builder->autowire('bench.config', BenchConfig::class)
            ->factory(
                'bench.factory.direct',
                static fn(Container $runtime): BenchFactoryProduct => new BenchFactoryProduct($runtime),
                lifetime: LifetimeEnum::Transient,
            )
            ->factory(
                'bench.factory.reflected',
                static fn(Container $runtime): BenchFactoryProduct => new BenchFactoryProduct($runtime),
                lifetime: LifetimeEnum::Transient,
            )
            ->autowire(
                'bench.scoped',
                BenchScopedToken::class,
                lifetime: LifetimeEnum::Scoped,
            )
            ->autowire(
                'bench.pipeline.a',
                BenchPipelineA::class,
                tags: ['bench.pipeline.pre'],
            )
            ->autowire(
                'bench.pipeline.b',
                BenchPipelineB::class,
                tags: ['bench.pipeline.pre'],
            )
            ->autowire(BenchMethodConsumer::class, BenchMethodConsumer::class)
            ->autowire(
                BenchPropertyConsumer::class,
                BenchPropertyConsumer::class,
                properties: ['seed' => 41],
            )
            ->import(new BenchServiceProvider())
            ->bindInterfaceForEnv(
                'bench',
                BenchClockInterface::class,
                BenchClockBench::class,
            )
            ->setEnvironment('bench');

        $this->container = $builder->build();
        $this->diHandler = static fn(BenchService $service): int => $service->handle(1);
        $this->zeroArgumentHandler = static fn(): int => 1;

        // Warm paths so benchmark focuses on steady-state invocation overhead.
        $this->container->get('bench.config');
        $this->container->get('bench.factory.direct');
        $this->container->get('bench.factory.reflected');
        $this->container->make(BenchService::class);
        $this->container->invoke($this->diHandler);
        $target = $this->container->make(BenchMethodConsumer::class);
        $this->container->invoke([$target, 'handle'], ['value' => 1]);
        $consumer = $this->container->get(BenchPropertyConsumer::class);
        if (!$consumer instanceof BenchPropertyConsumer || $consumer->value() !== 42) {
            throw new \RuntimeException('Benchmark property wiring is invalid.');
        }
        iterator_to_array($this->container->tagged('bench.pipeline.pre'));
        $this->container->get('bench.provider.service');
        $this->container->make(BenchEnvConsumer::class)->tick();
    }

    /** @throws \RuntimeException */
    public function verifyResult(): void
    {
        if (!is_int($this->sink) && !is_object($this->sink)) {
            throw new \RuntimeException('Benchmark did not produce the expected result.');
        }
        $this->sink = null;
    }
}

final readonly class BenchConfig
{
    public function __construct(
        public string $env = 'benchmark',
    ) {}
}

final readonly class BenchFactoryProduct
{
    public function __construct(
        public Container $container,
    ) {}
}

final class BenchLogger
{
    public function log(string $message): void {}
}

final readonly class BenchRepository
{
    public function __construct(
        public BenchConfig $config,
        public BenchLogger $logger,
    ) {}
}

final readonly class BenchService
{
    public function __construct(
        public BenchRepository $repository,
    ) {}

    public function handle(int $value): int
    {
        return $value + 1;
    }
}

final readonly class BenchMethodConsumer
{
    public function __construct(
        private BenchService $service,
    ) {}

    public function handle(int $value = 1): int
    {
        return $this->service->handle($value);
    }
}

final class BenchStaticMethodConsumer
{
    public static function handle(int $value = 1): int
    {
        return $value + 1;
    }
}

final class BenchPropertyConsumer
{
    public int $seed = 0;

    public function value(): int
    {
        return $this->seed + 1;
    }
}

final class BenchScopedToken
{
    private static int $counter = 0;

    public int $id;

    public function __construct()
    {
        $this->id = ++self::$counter;
    }
}

final class BenchPipelineA {}

final class BenchPipelineB {}

final readonly class BenchProvidedService
{
    public function __construct(
        private BenchService $service,
    ) {}

    public function run(): int
    {
        return $this->service->handle(1);
    }
}

final class BenchServiceProvider implements ServiceProviderInterface
{
    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[\Override]
    public function register(ContainerBuilder $builder): void
    {
        $builder->autowire('bench.provider.service', BenchProvidedService::class);
    }
}

interface BenchClockInterface
{
    public function now(): int;
}

final class BenchClockBench implements BenchClockInterface
{
    #[\Override]
    public function now(): int
    {
        return 1;
    }
}

final readonly class BenchEnvConsumer
{
    public function __construct(
        private BenchClockInterface $clock,
    ) {}

    public function tick(): int
    {
        return $this->clock->now();
    }
}
