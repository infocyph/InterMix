<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ProductionContainer;
use ReflectionProperty;
use Throwable;

require_once __DIR__ . '/../../benchmarks/CompiledResolverBench.php';
require_once __DIR__ . '/../../benchmarks/DefinitionCacheBench.php';
require_once __DIR__ . '/../../benchmarks/DefinitionCacheWarmupBench.php';
require_once __DIR__ . '/../../benchmarks/FenceBench.php';
require_once __DIR__ . '/../../benchmarks/IntermixBench.php';
require_once __DIR__ . '/../../benchmarks/RuntimeFeaturesBench.php';
require_once __DIR__ . '/../../benchmarks/RuntimeColdControlsBench.php';

it('validates compiled resolver setup and subject results before teardown', function (): void {
    $benchmark = new CompiledResolverBench();
    $result = new ReflectionProperty($benchmark, 'sink');
    $artifact = new ReflectionProperty($benchmark, 'artifact')->getValue($benchmark);
    if (!is_string($artifact)) {
        throw new \RuntimeException('Expected a compiled benchmark artifact path.');
    }

    try {
        expect(is_link($artifact))->toBeTrue()
            ->and(is_dir($artifact . '.builds'))->toBeTrue()
            ->and(is_link($artifact . '.runtime'))->toBeTrue()
            ->and(is_dir($artifact . '.runtime.builds'))->toBeTrue();

        $benchmark->benchCacheGeneration();
        expect($result->getValue($benchmark))->toBeArray()->toHaveKey('digest');

        $benchmark->benchCompiledBoot();
        expect($result->getValue($benchmark))->toBeInstanceOf(ProductionContainer::class);

        $benchmark->benchCompiledFirstResolution();
        expect($result->getValue($benchmark))->toBeInstanceOf(CompiledResolverBenchRoot::class);

        $benchmark->benchCompiledTransientResolution();
        expect($result->getValue($benchmark))->toBeInstanceOf(CompiledResolverBenchRoot::class);

        $benchmark->benchContainerConstruction();
        expect($result->getValue($benchmark))->toBeInstanceOf(Container::class);

        $benchmark->benchDynamicBoot();
        expect($result->getValue($benchmark))->toBeInstanceOf(Container::class);

        $benchmark->benchDynamicFirstResolution();
        expect($result->getValue($benchmark))->toBeInstanceOf(CompiledResolverBenchRoot::class);

        $benchmark->benchDynamicTransientResolution();
        expect($result->getValue($benchmark))->toBeInstanceOf(CompiledResolverBenchRoot::class);

        $benchmark->benchHasBoundService();
        expect($result->getValue($benchmark))->toBeTrue();

        $benchmark->benchPrevalidatedCompiledBoot();
        expect($result->getValue($benchmark))->toBeInstanceOf(ProductionContainer::class);

        $benchmark->benchPrevalidatedCompiledFirstResolution();
        expect($result->getValue($benchmark))->toBeInstanceOf(CompiledResolverBenchRoot::class);

        $benchmark->benchScopedHotPath();
        expect($result->getValue($benchmark))->toBeInstanceOf(CompiledResolverBenchRoot::class);

        $benchmark->benchScopeEnterLeave();
        expect($result->getValue($benchmark))->toBeNull();

        $benchmark->benchSingletonHotPath();
        expect($result->getValue($benchmark))->toBeInstanceOf(CompiledResolverBenchRoot::class);
    } finally {
        $benchmark->tearDown();
    }

    expect(is_link($artifact))->toBeFalse()
        ->and(is_dir($artifact . '.builds'))->toBeFalse()
        ->and(is_link($artifact . '.runtime'))->toBeFalse()
        ->and(is_dir($artifact . '.runtime.builds'))->toBeFalse();
});

it('runs definition cache subjects with their actual setup', function (): void {
    $benchmark = new DefinitionCacheBench();
    $warmup = new DefinitionCacheWarmupBench();

    expect(static function () use ($benchmark, $warmup): void {
        $benchmark->benchCacheLayerMemoryHit();
        $benchmark->benchCacheLayerApcuHit();
        $benchmark->benchPsrMemoryHit();
        $warmup->benchBulkWarmup10();
        $warmup->benchBulkWarmup100();
        $warmup->benchBulkWarmup1000();
        $warmup->benchGenerationRotation();
        $warmup->benchSequentialWarmup100();
        $warmup->benchUncachedSingletonScalarResolve();
    })->not->toThrow(Throwable::class);
});

it('validates fence benchmark admission and instance counts', function (): void {
    $benchmark = new FenceBench();

    try {
        $benchmark->setUpLimitExceededPath();
        $benchmark->benchLimitExceededPath();
        expect(FenceBenchLimit::countInstances())->toBe(1)
            ->and(FenceBenchLimit::hasInstance('over-limit'))->toBeFalse();

        $benchmark->setUpMultiExistingKeyHotPath();
        $benchmark->benchMultiExistingKeyHotPath();
        expect(FenceBenchMulti::countInstances())->toBe(1);

        $benchmark->setUpMultiNewKeyPath();
        $benchmark->benchMultiNewKeyCreationPath();
        expect(FenceBenchMulti::hasInstance('new-1'))->toBeTrue();

        $benchmark->setUpRequirementCreationPath();
        $benchmark->benchRequirementCreationPath();
        expect(FenceBenchMulti::hasInstance('required-1'))->toBeTrue();

        $benchmark->setUpRequirementHitPath();
        $benchmark->benchRequirementHitPath();
        expect(FenceBenchMulti::countInstances())->toBe(1);

        $benchmark->setUpSingleHotPath();
        $benchmark->benchSingleInstanceHotPath();
        expect(FenceBenchSingle::countInstances())->toBe(1);
    } finally {
        FenceBenchLimit::reset();
        FenceBenchMulti::reset();
        FenceBenchSingle::reset();
    }
});

it('exercises the configured dependency injection benchmark subjects', function (): void {
    $benchmark = new IntermixBench();

    expect(static function () use ($benchmark): void {
        $benchmark->benchClosureCallWithDi();
        $benchmark->benchContainerHasHotPath();
        $benchmark->benchDirectFactoryTransientResolution();
        $benchmark->benchEnvConditionalBindingPath();
        $benchmark->benchInvokerMethodInvoke();
        $benchmark->benchInvokerStaticMethodInvoke();
        $benchmark->benchInvokerZeroArgumentClosure();
        $benchmark->benchMethodWiringViaRegisterMethod();
        $benchmark->benchPropertyWiringViaRegisterProperty();
        $benchmark->verifyResult();
        $benchmark->benchReflectedFactoryTransientResolution();
        $benchmark->benchResolveNowClass();
        $benchmark->benchResolveNowMethod();
        $benchmark->benchScopedLifetimeWithinScope();
        $benchmark->benchSeededScopeWithinScope();
        $benchmark->verifyResult();
        $benchmark->benchServiceProviderPath();
        $benchmark->benchSingletonGetHotPath();
        $benchmark->benchTaggedLookupFindByTag();
        $benchmark->benchTaggedLookupLazy();
        $benchmark->verifyResult();
        $benchmark->benchTransientMake();
        $benchmark->verifyResult();
    })->not->toThrow(Throwable::class);
});

it('exercises runtime feature benchmark setup and native result verification', function (): void {
    $benchmark = new RuntimeFeaturesBench();
    $controls = new RuntimeColdControlsBench();

    try {
        expect(static function () use ($benchmark, $controls): void {
            $benchmark->benchClosureSerialize();
            $benchmark->benchClosureUnserialize();
            $benchmark->benchContainerClassRegistration();
            $benchmark->benchContainerHas();
            $benchmark->benchInvokerClassDynamic();
            $benchmark->benchInvokerClosure();
            $benchmark->benchInvokerFunction();
            $benchmark->benchInvokerInvokableObject();
            $benchmark->benchInvokerStaticMethodString();
            $benchmark->benchMacroInstanceInvocation();
            $benchmark->benchMacroInstanceInvocationLocked();
            $benchmark->benchMacroStaticInvocation();
            $benchmark->benchMacroStaticInvocationLocked();
            $benchmark->benchNativeClosure();
            $controls->benchNativeFunction();
            $controls->verifyNativeResult();
            $benchmark->benchNativeInvokableObject();
            $controls->benchNativeStaticMethod();
            $controls->verifyNativeResult();
            $benchmark->benchSignedClosureSerialize();
            $benchmark->benchSignedClosureUnserialize();
            $controls->benchMacroBulkOverwriteLockDisabled();
            $controls->benchMacroBulkOverwriteLockEnabled();
            $controls->benchMacroRegistrationLockDisabled();
            $controls->benchMacroRegistrationLockEnabled();
        })->not->toThrow(Throwable::class);
        expect(RuntimeUnlockedMacros::hasMacro('first'))->toBeTrue()
            ->and(RuntimeLockedMacros::hasMacro('first'))->toBeTrue();
    } finally {
        foreach (array_keys(RuntimeUnlockedMacros::getMacros()) as $name) {
            RuntimeUnlockedMacros::removeMacro($name);
        }
        foreach (array_keys(RuntimeLockedMacros::getMacros()) as $name) {
            RuntimeLockedMacros::removeMacro($name);
        }
    }
});
