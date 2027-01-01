<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use ReflectionMethod;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../../benchmarks/CompiledRuntimeBench.php';
require_once __DIR__ . '/../../benchmarks/BenchmarkInput.php';
require_once __DIR__ . '/../../benchmarks/HostAcceptance.php';
require_once __DIR__ . '/../../benchmarks/ManualObjectGraphBench.php';
require_once __DIR__ . '/../../benchmarks/ProductionRequestPathBench.php';
require_once __DIR__ . '/../../benchmarks/RequestPathBench.php';
require_once __DIR__ . '/../../benchmarks/StructuredScopeBench.php';

require_once __DIR__ . '/../../benchmarks/ReleaseRegression.php';

it('evaluates release regressions on matched timing pairs', function (): void {
    $samples = static fn(int ...$values): array => array_map(
        static fn(int $value): array => [
            'php' => PHP_VERSION,
            'sequential_production_ns' => $value,
            'fiber_isolated_ns' => $value,
        ],
        $values,
    );
    $compare = new ReflectionMethod(ReleaseRegression::class, 'compare');
    $baseline = $samples(10, 40, 100, 400, 1000);
    $oneOutlier = $samples(10, 40, 120, 400, 1000);
    $pairedRegression = $samples(12, 48, 100, 480, 1000);

    expect(fn(): mixed => $compare->invoke(null, $baseline, $oneOutlier, 3.0, 5.0))
        ->not->toThrow(RuntimeException::class)
        ->and(fn(): mixed => $compare->invoke(null, $baseline, $pairedRegression, 3.0, 5.0))
        ->toThrow(RuntimeException::class, 'Release performance regression budget exceeded');
});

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
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledTransientGraph();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledWarmSingleton();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchDynamicTransientGraph();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchDynamicWarmSingleton();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchStaticTransientGraph();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchStaticWarmSingleton();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);
});

it('validates request path benchmark subjects outside the timed runner', function (): void {
    $benchmark = new RequestPathBench();

    $benchmark->benchColdContainerConstruction();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchColdRegister10();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchColdRegister50();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchColdRegister100();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchFirstAutowiredGraph();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchFirstDiClosure();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchFirstMethodInvocation();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchFirstScopedResolution();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchFirstSingletonResolution();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchHotOneDependencyClosure();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchHotScopedResolution();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchHotSingletonResolution();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);
});

it('validates structured scope benchmark subjects outside the timed runner', function (): void {
    $benchmark = new StructuredScopeBench();

    $benchmark->benchCompiledAttachedResolved();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchDynamicAttachedNestedRoundTrip();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchDynamicAttachedResolved();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchDynamicCaptureContext();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchFiberIsolatedScopeRoundTrip();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchSequentialCompiledResolved();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);
});

it('validates production request path benchmark subjects outside the timed runner', function (): void {
    $benchmark = new ProductionRequestPathBench();

    $benchmark->benchArtifactLoad();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledControllerInvocation();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledControllerRuntimeParameter();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledDeclaredInput();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledPrivateInject();
    expect($benchmark->verifyPrivateInjectResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledPublicMethodPath();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledScopedGraph();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledScopedSeed();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledScopeEnterResolveLeave();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledStaticMethodPath();
    expect($benchmark->verifyStaticMethodResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledTaggedLazyPipeline();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledTaggedPipeline();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledTransientGraph();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledTransientGraph10();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchCompiledWarmSingleton();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchDynamicDeclaredInput();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchDynamicScopeEnterResolveLeave();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchHybridFallbackGet();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchPrevalidatedArtifactLoad();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);

    $benchmark->benchRuntimeIslandMethodPath();
    expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);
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
        expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);
        $benchmark->benchProductionScopedFiber();
        expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);
        $benchmark->benchFiberResumeBaseline();
        expect($benchmark->verifyResult(...))->not->toThrow(Throwable::class);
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
