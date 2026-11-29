<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Fiber;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Internal\ContainerAccess;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Exceptions\ContainerException;
use RuntimeException;
use stdClass;

final class StructuredScopeLeaf {}

it('keeps nested child frames carrier-local while sharing the attached parent scope', function () {
    $container = ContainerBuilder::create(uniqid('structured_nested_'))
        ->autowire('leaf', StructuredScopeLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();
    testEnterScope($container, 'request');
    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $child = static function () use ($container, $context): mixed {
        return $container->withinScopeContext($context, static function (Container $active): array {
            testEnterScope($active, 'nested');
            $nested = $active->get('leaf');
            expect(Fiber::suspend($nested))->toBeNull();

            testLeaveScope($active);
            $restored = $active->get('leaf');
            expect(Fiber::suspend($restored))->toBeNull();

            return [$nested, $restored];
        });
    };

    $fiberA = new Fiber($child);
    $fiberB = new Fiber($child);
    $nestedA = $fiberA->start();
    $nestedB = $fiberB->start();

    expect($nestedA)->toBeInstanceOf(StructuredScopeLeaf::class)
        ->and($nestedB)->toBeInstanceOf(StructuredScopeLeaf::class)
        ->and($nestedA)->not->toBe($parent)
        ->and($nestedB)->not->toBe($parent)
        ->and($nestedA)->not->toBe($nestedB)
        ->and($container->get('leaf'))->toBe($parent);

    $restoredA = $fiberA->resume();
    expect($restoredA)->toBe($parent)
        ->and($fiberB->isSuspended())->toBeTrue()
        ->and($container->get('leaf'))->toBe($parent);

    $restoredB = $fiberB->resume();
    expect($restoredB)->toBe($parent);

    $fiberA->resume();
    $fiberB->resume();

    $resultA = $fiberA->getReturn();
    $resultB = $fiberB->getReturn();
    if (!is_array($resultA) || !array_is_list($resultA) || count($resultA) !== 2
        || !is_array($resultB) || !array_is_list($resultB) || count($resultB) !== 2) {
        throw new RuntimeException('Expected two scope results from each carrier.');
    }
    expect($resultA[0])->toBe($nestedA)
        ->and($resultA[1])->toBe($parent)
        ->and($resultB[0])->toBe($nestedB)
        ->and($resultB[1])->toBe($parent);

    testLeaveScope($container);
});

it('rejects owner close while a child attachment is live without firing the owner hook', function () {
    $leaves = [];
    $container = ContainerBuilder::create(uniqid('structured_owner_live_'))
        ->autowire('leaf', StructuredScopeLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->onScopeLeave('request', static function (string $scope) use (&$leaves): void {
            $leaves[] = $scope;
        })
        ->build();
    testEnterScope($container, 'request');
    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $child = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static function (Container $active): StructuredScopeLeaf {
            $leaf = testRequireInstance($active->get('leaf'), StructuredScopeLeaf::class);
            expect(Fiber::suspend())->toBeNull();

            return $leaf;
        },
    ));
    $child->start();

    expect(fn() => testLeaveScope($container))
        ->toThrow(ContainerException::class, 'child execution carriers are still attached');
    expect($leaves)->toBe([])
        ->and($container->get('leaf'))->toBe($parent);

    $child->resume();
    expect($child->getReturn())->toBe($parent);

    testLeaveScope($container);
    expect($leaves)->toBe(['request']);
});

it('rejects hook-free owner and attached-carrier closure while the shared scope is live', function (): void {
    $container = ContainerBuilder::create(uniqid('structured_hook_free_'))
        ->autowire('leaf', StructuredScopeLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->build();
    testEnterScope($container, 'request');
    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $child = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static function (Container $active): mixed {
            expect(fn() => testLeaveScope($active))
                ->toThrow(ContainerException::class, 'Cannot leave an attached scope context');
            expect(Fiber::suspend())->toBeNull();

            return $active->get('leaf');
        },
    ));
    $child->start();

    expect(fn() => testLeaveScope($container))
        ->toThrow(ContainerException::class, 'child execution carriers are still attached')
        ->and($container->get('leaf'))->toBe($parent);

    $child->resume();
    expect($child->getReturn())->toBe($parent);
    testLeaveScope($container);
    expect(fn(): mixed => $container->get('leaf'))->toThrow(ContainerException::class);
});

it('fails deterministically when sibling carriers cold-resolve the same scoped service', function () {
    $calls = 0;
    $container = ContainerBuilder::create(uniqid('structured_construct_'))
        ->factory(
            'cold',
            static function () use (&$calls): stdClass {
                ++$calls;
                if ($calls === 1 && Fiber::getCurrent() instanceof Fiber) {
                    expect(Fiber::suspend())->toBeNull();
                }

                return new stdClass();
            },
            lifetime: LifetimeEnum::Scoped,
        )
        ->build();
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    $first = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static fn(Container $active): stdClass => testRequireInstance($active->get('cold'), stdClass::class),
    ));
    $first->start();
    expect($first->isSuspended())->toBeTrue();

    $second = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static fn(Container $active): stdClass => testRequireInstance($active->get('cold'), stdClass::class),
    ));
    expect(fn(): mixed => $second->start())
        ->toThrow(ContainerException::class, 'already being constructed by another execution carrier');

    $first->resume();
    $resolved = $first->getReturn();

    expect($resolved)->toBeInstanceOf(stdClass::class)
        ->and($container->get('cold'))->toBe($resolved)
        ->and($calls)->toBe(1);

    testLeaveScope($container);
});

it('clears a failed scoped construction guard so a later carrier can retry', function () {
    $calls = 0;
    $container = ContainerBuilder::create(uniqid('structured_construct_failure_'))
        ->factory(
            'cold',
            static function () use (&$calls): stdClass {
                ++$calls;
                if ($calls === 1) {
                    throw new RuntimeException('expected construction failure');
                }

                return new stdClass();
            },
            lifetime: LifetimeEnum::Scoped,
        )
        ->build();
    testEnterScope($container, 'request');
    $context = $container->captureScopeContext();

    $first = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static fn(Container $active): stdClass => testRequireInstance($active->get('cold'), stdClass::class),
    ));
    expect(fn(): mixed => $first->start())
        ->toThrow(ContainerException::class);

    $second = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static fn(Container $active): stdClass => testRequireInstance($active->get('cold'), stdClass::class),
    ));
    $second->start();

    expect($second->getReturn())->toBeInstanceOf(stdClass::class)
        ->and($calls)->toBe(2);

    testLeaveScope($container);
});

it('resets only the current owned execution carrier in LIFO hook order and is idempotent', function () {
    $leaves = [];
    $builder = ContainerBuilder::create(uniqid('structured_reset_owned_'));
    foreach (['request', 'nested'] as $scope) {
        $builder->onScopeLeave($scope, static function (string $left) use (&$leaves): void {
            $leaves[] = $left;
        });
    }
    $container = $builder->build();

    $fiber = new Fiber(static function () use ($container): array {
        testEnterScope($container, 'request');
        testEnterScope($container, 'nested');
        $container->resetCurrentExecutionScope();
        $container->resetCurrentExecutionScope();

        testEnterScope($container, 'fresh');
        $scope = ContainerAccess::repository($container)->getScope();
        testLeaveScope($container);

        return [$scope, ContainerAccess::repository($container)->getScope()];
    });
    $fiber->start();

    expect($leaves)->toBe(['nested', 'request'])
        ->and($fiber->getReturn())->toBe(['fresh', 'root']);
});

it('resets an attached carrier by unwinding child frames and detaching without closing the owner', function () {
    $leaves = [];
    $builder = ContainerBuilder::create(uniqid('structured_reset_attached_'))
        ->autowire('leaf', StructuredScopeLeaf::class, lifetime: LifetimeEnum::Scoped);
    foreach (['request', 'nested'] as $scope) {
        $builder->onScopeLeave($scope, static function (string $left) use (&$leaves): void {
            $leaves[] = $left;
        });
    }
    $container = $builder->build();
    testEnterScope($container, 'request');
    $parent = $container->get('leaf');
    $context = $container->captureScopeContext();

    $child = new Fiber(static function () use ($container, $context): StructuredScopeLeaf {
        $container->withinScopeContext($context, static function (Container $active): void {
            testEnterScope($active, 'nested');
            $active->get('leaf');
            $active->resetCurrentExecutionScope();
            $active->resetCurrentExecutionScope();
        });

        testEnterScope($container, 'independent');
        $fresh = testRequireInstance($container->get('leaf'), StructuredScopeLeaf::class);
        testLeaveScope($container);

        return $fresh;
    });
    $child->start();

    expect($leaves)->toBe(['nested'])
        ->and($child->getReturn())->not->toBe($parent)
        ->and($container->get('leaf'))->toBe($parent);

    testLeaveScope($container);
    expect($leaves)->toBe(['nested', 'request']);
});
