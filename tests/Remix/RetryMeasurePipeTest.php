<?php

declare(strict_types=1);

it('retry() eventually succeeds', function () {
    $tries = 0;
    $val   = retry(
        3,
        function () use (&$tries) {
            if (++$tries < 3) {
                throw new RuntimeException('fail');
            }
            return 'ok';
        },
        fn () => true,          // always retry
        delayMs: 0
    );
    expect($val)->toBe('ok')->and($tries)->toBe(3);
});

it('propagates the last callback failure when another backoff delay cannot be represented', function (): void {
    $calls = 0;
    $failure = new RuntimeException('original callback error');
    $callback = static function () use (&$calls, $failure): never {
        ++$calls;
        throw $failure;
    };

    expect(testRequireThrown(fn(): mixed => retry(3, $callback, delayMs: 1, backoff: PHP_FLOAT_MAX), RuntimeException::class))
        ->toBe($failure)
        ->and($calls)->toBe(2);
});

it('measure() records elapsed time', function () {
    $elapsed = null;
    $val     = measure(fn () => 'done', $elapsed);
    expect($val)->toBe('done')->and($elapsed)->toBeGreaterThanOrEqual(0);
});
