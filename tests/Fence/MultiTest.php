<?php

declare(strict_types=1);
use Infocyph\InterMix\Fence\Multi;

final class MultiTraitTest
{
    use Multi;
}

beforeEach(function () {
    MultiTraitTest::clearInstances();
});

test('it creates unique instances for different keys', function () {
    $a = MultiTraitTest::instance('key1');
    $b = MultiTraitTest::instance('key2');

    expect($a)->not->toBe($b)
        ->and($a)->toBeInstanceOf(MultiTraitTest::class);
});

test('it retrieves the same instance for the same key', function () {
    $x = MultiTraitTest::instance('same');
    $y = MultiTraitTest::instance('same');

    expect($x)->toBe($y);
});

test('it clears all instances', function () {
    MultiTraitTest::instance('foo');
    MultiTraitTest::instance('bar');

    MultiTraitTest::clearInstances();

    expect(MultiTraitTest::getInstances())->toBeEmpty();
});

final class TypedMultiConstantConsumer
{
    use Multi;

    public const bool FENCE_KEYED = true;
    public const int FENCE_LIMIT = PHP_INT_MAX;
}

test('preserves composition with matching typed multiton constants', function (): void {
    TypedMultiConstantConsumer::reset();

    try {
        $first = TypedMultiConstantConsumer::instance('first');
        $second = TypedMultiConstantConsumer::instance('second');

        expect($first)->not->toBe($second)
            ->and(TypedMultiConstantConsumer::instance('first'))->toBe($first)
            ->and(TypedMultiConstantConsumer::countInstances())->toBe(2);
    } finally {
        TypedMultiConstantConsumer::reset();
    }
});
