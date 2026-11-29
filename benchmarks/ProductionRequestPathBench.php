<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use Fiber;
use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\ProductionContainer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;

#[Iterations(5)]
#[Warmup(1)]
final class ProductionRequestPathBench
{
    private int $sequence = 0;

    private mixed $sink = null;

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    #[Revs(100)]
    #[AfterMethods('verifyResult')]
    public function benchArtifactLoad(): void
    {
        [$path, , $builder] = $this->bootFixture();
        $this->sink = $builder->production($path);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledControllerInvocation(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->controllerRuntime();
        $controller = $runtime->make(ProductionRequestController::class);
        $this->sink = $runtime->invoke([$controller, 'handle']);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledControllerRuntimeParameter(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->controllerRuntime();
        $controller = $runtime->make(ProductionRequestController::class);
        $this->sink = $runtime->invoke(
            [$controller, 'handle'],
            ['routeId' => 7],
        );
    }

    /**
     * @throws \Throwable
     */
    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledDeclaredInput(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->declaredInputRuntime();
        $this->sink = $runtime->withinScope(
            'request',
            static function (ProductionContainer $active): object {
                /** @var ProductionRequestMiddle $result */
                $result = $active->get(ProductionRequestMiddle::class);

                return $result;
            },
            [ProductionRequestLeaf::class => new ProductionRequestLeaf()],
        );
    }

    #[Revs(500)]
    #[AfterMethods('verifyPrivateInjectResult')]
    public function benchCompiledPrivateInject(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->propertyInjectRuntime();
        $this->sink = $runtime->get(ProductionRequestPrivateInject::class);
    }

    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledPublicMethodPath(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->methodRuntime(ProductionRequestCompiledMethod::class, 'compiled-method');
        $this->sink = $runtime->get('compiled-method');
    }

    /**
     * @throws \Throwable
     */
    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledScopedGraph(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->threeNodeRuntime(LifetimeEnum::Scoped, 'scoped');
        $this->sink = $runtime->withinScope(
            'request',
            static function (ProductionContainer $active): object {
                /** @var ProductionRequestRoot $result */
                $result = $active->get('root');

                return $result;
            },
        );
    }

    /**
     * @throws \Throwable
     */
    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledScopedSeed(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->threeNodeRuntime(LifetimeEnum::Scoped, 'scoped-seed');
        $this->sink = $runtime->withinScope(
            'request',
            static function (ProductionContainer $active): object {
                /** @var ProductionRequestRoot $result */
                $result = $active->get('root');

                return $result;
            },
            ['root' => new ProductionRequestRoot(
                new ProductionRequestMiddle(new ProductionRequestLeaf()),
            )],
        );
    }

    /**
     * @throws \Throwable
     */
    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledScopeEnterResolveLeave(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->threeNodeRuntime(LifetimeEnum::Scoped, 'scope-cycle');
        $this->sink = $runtime->withinScope(
            'request',
            static function (ProductionContainer $active): object {
                /** @var ProductionRequestRoot $result */
                $result = $active->get('root');

                return $result;
            },
        );
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    #[Revs(500)]
    #[AfterMethods('verifyStaticMethodResult')]
    public function benchCompiledStaticMethodPath(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->staticMethodRuntime();
        $this->sink = $runtime->invoke([ProductionRequestStaticMethod::class, 'boot']);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledTaggedLazyPipeline(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->taggedRuntime();
        $resolved = [];
        foreach ($runtime->tagged('middleware') as $id => $service) {
            $resolved[$id] = $service;
        }
        $this->sink = $resolved;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledTaggedPipeline(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->taggedRuntime();
        $this->sink = iterator_to_array($runtime->tagged('middleware'));
    }

    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledTransientGraph(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->threeNodeRuntime(LifetimeEnum::Transient, 'transient');
        $this->sink = $runtime->get('root');
    }

    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledTransientGraph10(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->tenNodeRuntime(LifetimeEnum::Transient, 'transient-10');
        $this->sink = $runtime->get(ProductionRequestNode1::class);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchCompiledWarmSingleton(): void
    {
        static $runtime;
        if (!$runtime instanceof ProductionContainer) {
            $runtime = $this->threeNodeRuntime(LifetimeEnum::Singleton, 'singleton');
            $runtime->get('root');
        }
        $this->sink = $runtime->get('root');
    }

    /**
     * @throws \Throwable
     */
    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchDynamicDeclaredInput(): void
    {
        /** @var Container|null $runtime */
        static $runtime;
        $runtime ??= $this->declaredInputBuilder('dynamic-input')->build();
        $this->sink = $runtime->withinScope(
            'request',
            static function (Container $active): object {
                /** @var ProductionRequestMiddle $result */
                $result = $active->get(ProductionRequestMiddle::class);

                return $result;
            },
            [ProductionRequestLeaf::class => new ProductionRequestLeaf()],
        );
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchDynamicScopedFiber(): void
    {
        static $fiber;
        if (!$fiber instanceof Fiber) {
            $container = ContainerBuilder::create($this->alias('dynamic-fiber'))
                ->autowire('root', ProductionRequestRoot::class, lifetime: LifetimeEnum::Scoped)
                ->build();
            $fiber = new Fiber(static function () use ($container): void {
                $container->withinScope(
                    'request',
                    static function (Container $active): void {
                        for (;;) {
                            if (Fiber::suspend($active->get('root')) !== null) {
                                return;
                            }
                        }
                    },
                );
            });
            register_shutdown_function(self::closeFiber(...), $fiber);
            $this->sink = $fiber->start();

            return;
        }

        $this->sink = $fiber->resume();
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Throwable
     */
    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchDynamicScopeEnterResolveLeave(): void
    {
        static $container;
        if (!$container instanceof Container) {
            $container = ContainerBuilder::create($this->alias('dynamic-scope-cycle'))
                ->autowire('root', ProductionRequestRoot::class, lifetime: LifetimeEnum::Scoped)
                ->build();
        }
        $this->sink = $container->withinScope(
            'request',
            static function (Container $active): object {
                /** @var ProductionRequestRoot $result */
                $result = $active->get('root');

                return $result;
            },
        );
    }

    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchFiberResumeBaseline(): void
    {
        static $fiber;
        if (!$fiber instanceof Fiber) {
            $fiber = new Fiber(static function (): void {
                for (;;) {
                    if (Fiber::suspend(1) !== null) {
                        return;
                    }
                }
            });
            register_shutdown_function(self::closeFiber(...), $fiber);
            $this->sink = $fiber->start();

            return;
        }

        $this->sink = $fiber->resume();
    }

    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchHybridFallbackGet(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->hybridRuntime();
        $this->sink = $runtime->get('dynamic');
    }

    #[Revs(1000)]
    #[AfterMethods('verifyResult')]
    public function benchNativeTransientGraph(): void
    {
        $this->sink = new ProductionRequestRoot(
            new ProductionRequestMiddle(new ProductionRequestLeaf()),
        );
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    #[Revs(100)]
    #[AfterMethods('verifyResult')]
    public function benchPrevalidatedArtifactLoad(): void
    {
        [$path, $digest, $builder] = $this->bootFixture();
        $this->sink = $builder->productionPrevalidated($path, $digest);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchProductionScopedFiber(): void
    {
        static $fiber;
        if (!$fiber instanceof Fiber) {
            $runtime = $this->threeNodeRuntime(LifetimeEnum::Scoped, 'production-fiber');
            $fiber = new Fiber(static function () use ($runtime): void {
                $runtime->withinScope(
                    'request',
                    static function (ProductionContainer $active): void {
                        for (;;) {
                            if (Fiber::suspend($active->get('root')) !== null) {
                                return;
                            }
                        }
                    },
                );
            });
            register_shutdown_function(self::closeFiber(...), $fiber);
            $this->sink = $fiber->start();

            return;
        }

        $this->sink = $fiber->resume();
    }

    #[Revs(500)]
    #[AfterMethods('verifyResult')]
    public function benchRuntimeIslandMethodPath(): void
    {
        /** @var ProductionContainer|null $runtime */
        static $runtime;
        $runtime ??= $this->methodRuntime(ProductionRequestRuntimeIsland::class, 'runtime-island');
        $this->sink = $runtime->get('runtime-island');
    }

    /** @throws \RuntimeException */
    public function verifyPrivateInjectResult(): void
    {
        if (!$this->sink instanceof ProductionRequestPrivateInject || $this->sink->value() !== 1) {
            throw new \RuntimeException('Compiled private property was not injected.');
        }
        $this->sink = null;
    }

    /** @throws \RuntimeException */
    public function verifyResult(): void
    {
        if ($this->sink === null) {
            throw new \RuntimeException('Benchmark did not produce the expected result.');
        }
        $this->sink = null;
    }

    /** @throws \RuntimeException */
    public function verifyStaticMethodResult(): void
    {
        if ($this->sink !== null || ProductionRequestStaticMethod::$value !== 1) {
            throw new \RuntimeException('Compiled static method did not execute as expected.');
        }
    }

    /**
     * Finish suspended benchmark Fibers outside the measured workload.
     *
     * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
     * @psalm-param Fiber $fiber
     * @throws \RuntimeException
     */
    private static function closeFiber(Fiber $fiber): void
    {
        if ($fiber->isSuspended() && ($fiber->resume(true) !== null || !$fiber->isTerminated())) {
            throw new \RuntimeException('Benchmark Fiber did not finish on shutdown.');
        }
    }

    private function alias(string $purpose): string
    {
        return '__production_request_' . $purpose . '_' . (++$this->sequence);
    }

    private function artifactPath(): string
    {
        return sys_get_temp_dir() . '/intermix-production-request-' . bin2hex(random_bytes(8)) . '.php';
    }

    /**
     * @return array{string, string, ContainerBuilder}
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function bootFixture(): array
    {
        /** @var array{string, string, ContainerBuilder}|null $fixture */
        static $fixture;
        if (is_array($fixture)) {
            return $fixture;
        }

        $builder = ContainerBuilder::create($this->alias('boot'))
            ->autowire('root', ProductionRequestRoot::class);
        $path = $this->artifactPath();
        $report = $builder->compile($path);
        register_shutdown_function(static function () use ($path): void {
            foreach ([$path, $path . '.meta.json'] as $artifact) {
                if (is_file($artifact)) {
                    unlink($artifact);
                }
            }
        });

        return $fixture = [$path, $report['digest'], $builder];
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function controllerRuntime(): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias('controller'))
            ->autowire(ProductionRequestLeaf::class, ProductionRequestLeaf::class)
            ->autowire(ProductionRequestMiddle::class, ProductionRequestMiddle::class)
            ->autowire(ProductionRequestRoot::class, ProductionRequestRoot::class)
            ->autowire(ProductionRequestController::class, ProductionRequestController::class, lifetime: LifetimeEnum::Transient);

        return $this->production($builder);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function declaredInputBuilder(string $purpose): ContainerBuilder
    {
        return ContainerBuilder::create($this->alias($purpose))
            ->input(ProductionRequestLeaf::class)
            ->autowire(ProductionRequestMiddle::class, ProductionRequestMiddle::class, lifetime: LifetimeEnum::Scoped);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function declaredInputRuntime(): ProductionContainer
    {
        $path = $this->artifactPath();

        try {
            $report = $this->declaredInputBuilder('compiled-input')->compile($path, strict: true);

            return ContainerBuilder::loadProductionArtifact($path, $report['graph']);
        } finally {
            $this->removeArtifact($path);
        }
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function hybridRuntime(): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias('hybrid'))
            ->autowire(ProductionRequestLeaf::class, ProductionRequestLeaf::class)
            ->factory('dynamic', static fn(): ProductionRequestLeaf => new ProductionRequestLeaf());

        return $this->production($builder);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     * @param class-string $class
     */
    private function methodRuntime(string $class, string $id): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias($id))
            ->autowire(ProductionRequestLeaf::class, ProductionRequestLeaf::class)
            ->autowire($id, $class, lifetime: LifetimeEnum::Transient);

        return $this->production($builder);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function production(ContainerBuilder $builder): ProductionContainer
    {
        $path = $this->artifactPath();
        $builder->releaseIdentity('phpbench-production-request');
        $builder->compile($path);
        $runtime = $builder->production($path);
        $this->removeArtifact($path);

        return $runtime;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function propertyInjectRuntime(): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias('private-inject'));
        $builder->enablePropertyAttributes();
        $builder->autowire(ProductionRequestLeaf::class, ProductionRequestLeaf::class)
            ->autowire(ProductionRequestPrivateInject::class, ProductionRequestPrivateInject::class, lifetime: LifetimeEnum::Transient);

        return $this->production($builder);
    }

    private function removeArtifact(string $path): void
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
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function staticMethodRuntime(): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias('static-method'))
            ->autowire(ProductionRequestLeaf::class, ProductionRequestLeaf::class)
            ->autowire(ProductionRequestStaticMethod::class, ProductionRequestStaticMethod::class, lifetime: LifetimeEnum::Transient);

        return $this->production($builder);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function taggedRuntime(): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias('tags'))
            ->autowire('middleware.a', ProductionRequestMiddlewareA::class, tags: ['middleware'])
            ->autowire('middleware.b', ProductionRequestMiddlewareB::class, tags: ['middleware'])
            ->autowire('middleware.c', ProductionRequestMiddlewareC::class, tags: ['middleware']);

        return $this->production($builder);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function tenNodeRuntime(LifetimeEnum $lifetime, string $purpose): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias($purpose));
        foreach ([
            ProductionRequestNode1::class,
            ProductionRequestNode2::class,
            ProductionRequestNode3::class,
            ProductionRequestNode4::class,
            ProductionRequestNode5::class,
            ProductionRequestNode6::class,
            ProductionRequestNode7::class,
            ProductionRequestNode8::class,
            ProductionRequestNode9::class,
            ProductionRequestNode10::class,
        ] as $class) {
            $builder->autowire($class, $class, lifetime: $lifetime);
        }

        return $this->production($builder);
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \RuntimeException
     * @throws \InvalidArgumentException
     */
    private function threeNodeRuntime(LifetimeEnum $lifetime, string $purpose): ProductionContainer
    {
        $builder = ContainerBuilder::create($this->alias($purpose));
        $builder->autowire(ProductionRequestLeaf::class, ProductionRequestLeaf::class, lifetime: $lifetime)
            ->autowire(ProductionRequestMiddle::class, ProductionRequestMiddle::class, lifetime: $lifetime)
            ->autowire('root', ProductionRequestRoot::class, lifetime: $lifetime);

        return $this->production($builder);
    }
}

final class ProductionRequestCompiledMethod
{
    public const string CALL_ON = 'boot';

    public int $value = 0;

    public function boot(ProductionRequestLeaf $leaf): void
    {
        $this->value = $leaf->value();
    }
}

final readonly class ProductionRequestController
{
    public function __construct(private ProductionRequestRoot $root) {}

    public function handle(int $routeId = 0): int
    {
        return $this->root->handle() + $routeId;
    }
}

final class ProductionRequestLeaf
{
    public function value(): int
    {
        return 1;
    }
}

final class ProductionRequestMiddlewareA {}

final class ProductionRequestMiddlewareB {}

final class ProductionRequestMiddlewareC {}

final readonly class ProductionRequestMiddle
{
    public function __construct(public ProductionRequestLeaf $leaf) {}
}

final readonly class ProductionRequestNode1
{
    public function __construct(public ProductionRequestNode2 $next) {}
}

final readonly class ProductionRequestNode2
{
    public function __construct(public ProductionRequestNode3 $next) {}
}

final readonly class ProductionRequestNode3
{
    public function __construct(public ProductionRequestNode4 $next) {}
}

final readonly class ProductionRequestNode4
{
    public function __construct(public ProductionRequestNode5 $next) {}
}

final readonly class ProductionRequestNode5
{
    public function __construct(public ProductionRequestNode6 $next) {}
}

final readonly class ProductionRequestNode6
{
    public function __construct(public ProductionRequestNode7 $next) {}
}

final readonly class ProductionRequestNode7
{
    public function __construct(public ProductionRequestNode8 $next) {}
}

final readonly class ProductionRequestNode8
{
    public function __construct(public ProductionRequestNode9 $next) {}
}

final readonly class ProductionRequestNode9
{
    public function __construct(public ProductionRequestNode10 $next) {}
}

final class ProductionRequestNode10 {}

final class ProductionRequestPrivateInject
{
    #[Inject]
    private ?ProductionRequestLeaf $leaf = null;

    public static function manuallyWired(ProductionRequestLeaf $leaf): self
    {
        $fixture = new self();
        $fixture->leaf = $leaf;

        return $fixture;
    }

    /** @throws \RuntimeException */
    public function value(): int
    {
        return ($this->leaf ?? throw new \RuntimeException('Private property has not been injected.'))->value();
    }
}

final readonly class ProductionRequestRoot
{
    public function __construct(public ProductionRequestMiddle $middle) {}

    public function handle(): int
    {
        return $this->middle->leaf->value();
    }
}

final class ProductionRequestRuntimeIsland
{
    public const string CALL_ON = 'boot';

    public int $value = 0;

    protected function boot(ProductionRequestLeaf $leaf): void
    {
        $this->value = $leaf->value();
    }
}

final class ProductionRequestStaticMethod
{
    public static int $value = 0;

    public static function boot(ProductionRequestLeaf $leaf): void
    {
        self::$value = $leaf->value();
    }
}
