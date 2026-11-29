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

final class LegacyMultiConstantConsumer
{
    use Multi;

    public const FENCE_KEYED = true;
    public const FENCE_LIMIT = PHP_INT_MAX;
}

test('preserves composition with existing untyped multiton constants', function (): void {
    LegacyMultiConstantConsumer::reset();

    try {
        $first = LegacyMultiConstantConsumer::instance('first');
        $second = LegacyMultiConstantConsumer::instance('second');

        expect($first)->not->toBe($second)
            ->and(LegacyMultiConstantConsumer::instance('first'))->toBe($first)
            ->and(LegacyMultiConstantConsumer::countInstances())->toBe(2);
    } finally {
        LegacyMultiConstantConsumer::reset();
    }
});
