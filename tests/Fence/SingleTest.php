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

final class LegacySingleConstantConsumer
{
    use Single;

    public const FENCE_KEYED = false;
    public const FENCE_LIMIT = 1;
}

test('preserves composition with existing untyped singleton constants', function (): void {
    LegacySingleConstantConsumer::reset();

    try {
        $first = LegacySingleConstantConsumer::instance('first');

        expect(LegacySingleConstantConsumer::instance('second'))->toBe($first)
            ->and(LegacySingleConstantConsumer::countInstances())->toBe(1);
    } finally {
        LegacySingleConstantConsumer::reset();
    }
});
