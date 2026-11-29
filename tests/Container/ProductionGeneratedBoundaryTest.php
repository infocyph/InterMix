<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI;

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\Exceptions\ContainerException;
use RuntimeException;

final class GeneratedBoundaryDependency {}

final class GeneratedBoundaryTarget
{
    #[Inject]
    public ?GeneratedBoundaryDependency $dependency = null;

    public function boot(GeneratedBoundaryDependency $dependency): GeneratedBoundaryDependency
    {
        return $dependency;
    }
}

/** Exercise the base ABI used by emitted classes, independently of source generation. */
final class GeneratedBoundaryRuntime extends ProductionContainer
{
    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function get(string $id): mixed
    {
        return $this->runtimeSelfOrFallback($id);
    }

    #[\Override]
    public function has(string $id): bool
    {
        return $this->runtimeSelfOrFallbackHas($id);
    }

    /** @throws \Throwable */
    public function hydrate(GeneratedBoundaryTarget $target): mixed
    {
        $this->applyCompiledRuntimePropertyAttribute($target, GeneratedBoundaryTarget::class, 'dependency');

        return $this->invokeCompiledRuntimeMethod($target, GeneratedBoundaryTarget::class, 'boot');
    }

    /** @throws \Throwable */
    public function guardedSingleton(): mixed
    {
        return $this->resolveCompiledSingleton(function (): never {
            $this->assertCompiledScopedResolution('scoped');

            throw new RuntimeException('Expected singleton captive guard.');
        });
    }

    /** @throws ContainerException */
    public function assertScopeAvailable(): void
    {
        $this->assertCompiledScopedResolution('scoped');
    }

    /** @throws \Throwable */
    public function notify(string $id, mixed $value): void
    {
        $this->dispatchCompiledResolvingHooks($id);
        $this->dispatchCompiledResolvedHooks($id, $value);
    }

    #[\Override]
    protected function slotFor(string $id): ?int
    {
        return match ($id) {
            default => null,
        };
    }
}

it('rejects runtime islands and lifecycle hooks without a configured fallback', function (): void {
    $runtime = new GeneratedBoundaryRuntime();
    expect(fn(): mixed => $runtime->hydrate(new GeneratedBoundaryTarget()))
        ->toThrow(ContainerException::class, 'fallback graph');
    expect(fn() => $runtime->notify('service', new GeneratedBoundaryDependency()))
        ->toThrow(ContainerException::class, 'lifecycle-hook graph');
});

it('executes generated ABI attribute and method islands against the same dependency graph', function (): void {
    $fallback = new ConfigurationContainer(uniqid('generated_boundary_'));
    $fallback->options()->setOptions(propertyAttributes: true);
    $fallback->singleton(GeneratedBoundaryDependency::class);
    $runtime = new GeneratedBoundaryRuntime($fallback);
    $target = new GeneratedBoundaryTarget();
    $dependency = $fallback->get(GeneratedBoundaryDependency::class);

    expect($runtime->hydrate($target))->toBe($dependency)
        ->and($target->dependency)->toBe($dependency);
});

it('releases generated singleton construction ownership even when captive resolution fails', function (): void {
    $runtime = new GeneratedBoundaryRuntime();
    expect($runtime->guardedSingleton(...))
        ->toThrow(ContainerException::class, 'cannot capture scoped entry');
    $runtime->assertScopeAvailable();
});
