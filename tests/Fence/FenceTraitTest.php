<?php

declare(strict_types=1);

use Infocyph\InterMix\Exceptions\LimitExceededException;
use Infocyph\InterMix\Exceptions\RequirementException;
use Infocyph\InterMix\Fence\Fence;

final class DummyFence
{
    use Fence;

    // Configure as a keyed multiton with a limit of 2
    public const FENCE_KEYED = true;
    public const FENCE_LIMIT = 2;
}

beforeEach(function () {
    DummyFence::clearInstances();
});

test('dummy fence acts as multiton with limit', function () {
    $a = DummyFence::instance('A');
    $b = DummyFence::instance('B');

    expect($a)->not->toBe($b);

    // third instance should exceed the limit
    DummyFence::instance('C');
})->throws(
    LimitExceededException::class,
    'Instance limit of 2 exceeded for DummyFence'
);

test('requirements enforcement', function () {
    // both extension and class missing
    $constraints = [
        'extensions' => ['nonexistent_ext'],
        'classes'    => ['NonExistentClass'],
    ];

    expect(fn () => DummyFence::instance('X', $constraints))
        ->toThrow(RequirementException::class)
        ->and(fn () => DummyFence::instance('Y', ['extensions' => ['json']]))
        ->not->toThrow(RequirementException::class);  // 'json' is typically loaded
});

test('existing instance retrieval bypasses requirement checks', function () {
    $first = DummyFence::instance('cached');

    $second = DummyFence::instance('cached', [
        'extensions' => ['nonexistent_ext'],
        'classes' => ['NonExistentClass'],
    ]);

    expect($second)->toBe($first);
});

test('introspection methods work', function () {
    DummyFence::instance('one');
    DummyFence::instance('two');

    expect(DummyFence::countInstances())->toBe(2)
        ->and(DummyFence::getKeys())->toContain('one', 'two')
        ->and(DummyFence::hasInstance('one'))->toBeTrue()
        ->and(DummyFence::hasInstance('none'))->toBeFalse();
});

test('clearInstances resets state', function () {
    DummyFence::instance('any');
    DummyFence::clearInstances();

    expect(DummyFence::countInstances())->toBe(0);
});

class InheritedFenceParent
{
    use Fence;
}

final class InheritedFenceChild extends InheritedFenceParent {}

test('inherited fence registries and overrides are isolated by concrete class', function (): void {
    InheritedFenceParent::reset();
    InheritedFenceChild::reset();

    try {
        InheritedFenceParent::setLimit(1);
        $parent = InheritedFenceParent::instance('shared');
        $child = InheritedFenceChild::instance('shared');
        InheritedFenceChild::instance('second');

        expect($parent::class)->toBe(InheritedFenceParent::class)
            ->and($child::class)->toBe(InheritedFenceChild::class)
            ->and(InheritedFenceParent::instance('shared'))->toBe($parent)
            ->and(InheritedFenceChild::instance('shared'))->toBe($child)
            ->and(InheritedFenceParent::countInstances())->toBe(1)
            ->and(InheritedFenceChild::countInstances())->toBe(2);

        InheritedFenceParent::reset();
        expect(InheritedFenceParent::countInstances())->toBe(0)
            ->and(InheritedFenceChild::countInstances())->toBe(2);
    } finally {
        InheritedFenceParent::reset();
        InheritedFenceChild::reset();
    }
});

test('numeric fence keys remain strings in key introspection', function (): void {
    $instance = DummyFence::instance('123');

    expect(DummyFence::getKeys())->toBe(['123'])
        ->and(DummyFence::getInstances()[123])->toBe($instance)
        ->and(DummyFence::hasInstance('123'))->toBeTrue();
});

final class RequiredConstructorFence
{
    use Fence;

    public function __construct(public readonly string $name) {}
}

final class PrivateConstructorFence
{
    use Fence;

    private function __construct() {}
}

test('rejects required constructor arguments without registering a partial instance', function (): void {
    RequiredConstructorFence::reset();
    expect(RequiredConstructorFence::instance(...))->toThrow(ArgumentCountError::class, 'zero-argument constructor')
        ->and(RequiredConstructorFence::countInstances())->toBe(0);
});

test('preserves a consumer-owned private zero-argument constructor', function (): void {
    PrivateConstructorFence::reset();
    try {
        $instance = PrivateConstructorFence::instance();
        expect(PrivateConstructorFence::instance())->toBe($instance)
            ->and(PrivateConstructorFence::countInstances())->toBe(1);
    } finally {
        PrivateConstructorFence::reset();
    }
});
