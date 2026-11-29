<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI;

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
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

/**
 * A statically visible representative of the generated ABI, including the older
 * optional recipe hooks retained for artifact-subclass compatibility.
 */
final class GeneratedRecipeBoundaryRuntime extends ProductionContainer
{
    private ?GeneratedBoundaryDependency $dependency = null;

    #[\Override]
    public function get(string $id): mixed
    {
        return match ($id) {
            GeneratedBoundaryDependency::class => $this->dependency(),
            'nullable' => null,
            'request.input' => $this->input(),
            default => $this->runtimeSelfOrFallback($id),
        };
    }

    #[\Override]
    public function has(string $id): bool
    {
        return $this->isCompiledDefinition($id) || $this->runtimeSelfOrFallbackHas($id);
    }

    /**
     * @return array<int|string, mixed>
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public function eagerTag(string $tag): array
    {
        return $this->findByTag($tag);
    }

    /** @return iterable<string, callable(): mixed> */
    public function lazyTag(string $tag): iterable
    {
        return $this->findByTagLazy($tag);
    }

    public function recipeReturn(string $id, mixed &$returned): bool
    {
        return $this->compiledReturn($id, $returned);
    }

    public function freshRecipe(string $class): ?object
    {
        return $this->freshCompiled($class);
    }

    /** @param array<int|string, mixed> $parameters */
    public function invokeRecipe(string $class, string $method, array $parameters, mixed &$result): bool
    {
        return $parameters === []
            ? $this->freshCompiledInvocation($class, $method, $result)
            : $this->freshCompiledInvocationWithParameters($class, $method, $parameters, $result);
    }

    #[\Override]
    protected function compiledIds(): array
    {
        return [GeneratedBoundaryDependency::class, 'nullable', 'request.input'];
    }

    #[\Override]
    protected function compiledLifetimeFor(string $id): ?LifetimeEnum
    {
        return match ($id) {
            GeneratedBoundaryDependency::class, 'nullable' => LifetimeEnum::Singleton,
            'request.input' => LifetimeEnum::Scoped,
            default => null,
        };
    }

    #[\Override]
    protected function compiledReturn(string $id, mixed &$returned): bool
    {
        if ($id !== 'nullable') {
            return false;
        }

        $returned = null;

        return true;
    }

    #[\Override]
    protected function compiledTagged(string $tag): ?array
    {
        return $tag === 'dependency'
            ? [GeneratedBoundaryDependency::class => $this->dependency()]
            : null;
    }

    #[\Override]
    protected function compiledTaggedLazy(string $tag): ?iterable
    {
        return $tag === 'dependency'
            ? [GeneratedBoundaryDependency::class => fn(): GeneratedBoundaryDependency => $this->dependency()]
            : null;
    }

    /** @throws ContainerException */
    #[\Override]
    protected function configureRuntimeInvoker(ConfigurationContainer $runtime): void
    {
        $runtime->options()->setOptions(propertyAttributes: true);
    }

    #[\Override]
    protected function freshCompiled(string $class): ?object
    {
        if ($class !== GeneratedBoundaryTarget::class) {
            return null;
        }

        $target = new GeneratedBoundaryTarget();
        $target->dependency = $this->dependency();

        return $target;
    }

    #[\Override]
    protected function freshCompiledInvocation(string $class, string $method, mixed &$result): bool
    {
        if ($class !== GeneratedBoundaryTarget::class || $method !== 'boot') {
            return false;
        }

        $result = new GeneratedBoundaryTarget()->boot($this->dependency());

        return true;
    }

    /** @throws RuntimeException */
    #[\Override]
    protected function freshCompiledInvocationWithParameters(
        string $class,
        string $method,
        array $parameters,
        mixed &$result,
    ): bool {
        if ($class !== GeneratedBoundaryTarget::class || $method !== 'boot') {
            return false;
        }

        $dependency = array_key_exists('dependency', $parameters)
            ? $parameters['dependency']
            : (array_key_exists(0, $parameters) ? $parameters[0] : $this->dependency());
        $result = new GeneratedBoundaryTarget()->boot(testRequireInstance($dependency, GeneratedBoundaryDependency::class));

        return true;
    }

    #[\Override]
    protected function isCompiledDefinition(string $id): bool
    {
        return $this->slotFor($id) !== null;
    }

    #[\Override]
    protected function isCompiledScopedDefinition(string $id): bool
    {
        return $id === 'request.input';
    }

    #[\Override]
    protected function requiresScopeLeaveHook(string $scope): bool
    {
        return $scope === 'requires-hook';
    }

    #[\Override]
    protected function slotFor(string $id): ?int
    {
        return match ($id) {
            'request.input' => 0,
            'nullable' => 1,
            GeneratedBoundaryDependency::class => 2,
            default => null,
        };
    }

    #[\Override]
    protected function taggedIds(string $tag): array
    {
        return $tag === 'dependency' ? [GeneratedBoundaryDependency::class] : [];
    }

    private function dependency(): GeneratedBoundaryDependency
    {
        return $this->dependency ??= new GeneratedBoundaryDependency();
    }

    /** @throws ContainerException */
    private function input(): mixed
    {
        $scope = $this->compiledScope();
        if (!array_key_exists(0, $scope->seeds)) {
            throw new ContainerException('Required scoped input was not supplied.');
        }

        return $scope->seeds[0];
    }
}

it('preserves generated dispatch, tag, seed, and late-invoker contracts', function (): void {
    $runtime = new GeneratedRecipeBoundaryRuntime();
    $dependency = testRequireInstance($runtime->get(GeneratedBoundaryDependency::class), GeneratedBoundaryDependency::class);
    expect($runtime->has('nullable'))->toBeTrue()
        ->and($runtime->has('missing'))->toBeFalse()
        ->and($runtime->get('nullable'))->toBeNull()
        ->and($runtime->eagerTag('dependency'))->toBe([GeneratedBoundaryDependency::class => $dependency])
        ->and($runtime->eagerTag('missing'))->toBe([])
        ->and(iterator_to_array($runtime->tagged('dependency')))->toBe([GeneratedBoundaryDependency::class => $dependency]);

    $lazy = iterator_to_array($runtime->lazyTag('dependency'));
    expect(array_keys($lazy))->toBe([GeneratedBoundaryDependency::class])
        ->and($lazy[GeneratedBoundaryDependency::class]())->toBe($dependency)
        ->and(iterator_to_array($runtime->lazyTag('missing')))->toBe([]);

    $runtime->withinScope('request', static function (GeneratedRecipeBoundaryRuntime $active): void {
        expect($active->get('request.input'))->toBeNull();
    }, ['request.input' => null]);
    expect(fn(): mixed => $runtime->get('request.input'))->toThrow(ContainerException::class);
    $unconfigured = new GeneratedRecipeBoundaryRuntime();
    expect(fn() => $unconfigured->withinScope('requires-hook', static fn(): null => null))
        ->toThrow(ContainerException::class, 'scope-leave hook graph');

    $target = $runtime->make(GeneratedBoundaryTarget::class);
    expect($target->dependency)->toBe($dependency);
});

it('preserves successful null, unsupported recipes, fresh objects and supplied invocation arguments', function (): void {
    $runtime = new GeneratedRecipeBoundaryRuntime();
    $dependency = testRequireInstance($runtime->get(GeneratedBoundaryDependency::class), GeneratedBoundaryDependency::class);
    $override = new GeneratedBoundaryDependency();
    $result = 'unchanged';
    expect($runtime->recipeReturn('missing', $result))->toBeFalse()
        ->and($result)->toBe('unchanged');
    expect($runtime->recipeReturn('nullable', $result))->toBeTrue()
        ->and($result)->toBeNull();

    $first = testRequireInstance($runtime->freshRecipe(GeneratedBoundaryTarget::class), GeneratedBoundaryTarget::class);
    $second = testRequireInstance($runtime->freshRecipe(GeneratedBoundaryTarget::class), GeneratedBoundaryTarget::class);
    expect($first)->not->toBe($second)
        ->and($first->dependency)->toBe($dependency)
        ->and($second->dependency)->toBe($dependency)
        ->and($runtime->freshRecipe(GeneratedBoundaryDependency::class))->toBeNull();

    expect($runtime->invokeRecipe(GeneratedBoundaryTarget::class, 'missing', [], $result))->toBeFalse()
        ->and($result)->toBeNull();
    expect($runtime->invokeRecipe(GeneratedBoundaryTarget::class, 'boot', [], $result))->toBeTrue()
        ->and($result)->toBe($dependency);
    expect($runtime->invokeRecipe(GeneratedBoundaryTarget::class, 'boot', ['dependency' => $override], $result))->toBeTrue()
        ->and($result)->toBe($override);
    expect($runtime->invokeRecipe(GeneratedBoundaryTarget::class, 'boot', [$override], $result))->toBeTrue()
        ->and($result)->toBe($override);
});
