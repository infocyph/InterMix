<?php

declare(strict_types=1);

use Fiber;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\LifetimeEnum;

final class ExecutionContextScopedLeaf {}

/**
 * @phpstan-param Fiber<mixed, mixed, mixed, mixed> $fiber
 * @psalm-param Fiber $fiber
 * @return list<ExecutionContextScopedLeaf>
 * @throws \RuntimeException
 */
function executionContextFiberLeaves(Fiber $fiber): array
{
    $result = $fiber->getReturn();
    if (!is_array($result) || !array_is_list($result)) {
        throw new RuntimeException('Expected a list of scoped leaves from the Fiber.');
    }

    return array_map(
        static fn(mixed $leaf): ExecutionContextScopedLeaf => testRequireInstance($leaf, ExecutionContextScopedLeaf::class),
        $result,
    );
}

/**
 * @return array{
 *   a: array{ExecutionContextScopedLeaf, ExecutionContextScopedLeaf, ExecutionContextScopedLeaf, ExecutionContextScopedLeaf},
 *   b: array{ExecutionContextScopedLeaf, ExecutionContextScopedLeaf, ExecutionContextScopedLeaf, ExecutionContextScopedLeaf}
 * }
 * @throws \RuntimeException
 */
function interleaveExecutionContextScopes(RuntimeContainerInterface $container): array
{
    $seedA = new ExecutionContextScopedLeaf();
    $seedB = new ExecutionContextScopedLeaf();

    $fiberA = new Fiber(static function () use ($container, $seedA): array {
        testEnterScope($container, 'request', ['seeded' => $seedA]);
        $first = $container->get('leaf');
        $seeded = $container->get('seeded');
        expect(Fiber::suspend())->toBeNull();
        $again = $container->get('leaf');
        $seededAgain = $container->get('seeded');
        testLeaveScope($container);

        return [$first, $again, $seeded, $seededAgain];
    });

    $fiberB = new Fiber(static function () use ($container, $seedB): array {
        testEnterScope($container, 'request', ['seeded' => $seedB]);
        $first = $container->get('leaf');
        $seeded = $container->get('seeded');
        expect(Fiber::suspend())->toBeNull();
        $again = $container->get('leaf');
        $seededAgain = $container->get('seeded');
        testLeaveScope($container);

        return [$first, $again, $seeded, $seededAgain];
    });

    $fiberA->start();
    $fiberB->start();
    $fiberA->resume();
    $fiberB->resume();

    $a = executionContextFiberLeaves($fiberA);
    $b = executionContextFiberLeaves($fiberB);
    if (count($a) !== 4 || count($b) !== 4) {
        throw new RuntimeException('Unexpected number of scoped leaves.');
    }

    return [
        'a' => [$a[0], $a[1], $a[2], $a[3]],
        'b' => [$b[0], $b[1], $b[2], $b[3]],
    ];
}

/**
 * @return array{
 *   a: array{ExecutionContextScopedLeaf, ExecutionContextScopedLeaf, ExecutionContextScopedLeaf},
 *   b: array{ExecutionContextScopedLeaf, ExecutionContextScopedLeaf, ExecutionContextScopedLeaf}
 * }
 * @throws \RuntimeException
 */
function interleaveNestedExecutionContextScopes(RuntimeContainerInterface $container): array
{
    $fiberA = new Fiber(static function () use ($container): array {
        testEnterScope($container, 'request');
        $parent = $container->get('leaf');
        expect(Fiber::suspend())->toBeNull();

        testEnterScope($container, 'nested-a');
        $nested = $container->get('leaf');
        expect(Fiber::suspend())->toBeNull();

        testLeaveScope($container);
        $restored = $container->get('leaf');
        testLeaveScope($container);

        return [$parent, $nested, $restored];
    });

    $fiberB = new Fiber(static function () use ($container): array {
        testEnterScope($container, 'request');
        $parent = $container->get('leaf');
        expect(Fiber::suspend())->toBeNull();

        testEnterScope($container, 'nested-b');
        $nested = $container->get('leaf');
        expect(Fiber::suspend())->toBeNull();

        testLeaveScope($container);
        $restored = $container->get('leaf');
        testLeaveScope($container);

        return [$parent, $nested, $restored];
    });

    $fiberA->start();
    $fiberB->start();
    $fiberA->resume();
    $fiberB->resume();
    $fiberA->resume();
    $fiberB->resume();

    $a = executionContextFiberLeaves($fiberA);
    $b = executionContextFiberLeaves($fiberB);
    if (count($a) !== 3 || count($b) !== 3) {
        throw new RuntimeException('Unexpected number of scoped leaves.');
    }

    return [
        'a' => [$a[0], $a[1], $a[2]],
        'b' => [$b[0], $b[1], $b[2]],
    ];
}

/** @return array{mixed, mixed} */
function interleaveNullableExecutionContextSeeds(RuntimeContainerInterface $container): array
{
    $seedB = new ExecutionContextScopedLeaf();

    $fiberA = new Fiber(static function () use ($container): mixed {
        testEnterScope($container, 'request', ['nullable' => null]);
        $seed = $container->get('nullable');
        expect(Fiber::suspend())->toBeNull();
        testLeaveScope($container);

        return $seed;
    });

    $fiberB = new Fiber(static function () use ($container, $seedB): mixed {
        testEnterScope($container, 'request', ['nullable' => $seedB]);
        $seed = $container->get('nullable');
        expect(Fiber::suspend())->toBeNull();
        testLeaveScope($container);

        return $seed;
    });

    $fiberA->start();
    $fiberB->start();
    $fiberA->resume();
    $fiberB->resume();

    return [$fiberA->getReturn(), $fiberB->getReturn()];
}

/**
 * @return array{ExecutionContextScopedLeaf, ExecutionContextScopedLeaf}
 * @throws \RuntimeException
 */
function executionContextThrowableCleanup(RuntimeContainerInterface $container): array
{
    $fiber = new Fiber(static function () use ($container): array {
        $first = null;

        try {
            $container->withinScope('request', static function (RuntimeContainerInterface $activeContainer) use (&$first): never {
                $first = $activeContainer->get('leaf');

                throw new RuntimeException('expected scope failure');
            });
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'expected scope failure') {
                throw $exception;
            }
        }

        testEnterScope($container, 'request');
        $second = $container->get('leaf');
        testLeaveScope($container);

        return [$first, $second];
    });
    $fiber->start();

    $result = executionContextFiberLeaves($fiber);
    if (count($result) !== 2) {
        throw new RuntimeException('Expected the failed and subsequent scope leaves.');
    }

    return [$result[0], $result[1]];
}

/**
 * @return array<int, ExecutionContextScopedLeaf>
 * @throws \RuntimeException
 */
function repeatedExecutionContextScopeRoots(RuntimeContainerInterface $container, int $iterations = 32): array
{
    $resolved = [];
    for ($i = 0; $i < $iterations; ++$i) {
        $fiber = new Fiber(static function () use ($container): ExecutionContextScopedLeaf {
            testEnterScope($container, 'request');
            $leaf = $container->get('leaf');
            testLeaveScope($container);

            return testRequireInstance($leaf, ExecutionContextScopedLeaf::class);
        });
        $fiber->start();
        $resolved[] = testRequireInstance($fiber->getReturn(), ExecutionContextScopedLeaf::class);
    }

    return $resolved;
}

function executionContextArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-context-' . bin2hex(random_bytes(8)) . '.php';
}

function removeExecutionContextArtifact(string $path): void
{
    foreach ([$path, $path . '.meta.json'] as $artifact) {
        if (is_file($artifact)) {
            unlink($artifact);
        }
    }
}

it('isolates dynamic scoped identity and seeds across interleaved Fibers', function () {
    $container = ContainerBuilder::create(uniqid('context_dynamic_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->autowire('seeded', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();

    $result = interleaveExecutionContextScopes($container);

    expect($result['a'][0])->toBe($result['a'][1])
        ->and($result['b'][0])->toBe($result['b'][1])
        ->and($result['a'][0])->not->toBe($result['b'][0])
        ->and($result['a'][2])->toBe($result['a'][3])
        ->and($result['b'][2])->toBe($result['b'][3])
        ->and($result['a'][2])->not->toBe($result['b'][2]);
});

it('isolates compiled scoped identity and seeds across interleaved Fibers', function () {
    $builder = ContainerBuilder::create(uniqid('context_compiled_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->autowire('seeded', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped);
    $path = executionContextArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $result = interleaveExecutionContextScopes($runtime);

        expect($result['a'][0])->toBe($result['a'][1])
            ->and($result['b'][0])->toBe($result['b'][1])
            ->and($result['a'][0])->not->toBe($result['b'][0])
            ->and($result['a'][2])->toBe($result['a'][3])
            ->and($result['b'][2])->toBe($result['b'][3])
            ->and($result['a'][2])->not->toBe($result['b'][2]);
    } finally {
        removeExecutionContextArtifact($path);
    }
});

it('keeps sequential scope state isolated around Fiber scopes', function () {
    $container = ContainerBuilder::create(uniqid('context_mixed_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->autowire('seeded', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();

    $beforeSeed = new ExecutionContextScopedLeaf();
    testEnterScope($container, 'request', ['seeded' => $beforeSeed]);
    $before = $container->get('leaf');
    $beforeAgain = $container->get('leaf');
    $beforeSeeded = $container->get('seeded');
    testLeaveScope($container);

    $fibers = interleaveExecutionContextScopes($container);

    $afterSeed = new ExecutionContextScopedLeaf();
    testEnterScope($container, 'request', ['seeded' => $afterSeed]);
    $after = $container->get('leaf');
    $afterSeeded = $container->get('seeded');
    testLeaveScope($container);

    expect($before)->toBe($beforeAgain)
        ->and($beforeSeeded)->toBe($beforeSeed)
        ->and($afterSeeded)->toBe($afterSeed)
        ->and($after)->not->toBe($before)
        ->and($fibers['a'][0])->not->toBe($before)
        ->and($fibers['b'][0])->not->toBe($before)
        ->and($fibers['a'][0])->not->toBe($after)
        ->and($fibers['b'][0])->not->toBe($after);
});

it('dispatches scope leave hooks for sequential and Fiber scopes', function () {
    $calls = [];
    $builder = ContainerBuilder::create(uniqid('context_hooks_'))
        ->releaseIdentity('intermix-test')
        ->onScopeLeave(
            'request',
            static function (string $scope, Container $activeContainer) use (&$calls): void {
                $calls[] = [$scope, Fiber::getCurrent() instanceof Fiber, $activeContainer];
            },
        );
    $container = $builder->build();

    testEnterScope($container, 'request');
    testLeaveScope($container);

    $fiber = new Fiber(static function () use ($container): void {
        testEnterScope($container, 'request');
        testLeaveScope($container);
    });
    $fiber->start();

    expect($calls)->toBe([
        ['request', false, $container],
        ['request', true, $container],
    ]);
});

it('keeps nested dynamic Fiber scope stacks independent', function () {
    $container = ContainerBuilder::create(uniqid('context_nested_dynamic_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();

    $result = interleaveNestedExecutionContextScopes($container);

    expect($result['a'][0])->toBe($result['a'][2])
        ->and($result['b'][0])->toBe($result['b'][2])
        ->and($result['a'][1])->not->toBe($result['a'][0])
        ->and($result['b'][1])->not->toBe($result['b'][0])
        ->and($result['a'][0])->not->toBe($result['b'][0])
        ->and($result['a'][1])->not->toBe($result['b'][1]);
});

it('keeps nested compiled Fiber scope stacks independent', function () {
    $builder = ContainerBuilder::create(uniqid('context_nested_compiled_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped);
    $path = executionContextArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $result = interleaveNestedExecutionContextScopes($runtime);

        expect($result['a'][0])->toBe($result['a'][2])
            ->and($result['b'][0])->toBe($result['b'][2])
            ->and($result['a'][1])->not->toBe($result['a'][0])
            ->and($result['b'][1])->not->toBe($result['b'][0])
            ->and($result['a'][0])->not->toBe($result['b'][0])
            ->and($result['a'][1])->not->toBe($result['b'][1]);
    } finally {
        removeExecutionContextArtifact($path);
    }
});

it('preserves null seed isolation across dynamic Fibers', function () {
    $container = ContainerBuilder::create(uniqid('context_null_dynamic_'))
        ->releaseIdentity('intermix-test')
        ->autowire('nullable', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();

    [$nullSeed, $objectSeed] = interleaveNullableExecutionContextSeeds($container);

    expect($nullSeed)->toBeNull()
        ->and($objectSeed)->toBeInstanceOf(ExecutionContextScopedLeaf::class);
});

it('preserves null seed isolation across compiled Fibers', function () {
    $builder = ContainerBuilder::create(uniqid('context_null_compiled_'))
        ->releaseIdentity('intermix-test')
        ->autowire('nullable', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped);
    $path = executionContextArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        [$nullSeed, $objectSeed] = interleaveNullableExecutionContextSeeds($runtime);

        expect($nullSeed)->toBeNull()
            ->and($objectSeed)->toBeInstanceOf(ExecutionContextScopedLeaf::class);
    } finally {
        removeExecutionContextArtifact($path);
    }
});

it('cleans dynamic Fiber scope state when withinScope throws', function () {
    $container = ContainerBuilder::create(uniqid('context_throw_dynamic_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();

    [$beforeFailure, $afterFailure] = executionContextThrowableCleanup($container);

    expect($afterFailure)->not->toBe($beforeFailure);
});

it('cleans compiled Fiber scope state when withinScope throws', function () {
    $builder = ContainerBuilder::create(uniqid('context_throw_compiled_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped);
    $path = executionContextArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        [$beforeFailure, $afterFailure] = executionContextThrowableCleanup($runtime);

        expect($afterFailure)->not->toBe($beforeFailure);
    } finally {
        removeExecutionContextArtifact($path);
    }
});

it('creates fresh dynamic roots for repeated Fibers using the same scope name', function () {
    $container = ContainerBuilder::create(uniqid('context_repeat_dynamic_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();

    $resolved = repeatedExecutionContextScopeRoots($container);
    $objectIds = array_map(spl_object_id(...), $resolved);

    expect(array_unique($objectIds))->toHaveCount(count($resolved));
});

it('creates fresh compiled roots for repeated Fibers using the same scope name', function () {
    $builder = ContainerBuilder::create(uniqid('context_repeat_compiled_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped);
    $path = executionContextArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $resolved = repeatedExecutionContextScopeRoots($runtime);
        $objectIds = array_map(spl_object_id(...), $resolved);

        expect(array_unique($objectIds))->toHaveCount(count($resolved));
    } finally {
        removeExecutionContextArtifact($path);
    }
});

it('dispatches compiled scope leave hooks for sequential and Fiber scopes', function () {
    $calls = [];
    $builder = ContainerBuilder::create(uniqid('context_compiled_hooks_'))
        ->releaseIdentity('intermix-test')
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->onScopeLeave(
            'request',
            static function (string $scope, object $activeContainer) use (&$calls): void {
                $calls[] = [$scope, Fiber::getCurrent() instanceof Fiber, $activeContainer instanceof Container];
            },
        );
    $path = executionContextArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        testEnterScope($runtime, 'request');
        testLeaveScope($runtime);

        $fiber = new Fiber(static function () use ($runtime): void {
            testEnterScope($runtime, 'request');
            testLeaveScope($runtime);
        });
        $fiber->start();

        expect($calls)->toBe([
            ['request', false, true],
            ['request', true, true],
        ]);
    } finally {
        removeExecutionContextArtifact($path);
    }
});

it('does not reset a sequential owner scope from a Fiber without its own scope', function (string $mode): void {
    $builder = ContainerBuilder::create()
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped);
    $path = executionContextArtifactPath();

    try {
        if ($mode === 'compiled') {
            $report = $builder->compile($path, strict: true);
            $runtime = $builder->productionPrevalidated($path, $report['digest']);
        } else {
            $runtime = $builder->build();
        }

        $runtime->withinScope('request', static function (RuntimeContainerInterface $active): void {
            $leaf = testRequireInstance($active->get('leaf'), ExecutionContextScopedLeaf::class);
            $idle = new Fiber(static function () use ($active): void {
                $active->resetCurrentExecutionScope();
            });
            $idle->start();
            expect($active->get('leaf'))->toBe($leaf);

            $other = new Fiber(static function () use ($active): void {
                $active->withinScope('request', static function (RuntimeContainerInterface $child): void {
                    $childLeaf = testRequireInstance($child->get('leaf'), ExecutionContextScopedLeaf::class);
                    expect(Fiber::suspend())->toBeNull();
                    expect($child->get('leaf'))->toBe($childLeaf);
                });
            });
            $other->start();
            $idleWithStore = new Fiber(static function () use ($active): void {
                $active->resetCurrentExecutionScope();
            });
            $idleWithStore->start();
            expect($active->get('leaf'))->toBe($leaf);
            $other->resume();
            expect($active->get('leaf'))->toBe($leaf);
        });
        expect(fn(): mixed => $runtime->get('leaf'))->toThrow(\Infocyph\InterMix\Exceptions\ContainerException::class);
    } finally {
        removeExecutionContextArtifact($path);
        if (isset($report)) {
            $directory = dirname($report['artifact']);
            unlink($report['artifact']);
            unlink($directory . '/manifest.json');
            rmdir($directory);
            rmdir($path . '.builds');
        }
    }
})->with(['dynamic', 'compiled']);

it('does not expose or close a sequential scope from an idle Fiber', function (string $mode): void {
    $builder = ContainerBuilder::create()
        ->autowire('leaf', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->autowire('seeded', ExecutionContextScopedLeaf::class, lifetime: LifetimeEnum::Scoped);
    $path = executionContextArtifactPath();
    $seed = new ExecutionContextScopedLeaf();

    try {
        if ($mode === 'compiled') {
            $report = $builder->compile($path, strict: true);
            $container = $builder->productionPrevalidated($path, $report['digest']);
        } else {
            $container = $builder->build();
        }

        $container->withinScope('request', static function (RuntimeContainerInterface $active) use ($seed): void {
            $leaf = testRequireInstance($active->get('leaf'), ExecutionContextScopedLeaf::class);
            $idle = new Fiber(static function () use ($active): void {
                expect(fn(): mixed => $active->get('leaf'))
                    ->toThrow(\Infocyph\InterMix\Exceptions\ContainerException::class)
                    ->and(fn(): mixed => $active->get('seeded'))
                    ->toThrow(\Infocyph\InterMix\Exceptions\ContainerException::class);
                testLeaveScope($active);
            });
            $idle->start();

            expect($active->get('leaf'))->toBe($leaf)
                ->and($active->get('seeded'))->toBe($seed);
        }, ['seeded' => $seed]);
    } finally {
        removeExecutionContextArtifact($path);
        if (isset($report)) {
            $directory = dirname($report['artifact']);
            unlink($report['artifact']);
            unlink($directory . '/manifest.json');
            rmdir($directory);
            rmdir($path . '.builds');
        }
    }
})->with(['dynamic', 'compiled']);
