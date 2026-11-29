<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use RuntimeException;

require_once __DIR__ . '/../../benchmarks/CompiledRuntimeBench.php';
require_once __DIR__ . '/../../benchmarks/BenchmarkInput.php';
require_once __DIR__ . '/../../benchmarks/HostAcceptance.php';
require_once __DIR__ . '/../../benchmarks/ManualObjectGraphBench.php';
require_once __DIR__ . '/../../benchmarks/ProductionRequestPathBench.php';
require_once __DIR__ . '/../../benchmarks/RequestPathBench.php';
require_once __DIR__ . '/../../benchmarks/StructuredScopeBench.php';

it('requires fresh benchmark results rather than accepting a previously consumed result', function (): void {
    $compiled = new CompiledRuntimeBench();
    $compiled->benchNativeTransientGraph();
    $compiled->verifyResult();
    expect($compiled->verifyResult(...))->toThrow(RuntimeException::class);

    $dynamic = new ManualObjectGraphBench();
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

it('validates compiled runtime benchmark subjects outside the timed runner', function (): void {
    $benchmark = new CompiledRuntimeBench();

    $benchmark->benchArrayMapTransientGraph();
    $benchmark->verifyResult();

    $benchmark->benchCompiledTransientGraph();
    $benchmark->verifyResult();

    $benchmark->benchCompiledWarmSingleton();
    $benchmark->verifyResult();

    $benchmark->benchDynamicTransientGraph();
    $benchmark->verifyResult();

    $benchmark->benchDynamicWarmSingleton();
    $benchmark->verifyResult();

    $benchmark->benchStaticTransientGraph();
    $benchmark->verifyResult();

    $benchmark->benchStaticWarmSingleton();
    $benchmark->verifyResult();
});

it('validates request path benchmark subjects outside the timed runner', function (): void {
    $benchmark = new RequestPathBench();

    $benchmark->benchColdContainerConstruction();
    $benchmark->verifyResult();

    $benchmark->benchColdRegister10();
    $benchmark->verifyResult();

    $benchmark->benchColdRegister50();
    $benchmark->verifyResult();

    $benchmark->benchColdRegister100();
    $benchmark->verifyResult();

    $benchmark->benchFirstAutowiredGraph();
    $benchmark->verifyResult();

    $benchmark->benchFirstDiClosure();
    $benchmark->verifyResult();

    $benchmark->benchFirstMethodInvocation();
    $benchmark->verifyResult();

    $benchmark->benchFirstScopedResolution();
    $benchmark->verifyResult();

    $benchmark->benchFirstSingletonResolution();
    $benchmark->verifyResult();

    $benchmark->benchHotOneDependencyClosure();
    $benchmark->verifyResult();

    $benchmark->benchHotScopedResolution();
    $benchmark->verifyResult();

    $benchmark->benchHotSingletonResolution();
    $benchmark->verifyResult();
});

it('validates structured scope benchmark subjects outside the timed runner', function (): void {
    $benchmark = new StructuredScopeBench();

    $benchmark->benchCompiledAttachedResolved();
    $benchmark->verifyResult();

    $benchmark->benchDynamicAttachedNestedRoundTrip();
    $benchmark->verifyResult();

    $benchmark->benchDynamicAttachedResolved();
    $benchmark->verifyResult();

    $benchmark->benchDynamicCaptureContext();
    $benchmark->verifyResult();

    $benchmark->benchFiberIsolatedScopeRoundTrip();
    $benchmark->verifyResult();

    $benchmark->benchSequentialCompiledResolved();
    $benchmark->verifyResult();
});

it('validates production request path benchmark subjects outside the timed runner', function (): void {
    $benchmark = new ProductionRequestPathBench();

    $benchmark->benchArtifactLoad();
    $benchmark->verifyResult();

    $benchmark->benchCompiledControllerInvocation();
    $benchmark->verifyResult();

    $benchmark->benchCompiledControllerRuntimeParameter();
    $benchmark->verifyResult();

    $benchmark->benchCompiledDeclaredInput();
    $benchmark->verifyResult();

    $benchmark->benchCompiledPrivateInject();
    $benchmark->verifyPrivateInjectResult();

    $benchmark->benchCompiledPublicMethodPath();
    $benchmark->verifyResult();

    $benchmark->benchCompiledScopedGraph();
    $benchmark->verifyResult();

    $benchmark->benchCompiledScopedSeed();
    $benchmark->verifyResult();

    $benchmark->benchCompiledScopeEnterResolveLeave();
    $benchmark->verifyResult();

    $benchmark->benchCompiledStaticMethodPath();
    $benchmark->verifyStaticMethodResult();

    $benchmark->benchCompiledTaggedLazyPipeline();
    $benchmark->verifyResult();

    $benchmark->benchCompiledTaggedPipeline();
    $benchmark->verifyResult();

    $benchmark->benchCompiledTransientGraph();
    $benchmark->verifyResult();

    $benchmark->benchCompiledTransientGraph10();
    $benchmark->verifyResult();

    $benchmark->benchCompiledWarmSingleton();
    $benchmark->verifyResult();

    $benchmark->benchDynamicDeclaredInput();
    $benchmark->verifyResult();

    $benchmark->benchDynamicScopeEnterResolveLeave();
    $benchmark->verifyResult();

    $benchmark->benchHybridFallbackGet();
    $benchmark->verifyResult();

    $benchmark->benchPrevalidatedArtifactLoad();
    $benchmark->verifyResult();

    $benchmark->benchRuntimeIslandMethodPath();
    $benchmark->verifyResult();
});

it('verifies host acceptance dispatch uses the bound request identity', function (): void {
    $request = new HostAcceptanceRequest();
    $request->id = 'first';
    $handler = new HostAcceptanceHandler($request);
    $leaf = new HostAcceptanceLeaf();

    expect($handler->handle($leaf))->toBe('first:leaf');

    $request->id = 'second';
    $leaf->marker = 'updated';
    expect($handler->handle($leaf))->toBe('second:updated');
});

it('exercises both creation and resumption of all persistent benchmark Fibers', function (): void {
    $benchmark = new ProductionRequestPathBench();
    for ($index = 0; $index < 2; ++$index) {
        $benchmark->benchDynamicScopedFiber();
        $benchmark->verifyResult();
        $benchmark->benchProductionScopedFiber();
        $benchmark->verifyResult();
        $benchmark->benchFiberResumeBaseline();
        $benchmark->verifyResult();
    }
});

it('accepts bounded comparison data but rejects malformed JSON and groups', function (): void {
    $payload = BenchmarkInput::decode('{"baseline":[{"sample":1}],"current":[{"sample":2}]}');
    expect(BenchmarkInput::group($payload, 'baseline'))->toBe([['sample' => 1]])
        ->and(BenchmarkInput::group($payload, 'current'))->toBe([['sample' => 2]])
        ->and(fn() => BenchmarkInput::group($payload, 'missing'))->toThrow(RuntimeException::class)
        ->and(fn() => BenchmarkInput::group(['baseline' => []], 'baseline'))->toThrow(RuntimeException::class)
        ->and(fn() => BenchmarkInput::decode('data://text/plain,unexpected'))->toThrow(RuntimeException::class)
        ->and(fn() => BenchmarkInput::decode('[]'))->toThrow(RuntimeException::class)
        ->and(fn() => BenchmarkInput::decode(str_repeat(' ', 1_048_577)))->toThrow(RuntimeException::class);
});

it('rejects unsafe benchmark identity fields', function (): void {
    expect(BenchmarkInput::phpVersion('8.6.0RC1'))->toBe('8.6.0RC1')
        ->and(BenchmarkInput::mode('production'))->toBe('production')
        ->and(fn() => BenchmarkInput::phpVersion("8.6.0\x1b[31m"))->toThrow(RuntimeException::class)
        ->and(fn() => BenchmarkInput::phpVersion('8.6.0<script>'))->toThrow(RuntimeException::class)
        ->and(fn() => BenchmarkInput::mode('unknown'))->toThrow(RuntimeException::class);
});

it('rejects an uninjected private-property benchmark fixture before accepting injected results', function (): void {
    $fixture = new ProductionRequestPrivateInject();
    expect($fixture->value(...))->toThrow(RuntimeException::class, 'has not been injected');

    $manual = ProductionRequestPrivateInject::manuallyWired(new ProductionRequestLeaf());
    $benchmark = new ProductionRequestPathBench();
    $benchmark->benchCompiledPrivateInject();
    $compiled = testRequireInstance(
        new \ReflectionProperty($benchmark, 'sink')->getValue($benchmark),
        ProductionRequestPrivateInject::class,
    );
    expect($compiled->value())->toBe($manual->value());
    $benchmark->verifyPrivateInjectResult();
});
