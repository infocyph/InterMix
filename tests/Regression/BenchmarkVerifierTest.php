<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use RuntimeException;

require_once __DIR__ . '/../../benchmarks/CompiledRuntimeBench.php';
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

it('restricts benchmark result files to local regular paths', function (): void {
    $directory = sys_get_temp_dir() . '/intermix-benchmark-files-' . bin2hex(random_bytes(8));
    mkdir($directory, 0700);
    $file = $directory . '/result.json';
    $link = $directory . '/link.json';
    try {
        BenchmarkFiles::write($file, 'first');
        expect(BenchmarkFiles::readable($file))->toBe(realpath($file));
        BenchmarkFiles::write($file, 'second');
        expect(file_get_contents($file))->toBe('second');
        symlink($file, $link);
        expect(fn() => BenchmarkFiles::write($link, 'unexpected'))->toThrow(RuntimeException::class)
            ->and(fn() => BenchmarkFiles::readable('data:text/plain,unexpected'))->toThrow(RuntimeException::class)
            ->and(fn() => BenchmarkFiles::write('data://text/plain,unexpected', 'unexpected'))->toThrow(RuntimeException::class)
            ->and(file_get_contents($file))->toBe('second');
    } finally {
        foreach ([$link, $file] as $path) {
            if (is_link($path) || is_file($path)) {
                unlink($path);
            }
        }
        rmdir($directory);
    }
});
