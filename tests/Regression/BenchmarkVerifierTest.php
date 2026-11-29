<?php

declare(strict_types=1);

use Infocyph\InterMix\Benchmarks\CompiledRuntimeBench;
use Infocyph\InterMix\Benchmarks\IntermixBench;
use Infocyph\InterMix\Benchmarks\ProductionRequestPathBench;
use Infocyph\InterMix\Benchmarks\RequestPathBench;
use Infocyph\InterMix\Benchmarks\StructuredScopeBench;

require_once __DIR__ . '/../../benchmarks/CompiledRuntimeBench.php';
require_once __DIR__ . '/../../benchmarks/IntermixBench.php';
require_once __DIR__ . '/../../benchmarks/ProductionRequestPathBench.php';
require_once __DIR__ . '/../../benchmarks/RequestPathBench.php';
require_once __DIR__ . '/../../benchmarks/StructuredScopeBench.php';

it('requires fresh benchmark results rather than accepting a previously consumed result', function (): void {
    $compiled = new CompiledRuntimeBench();
    $compiled->benchNativeTransientGraph();
    $compiled->verifyResult();
    expect($compiled->verifyResult(...))->toThrow(RuntimeException::class);

    $dynamic = new IntermixBench();
    $dynamic->benchManualObjectGraph();
    $dynamic->verifyResult();
    expect($dynamic->verifyResult(...))->toThrow(RuntimeException::class);

    $production = new ProductionRequestPathBench();
    $production->benchNativeTransientGraph();
    $production->verifyResult();
    expect($production->verifyResult(...))->toThrow(RuntimeException::class);

    $request = new RequestPathBench();
    $request->benchNativeGraph();
    $request->verifyResult();
    expect($request->verifyResult(...))->toThrow(RuntimeException::class);

    $scope = new StructuredScopeBench();
    $scope->benchSequentialDynamicResolved();
    $scope->verifyResult();
    expect($scope->verifyResult(...))->toThrow(RuntimeException::class);
});
