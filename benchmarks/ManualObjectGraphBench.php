<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use PhpBench\Attributes\AfterMethods;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;

require_once __DIR__ . '/IntermixBench.php';

#[Revs(200)]
#[Iterations(5)]
#[Warmup(1)]
final class ManualObjectGraphBench
{
    private ?int $sink = null;

    #[AfterMethods('verifyResult')]
    public function benchManualObjectGraph(): void
    {
        $this->sink = (new BenchService(new BenchRepository(new BenchConfig(), new BenchLogger())))->handle(1);
    }

    /** @throws \RuntimeException */
    public function verifyResult(): void
    {
        if ($this->sink !== 2) {
            throw new \RuntimeException('Manual graph benchmark did not produce the expected result.');
        }
        $this->sink = null;
    }
}
