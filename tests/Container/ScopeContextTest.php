<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Fiber;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\ScopeContext;
use Infocyph\InterMix\Exceptions\ContainerException;
use RuntimeException;
use stdClass;

it('distinguishes physical carrier isolation from explicit logical scope sharing', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_identity_'));
    $container->scoped('leaf', stdClass::class);
    testEnterScope($container, 'request');

    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $isolated = new Fiber(static function () use ($container): stdClass {
        testEnterScope($container, 'request');
        $leaf = testRequireInstance($container->get('leaf'), stdClass::class);
        testLeaveScope($container);

        return $leaf;
    });
    $isolated->start();

    $attached = new Fiber(static fn(): stdClass => testRequireInstance($container->withinScopeContext(
        $context,
        static fn(Container $active): stdClass => testRequireInstance($active->get('leaf'), stdClass::class),
    ), stdClass::class));
    $attached->start();

    expect($isolated->getReturn())->not->toBe($parent)
        ->and($attached->getReturn())->toBe($parent);

    testLeaveScope($container);
});

it('captures an opaque scope context only from an active logical scope', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_capture_'));

    expect(fn() => $container->captureScopeContext())
        ->toThrow(ContainerException::class, 'without an active scope');

    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    testRequireInstance($context, ScopeContext::class);

    testLeaveScope($container);
});

it('preserves materialized scoped identity and seeds when sequential state is promoted', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_promotion_'));
    $container->scoped('leaf', stdClass::class)
        ->scoped('nullable', stdClass::class);
    testEnterScope($container, 'request', ['nullable' => null]);

    $beforeCapture = $container->get('leaf');
    $context = $container->captureScopeContext();
    $afterCapture = $container->get('leaf');

    $child = new Fiber(static fn(): array => $container->withinScopeContext(
        $context,
        static fn(Container $active): array => [
            $active->get('leaf'),
            $active->get('nullable'),
        ],
    ));
    $child->start();
    $result = $child->getReturn();
    if (!is_array($result) || !array_is_list($result) || count($result) !== 2) {
        throw new RuntimeException('Expected scoped leaf and nullable seed.');
    }
    [$childLeaf, $childNull] = $result;

    expect($afterCapture)->toBe($beforeCapture)
        ->and($childLeaf)->toBe($beforeCapture)
        ->and($childNull)->toBeNull();

    testLeaveScope($container);
});

it('shares one logical scope across sibling execution carriers only when explicitly attached', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_siblings_'));
    $container->scoped('leaf', stdClass::class);
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    $fiberA = new Fiber(static fn(): stdClass => testRequireInstance($container->withinScopeContext(
        $context,
        static fn(Container $active): stdClass => testRequireInstance($active->get('leaf'), stdClass::class),
    ), stdClass::class));
    $fiberB = new Fiber(static fn(): stdClass => testRequireInstance($container->withinScopeContext(
        $context,
        static fn(Container $active): stdClass => testRequireInstance($active->get('leaf'), stdClass::class),
    ), stdClass::class));

    $fiberA->start();
    $fiberB->start();

    expect($fiberA->getReturn())->toBe($fiberB->getReturn())
        ->and($container->get('leaf'))->toBe($fiberA->getReturn());

    testLeaveScope($container);
});

it('keeps overlapping sibling attachments on the same logical scope', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_overlapping_siblings_'));
    $container->scoped('leaf', stdClass::class);
    testEnterScope($container, 'request');
    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $fiberA = new Fiber(static fn(): stdClass => testRequireInstance($container->withinScopeContext(
        $context,
        static function (Container $active): stdClass {
            $leaf = $active->get('leaf');
            expect(Fiber::suspend($leaf))->toBeNull();

            return testRequireInstance($active->get('leaf'), stdClass::class);
        },
    ), stdClass::class));
    $fiberB = new Fiber(static fn(): stdClass => testRequireInstance($container->withinScopeContext(
        $context,
        static function (Container $active): stdClass {
            $leaf = $active->get('leaf');
            expect(Fiber::suspend($leaf))->toBeNull();

            return testRequireInstance($active->get('leaf'), stdClass::class);
        },
    ), stdClass::class));

    $firstA = $fiberA->start();
    $firstB = $fiberB->start();

    expect($fiberA->isSuspended())->toBeTrue()
        ->and($fiberB->isSuspended())->toBeTrue()
        ->and($firstA)->toBe($parent)
        ->and($firstB)->toBe($parent);

    $fiberA->resume();
    $fiberB->resume();

    expect($fiberA->getReturn())->toBe($parent)
        ->and($fiberB->getReturn())->toBe($parent);

    testLeaveScope($container);
});

it('does not fire the owning scope leave hook when children attach or detach', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_owner_hook_'));
    $calls = [];
    $container->onScopeLeave(
        'request',
        static function (string $scope) use (&$calls): void {
            $calls[] = $scope;
        },
    );
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    $fiberA = new Fiber(static fn(): null => $container->withinScopeContext(
        $context,
        static fn(): null => null,
    ));
    $fiberB = new Fiber(static fn(): null => $container->withinScopeContext(
        $context,
        static fn(): null => null,
    ));
    $fiberA->start();
    $fiberB->start();

    expect($calls)->toBe([]);

    testLeaveScope($container);

    expect($calls)->toBe(['request']);
});

it('propagates a logical scope captured from a parent Fiber to a child Fiber', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_fiber_parent_'));
    $container->scoped('leaf', stdClass::class);

    $parentFiber = new Fiber(static function () use ($container): array {
        testEnterScope($container, 'request');
        $parent = $container->get('leaf');
        $context = $container->captureScopeContext();

        $childFiber = new Fiber(static fn(): stdClass => testRequireInstance($container->withinScopeContext(
            $context,
            static fn(Container $active): stdClass => testRequireInstance($active->get('leaf'), stdClass::class),
        ), stdClass::class));
        $childFiber->start();
        $child = $childFiber->getReturn();

        testLeaveScope($container);

        return [$parent, $child];
    });
    $parentFiber->start();
    $result = $parentFiber->getReturn();
    if (!is_array($result) || !array_is_list($result) || count($result) !== 2) {
        throw new RuntimeException('Expected parent and child scope values.');
    }
    [$parent, $child] = $result;

    expect($child)->toBe($parent);
});

it('rejects a scope context owned by another container', function () {
    $owner = new ConfigurationContainer(uniqid('scope_context_owner_'));
    $foreign = new ConfigurationContainer(uniqid('scope_context_foreign_'));
    testEnterScope($owner, 'request');
    $context = $owner->captureScopeContext();

    $fiber = new Fiber(static fn(): mixed => $foreign->withinScopeContext(
        $context,
        static fn(Container $active): mixed => $active,
    ));

    expect(fn(): mixed => $fiber->start())
        ->toThrow(ContainerException::class, 'different container');

    testLeaveScope($owner);
});

it('rejects forged scope-context implementations', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_forged_'));
    $forged = new class implements ScopeContext {};
    $fiber = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $forged,
        static fn(Container $active): mixed => $active,
    ));

    expect(fn(): mixed => $fiber->start())
        ->toThrow(ContainerException::class, 'different container');
});

it('rejects a captured context after its owning scope closes', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_stale_'));
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();
    testLeaveScope($container);

    $fiber = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static fn(Container $active): mixed => $active,
    ));

    expect(fn(): mixed => $fiber->start())
        ->toThrow(ContainerException::class, 'no longer active');
});

it('does not allow scope contexts to be serialized', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_serialize_'));
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    expect(fn() => serialize($context))
        ->toThrow(ContainerException::class, 'cannot be serialized');

    testLeaveScope($container);
});

it('detaches an attached scope context when the child callback throws', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_throw_'));
    $container->scoped('leaf', stdClass::class);
    testEnterScope($container, 'request');
    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $fiber = new Fiber(static function () use ($container, $context): stdClass {
        try {
            $container->withinScopeContext(
                $context,
                static function (Container $active): never {
                    $active->get('leaf');

                    throw new RuntimeException('expected child failure');
                },
            );
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'expected child failure') {
                throw $exception;
            }
        }

        testEnterScope($container, 'independent');
        $fresh = testRequireInstance($container->get('leaf'), stdClass::class);
        testLeaveScope($container);

        return $fresh;
    });
    $fiber->start();

    expect($fiber->getReturn())->not->toBe($parent);

    testLeaveScope($container);
});

it('unwinds nested child scopes before detaching an attached context after failure', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_nested_throw_'));
    $container->scoped('leaf', stdClass::class);
    $nestedLeaves = [];
    $container->onScopeLeave(
        'nested',
        static function (string $scope) use (&$nestedLeaves): void {
            $nestedLeaves[] = $scope;
        },
    );
    testEnterScope($container, 'request');
    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $fiber = new Fiber(static function () use ($container, $context): stdClass {
        try {
            $container->withinScopeContext(
                $context,
                static function (Container $active): never {
                    testEnterScope($active, 'nested');
                    $active->get('leaf');

                    throw new RuntimeException('expected nested failure');
                },
            );
        } catch (RuntimeException $exception) {
            if ($exception->getMessage() !== 'expected nested failure') {
                throw $exception;
            }
        }

        testEnterScope($container, 'independent');
        $fresh = testRequireInstance($container->get('leaf'), stdClass::class);
        testLeaveScope($container);

        return $fresh;
    });
    $fiber->start();

    expect($nestedLeaves)->toBe(['nested'])
        ->and($fiber->getReturn())->not->toBe($parent);

    testLeaveScope($container);
});

it('rejects attachment when the target carrier already owns a scope', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_busy_'));
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    $fiber = new Fiber(static function () use ($container, $context): void {
        testEnterScope($container, 'independent');

        try {
            $container->withinScopeContext($context, static fn(): null => null);
        } finally {
            testLeaveScope($container);
        }
    });

    expect(fn(): mixed => $fiber->start())
        ->toThrow(ContainerException::class, 'already has an active scope');

    testLeaveScope($container);
});

it('rejects direct scope replacement after logical scope propagation starts', function () {
    $container = new ConfigurationContainer(uniqid('scope_context_direct_replacement_'));
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    expect(fn() => $container->getRepository()->setScope('replacement'))
        ->toThrow(ContainerException::class, 'Cannot replace a propagated logical scope');

    $fiber = new Fiber(static fn(): string => $container->withinScopeContext(
        $context,
        static function (ConfigurationContainer $active): string {
            expect(fn() => $active->getRepository()->setScope('replacement'))
                ->toThrow(ContainerException::class, 'Cannot replace a propagated logical scope');

            return $active->getRepository()->getScope();
        },
    ));
    $fiber->start();

    expect($fiber->getReturn())->toBe('request');

    testLeaveScope($container);
});
