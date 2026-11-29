<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;

require_once __DIR__ . '/RuntimeFeaturesBench.php';

#[Revs(100)]
#[Iterations(5)]
#[Warmup(1)]
final class RuntimeColdControlsBench
{
    private int $macroSequence = 0;

    private ?int $sink = null;

    /**
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \RuntimeException
     */
    public function benchMacroBulkOverwriteLockDisabled(): void
    {
        RuntimeUnlockedMacros::mix(new RuntimeMixin());
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \RuntimeException
     */
    public function benchMacroBulkOverwriteLockEnabled(): void
    {
        RuntimeLockedMacros::mix(new RuntimeMixin());
    }

    /**
     * @throws \RuntimeException
     */
    public function benchMacroRegistrationLockDisabled(): void
    {
        RuntimeUnlockedMacros::macro('registered-' . ++$this->macroSequence, static fn(): int => 1);
    }

    /**
     * @throws \RuntimeException
     */
    public function benchMacroRegistrationLockEnabled(): void
    {
        RuntimeLockedMacros::macro('registered-' . ++$this->macroSequence, static fn(): int => 1);
    }

    #[AfterMethods('verifyNativeResult')]
    public function benchNativeFunction(): void
    {
        $this->sink = runtimeBenchmarkFunction();
    }

    #[AfterMethods('verifyNativeResult')]
    public function benchNativeStaticMethod(): void
    {
        $this->sink = RuntimeStaticTarget::run();
    }

    /** @throws \RuntimeException */
    public function verifyNativeResult(): void
    {
        if ($this->sink !== 1) {
            throw new \RuntimeException('Native benchmark returned an unexpected value.');
        }
        $this->sink = null;
    }
}
