<?php

declare(strict_types=1);
use Infocyph\InterMix\Fence\Single;

final class SingleTraitTest
{
    use Single;
}

beforeEach(function () {
    SingleTraitTest::clearInstances();
});

test('it creates only one instance', function () {
    $i1 = SingleTraitTest::instance();
    $i2 = SingleTraitTest::instance();

    testRequireInstance($i1, SingleTraitTest::class);
    expect($i1)->toBe($i2);
});

test('it clears the singleton instance', function () {
    SingleTraitTest::instance();
    SingleTraitTest::clearInstances();

    expect(SingleTraitTest::countInstances())->toBe(0);
});

final class TypedSingleConstantConsumer
{
    use Single;

    public const bool FENCE_KEYED = false;
    public const int FENCE_LIMIT = 1;
}

test('preserves composition with matching typed singleton constants', function (): void {
    TypedSingleConstantConsumer::reset();

    try {
        $first = TypedSingleConstantConsumer::instance('first');

        expect(TypedSingleConstantConsumer::instance('second'))->toBe($first)
            ->and(TypedSingleConstantConsumer::countInstances())->toBe(1);
    } finally {
        TypedSingleConstantConsumer::reset();
    }
});
