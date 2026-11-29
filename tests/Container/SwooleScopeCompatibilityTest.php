<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Internal\ExecutionContext;
use Fiber;
use RuntimeException;

final class SwooleCompatibilityScopedLeaf {}

/**
 * @param list<string> $namespaces
 * @return null|array{class-string, string}
 */
function swooleCompatibilityRuntime(array $namespaces = ['Swoole', 'OpenSwoole']): ?array
{
    foreach ($namespaces as $namespace) {
        $class = $namespace . '\\Coroutine';
        if (class_exists($class, false)) {
            return [$class, $namespace];
        }
    }

    return null;
}

/**
 * @param class-string $coroutineClass
 * @throws \RuntimeException
 */
function runSwooleCompatibilityCoroutine(string $coroutineClass, string $namespace, callable $callback): void
{
    $runFunction = $namespace . '\\Coroutine\\run';
    if (function_exists($runFunction)) {
        $runFunction($callback);

        return;
    }

    $runMethod = [$coroutineClass, 'run'];
    if (is_callable($runMethod)) {
        $runMethod($callback);

        return;
    }

    throw new RuntimeException('Loaded Swoole/OpenSwoole runtime does not expose a coroutine runner.');
}

it('rejects an unavailable coroutine namespace without autoloading it', function (): void {
    expect(swooleCompatibilityRuntime(['InterMixUnavailableRuntime']))->toBeNull();
});

it('keeps Swoole family carriers stable and distinct when the optional extension is loaded', function (): void {
    $runtime = swooleCompatibilityRuntime();
    if ($runtime === null) {
        expect(ExecutionContext::id())->toBeNull();

        return;
    }

    [$coroutineClass, $namespace] = $runtime;
    $pairs = [];
    $fiberIds = [];

    runSwooleCompatibilityCoroutine(
        $coroutineClass,
        $namespace,
        static function () use ($coroutineClass, &$fiberIds, &$pairs): void {
            $create = [$coroutineClass, 'create'];
            if (!is_callable($create)) {
                throw new RuntimeException('Coroutine creation is unavailable.');
            }

            for ($iteration = 0; $iteration < 32; ++$iteration) {
                $created = $create(static function () use (&$fiberIds, &$pairs): void {
                    $first = ExecutionContext::id();
                    $second = ExecutionContext::id();
                    $pairs[] = [$first, $second];

                    $fiber = new Fiber(static fn(): ?string => ExecutionContext::id());
                    $fiber->start();
                    $fiberIds[] = $fiber->getReturn();
                });
                expect($created)->not->toBeFalse();
            }
        },
    );

    $coroutineIds = [];
    foreach ($pairs as [$first, $second]) {
        if (!is_string($first)) {
            throw new RuntimeException('Expected a coroutine carrier identifier.');
        }
        expect($second)->toBe($first)
            ->and(str_starts_with($first, 'fiber:'))->toBeFalse();
        $coroutineIds[] = $first;
    }

    expect($pairs)->toHaveCount(32)
        ->and(array_unique($coroutineIds))->toHaveCount(32)
        ->and($fiberIds)->toHaveCount(32);

    foreach ($fiberIds as $fiberId) {
        if (!is_string($fiberId)) {
            throw new RuntimeException('Expected a Fiber carrier identifier.');
        }
        expect(str_starts_with($fiberId, 'fiber:'))->toBeTrue();
    }
});

it('shares a logical scope explicitly across a Swoole family child without changing default isolation', function (): void {
    $runtime = swooleCompatibilityRuntime();
    if ($runtime === null) {
        expect(ExecutionContext::id())->toBeNull();

        return;
    }

    [$coroutineClass, $namespace] = $runtime;
    $container = ContainerBuilder::create(uniqid('swoole_scope_'))
        ->autowire('leaf', SwooleCompatibilityScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();
    $shared = null;
    $isolated = null;

    runSwooleCompatibilityCoroutine(
        $coroutineClass,
        $namespace,
        static function () use ($container, $coroutineClass, &$isolated, &$shared): void {
            $create = [$coroutineClass, 'create'];
            if (!is_callable($create)) {
                throw new RuntimeException('Coroutine creation is unavailable.');
            }
            $sleep = [$coroutineClass, 'sleep'];
            if (!is_callable($sleep)) {
                throw new RuntimeException('Coroutine sleep is unavailable.');
            }

            testEnterScope($container, 'request');
            $parent = $container->get('leaf');
            $context = $container->captureScopeContext();
            $remaining = 2;

            $created = $create(static function () use ($container, $context, &$remaining, &$shared): void {
                try {
                    $shared = $container->withinScopeContext(
                        $context,
                        static fn(Container $active): SwooleCompatibilityScopedLeaf => testRequireInstance($active->get('leaf'), SwooleCompatibilityScopedLeaf::class),
                    );
                } finally {
                    --$remaining;
                }
            });
            expect($created)->not->toBeFalse();

            $created = $create(static function () use ($container, &$isolated, &$remaining): void {
                try {
                    testEnterScope($container, 'independent');
                    try {
                        $isolated = $container->get('leaf');
                    } finally {
                        testLeaveScope($container);
                    }
                } finally {
                    --$remaining;
                }
            });
            expect($created)->not->toBeFalse();

            while ($remaining > 0) {
                $sleep(0.001);
            }

            expect($shared)->toBe($parent)
                ->and($isolated)->not->toBe($parent);

            testLeaveScope($container);
        },
    );
});
