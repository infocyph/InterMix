<?php

declare(strict_types=1);

use Infocyph\InterMix\Exceptions\LimitExceededException;
use Infocyph\InterMix\Fence\Limit;

final class LimitTraitTest
{
    use Limit;
}

beforeEach(function () {
    LimitTraitTest::reset();
});

test('it creates instances up to the defined limit', function () {
    $first  = LimitTraitTest::instance('first');
    $second = LimitTraitTest::instance('second');

    testRequireInstance($first, LimitTraitTest::class);
    testRequireInstance($second, LimitTraitTest::class);
    expect($first)->not->toBe($second);
});

test('it throws an exception when exceeding the limit', function () {
    LimitTraitTest::instance('first');
    LimitTraitTest::instance('second');

    LimitTraitTest::instance('third');
})->throws(
    LimitExceededException::class,
    'Instance limit of 2 exceeded for LimitTraitTest'
);

test('it allows setting a new limit', function () {
    LimitTraitTest::setLimit(3);

    $one   = LimitTraitTest::instance('one');
    $two   = LimitTraitTest::instance('two');
    $three = LimitTraitTest::instance('three');

    testRequireInstance($three, LimitTraitTest::class);
    expect($one)->not->toBe($two)
        ->and($two)->not->toBe($three)
        ->and($one)->not->toBe($three);
});

test('clearInstances preserves an override while reset restores the declared limit', function () {
    LimitTraitTest::setLimit(3);
    LimitTraitTest::clearInstances();

    LimitTraitTest::instance('one');
    LimitTraitTest::instance('two');
    LimitTraitTest::instance('three');

    LimitTraitTest::reset();
    LimitTraitTest::instance('one');
    LimitTraitTest::instance('two');

    expect(fn() => LimitTraitTest::instance('three'))
        ->toThrow(LimitExceededException::class);
});

final class LegacyLimitConstantConsumer
{
    use Limit;

    public const FENCE_KEYED = true;
    public const FENCE_LIMIT = 2;
}

test('preserves composition with existing untyped limit constants', function (): void {
    LegacyLimitConstantConsumer::reset();

    try {
        $first = LegacyLimitConstantConsumer::instance('first');
        $second = LegacyLimitConstantConsumer::instance('second');

        expect($first)->not->toBe($second)
            ->and(LegacyLimitConstantConsumer::countInstances())->toBe(2)
            ->and(fn () => LegacyLimitConstantConsumer::instance('third'))
            ->toThrow(LimitExceededException::class);
    } finally {
        LegacyLimitConstantConsumer::reset();
    }
});
