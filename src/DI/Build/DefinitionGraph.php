<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\BoundedValueInspector;
use Infocyph\InterMix\DI\Internal\ContainerAccess;
use Infocyph\InterMix\DI\Invoker\GenericCall;
use Infocyph\InterMix\DI\Resolver\Repository;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\AliasDefinition;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\InputDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\RuntimeFactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use Psr\Container\ContainerInterface;

/**
 * Immutable build-time snapshot of resolution-affecting container state.
 *
 * The graph deliberately owns copies of mutable repository metadata so future
 * compiler work can operate without retaining the live runtime repository.
 *
 * @internal
 */
final readonly class DefinitionGraph
{
    /**
     * @param array<int|string, mixed> $definitions
     * @param array<int|string, array{lifetime: LifetimeEnum, tags: array<int, string>}> $definitionMeta
     * @param array<string, array<string, mixed>> $classResources
     * @param array<string, array{on: callable, params: array<int|string, mixed>}> $closureResources
     * @param array<string, array<string, mixed>> $contextualBindings
     * @param array<string, class-string> $environmentBindings
     * @param array<class-string, class-string> $attributeResolvers
     * @param array<string, true> $dynamicServiceIds
     * @param array<string, true> $resolvingHookIds
     * @param array<string, true> $resolvedHookIds
     * @param array<string, true> $scopeLeaveHookScopes
     */
    private function __construct(
        private array $definitions,
        private array $definitionMeta,
        private array $classResources,
        private array $closureResources,
        private array $contextualBindings,
        private array $environmentBindings,
        private array $attributeResolvers,
        private array $dynamicServiceIds,
        private array $resolvingHookIds,
        private array $resolvedHookIds,
        private array $scopeLeaveHookScopes,
        private ?string $environment,
        private ?string $defaultMethod,
        private bool $injectionEnabled,
        private bool $methodAttributes,
        private bool $propertyAttributes,
        private bool $autoBind,
    ) {}

    /**
     * Resolve each alias once. A false target identifies a path into a cycle.
     *
     * @param array<int|string, mixed> $definitions
     * @return array<int|string, string|false>
     */
    public static function aliasTargets(array $definitions): array
    {
        $aliases = array_filter($definitions, static fn(mixed $definition): bool => $definition instanceof AliasDefinition);
        $targets = [];
        foreach (array_keys($aliases) as $id) {
            if (isset($targets[$id])) {
                continue;
            }

            $path = [];
            $current = (string) $id;
            while (isset($aliases[$current]) && !isset($targets[$current]) && !isset($path[$current])) {
                $path[$current] = true;
                $current = $aliases[$current]->target;
            }

            $target = $targets[$current] ?? (isset($path[$current]) ? false : $current);
            foreach ($path as $alias => $_) {
                $targets[$alias] = $target;
            }
        }

        return $targets;
    }

    /**
     * @param list<int|string> $roots
     * @param array<int|string, list<string>> $dependents
     * @return array<int|string, int|string>
     */
    public static function dependentCauses(array $roots, array $dependents): array
    {
        $causes = array_combine($roots, $roots);
        while (($id = array_pop($roots)) !== null) {
            foreach ($dependents[$id] ?? [] as $dependent) {
                if (!isset($causes[$dependent])) {
                    $causes[$dependent] = $causes[$id];
                    $roots[] = $dependent;
                }
            }
        }

        return $causes;
    }

    /**
     * @param array<int|string, array{dependencies: list<string>, ...}> $plans
     * @return array<int|string, list<string>>
     */
    public static function dependents(array $plans): array
    {
        $dependents = [];
        foreach ($plans as $id => $plan) {
            foreach ($plan['dependencies'] as $dependency) {
                $dependents[$dependency][] = (string) $id;
            }
        }

        return $dependents;
    }

    /**
     * Snapshot effective repository configuration and explicit dynamic behavior for build-time
     * planning.
     *
     * @param array<int, string> $dynamicServiceIds
     * @param array<int, string> $resolvingHookIds
     * @param array<int, string> $resolvedHookIds
     * @param array<int, string> $scopeLeaveHookScopes
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public static function from(
        Repository $repository,
        array $dynamicServiceIds = [],
        array $resolvingHookIds = [],
        array $resolvedHookIds = [],
        array $scopeLeaveHookScopes = [],
    ): self {
        $definitions = $repository->getFunctionReference();
        $definitionMeta = [];
        foreach ($definitions as $rawId => $_definition) {
            $id = (string) $rawId;
            $definitionMeta[$id] = $repository->getDefinitionMeta($id);
        }

        $contextualBindings = [];
        foreach ($repository->getContextualBindingShape() as $consumer => $dependencies) {
            foreach ($dependencies as $dependency) {
                $contextualBindings[$consumer][$dependency] = $repository->getContextualBinding(
                    $consumer,
                    $dependency,
                );
            }
        }

        return new self(
            definitions: $definitions,
            definitionMeta: $definitionMeta,
            classResources: $repository->getClassResource(),
            closureResources: $repository->getClosureResource(),
            contextualBindings: $contextualBindings,
            environmentBindings: self::selectedEnvironmentBindings($repository),
            attributeResolvers: $repository->getRegisteredAttributeResolvers(),
            dynamicServiceIds: array_fill_keys($dynamicServiceIds, true),
            resolvingHookIds: array_fill_keys([
                ...$resolvingHookIds,
                ...$repository->getResolvingHookIds(),
            ], true),
            resolvedHookIds: array_fill_keys([
                ...$resolvedHookIds,
                ...$repository->getResolvedHookIds(),
            ], true),
            scopeLeaveHookScopes: array_fill_keys([
                ...$scopeLeaveHookScopes,
                ...$repository->getScopeLeaveHookScopes(),
            ], true),
            environment: $repository->getEnvironment(),
            defaultMethod: $repository->getDefaultMethod(),
            injectionEnabled: !ContainerAccess::resolver($repository->container()) instanceof GenericCall,
            methodAttributes: $repository->isMethodAttributeEnabled(),
            propertyAttributes: $repository->isPropertyAttributeEnabled(),
            autoBind: $repository->isAutoBindEnabled(),
        );
    }

    /**
     * Check whether frozen parameter plans permit class-defined value conversion.
     */
    public function autoBindEnabled(): bool
    {
        return $this->autoBind;
    }

    /**
     * Expose frozen class construction, method and property resources.
     *
     * @return array<string, array<string, mixed>>
     */
    public function classResources(): array
    {
        return $this->classResources;
    }

    /**
     * Read frozen resources for one class, defaulting to an empty map.
     *
     * @return array<string, mixed>
     */
    public function classResourcesFor(string $class): array
    {
        return $this->classResources[$class] ?? [];
    }

    /**
     * Expose frozen callable resources that may require dynamic fallback.
     *
     * @return array<string, array{on: callable, params: array<int|string, mixed>}>
     */
    public function closureResources(): array
    {
        return $this->closureResources;
    }

    /**
     * Read a frozen consumer-specific dependency override; null also represents absence.
     */
    public function contextualBinding(string $consumer, string $dependency): mixed
    {
        return $this->contextualBindings[$consumer][$dependency] ?? null;
    }

    /**
     * Expose all frozen consumer-specific overrides for identity and dependency planning.
     *
     * @return array<string, array<string, mixed>>
     */
    public function contextualBindings(): array
    {
        return $this->contextualBindings;
    }

    /**
     * Expose sorted consumer and dependency identifiers without executable binding values.
     *
     * @return array<string, array<int, string>>
     */
    public function contextualBindingShape(): array
    {
        $shape = [];
        foreach ($this->contextualBindings as $consumer => $bindings) {
            $dependencies = array_keys($bindings);
            sort($dependencies, SORT_STRING);
            $shape[$consumer] = $dependencies;
        }
        ksort($shape, SORT_STRING);

        return $shape;
    }

    /**
     * Expose the frozen optional post-construction method policy.
     */
    public function defaultMethod(): ?string
    {
        return $this->defaultMethod;
    }

    /**
     * Expose effective lifetime and tag metadata captured for this environment.
     *
     * @return array<int|string, array{lifetime: LifetimeEnum, tags: array<int, string>}>
     */
    public function definitionMeta(): array
    {
        return $this->definitionMeta;
    }

    /**
     * Read frozen entry metadata, defaulting to singleton lifetime and no tags.
     *
     * @return array{lifetime: LifetimeEnum, tags: array<int, string>}
     */
    public function definitionMetaFor(string $id): array
    {
        return $this->definitionMeta[$id] ?? ['lifetime' => LifetimeEnum::Singleton, 'tags' => []];
    }

    /**
     * Expose frozen recipes without executing factories or resolving instances.
     *
     * @return array<int|string, mixed>
     */
    public function definitions(): array
    {
        return $this->definitions;
    }

    /**
     * List identifiers explicitly marked as requiring runtime behavior.
     *
     * @return array<int, string>
     */
    public function dynamicServiceIds(): array
    {
        return array_keys($this->dynamicServiceIds);
    }

    /**
     * Expose the environment selected when configuration was frozen.
     */
    public function environment(): ?string
    {
        return $this->environment;
    }

    /**
     * Expose reachable interface implementations captured from environment overrides.
     *
     * @return array<string, class-string>
     */
    public function environmentBindings(): array
    {
        return $this->environmentBindings;
    }

    /**
     * Read the frozen implementation for a type, or null when no override applies.
     *
     * @return class-string|null
     */
    public function environmentConcrete(string $type): ?string
    {
        return $this->environmentBindings[$type] ?? null;
    }

    /**
     * Check whether an attribute has an explicitly registered runtime resolver.
     */
    public function hasAttributeType(string $type): bool
    {
        return isset($this->attributeResolvers[$type]);
    }

    /**
     * Check frozen override presence, preserving literal null bindings.
     */
    public function hasContextualBinding(string $consumer, string $dependency): bool
    {
        return array_key_exists($dependency, $this->contextualBindings[$consumer] ?? []);
    }

    /**
     * Check frozen declaration presence, including literal null definitions.
     */
    public function hasDefinition(string $id): bool
    {
        return isset($this->definitions[$id]) || array_key_exists($id, $this->definitions);
    }

    public function hasOpaqueContextualBindings(): bool
    {
        foreach ($this->contextualBindings as $bindings) {
            foreach ($bindings as $binding) {
                if (!$this->isPortableMetadata($binding)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check whether an identifier has post-construction fallback callbacks.
     */
    public function hasResolvedHook(string $id): bool
    {
        return isset($this->resolvedHookIds[$id]);
    }

    /**
     * Check whether an identifier has pre-construction fallback callbacks.
     */
    public function hasResolvingHook(string $id): bool
    {
        return isset($this->resolvingHookIds[$id]);
    }

    /**
     * Check whether a scope has cleanup callbacks requiring protected fallback.
     */
    public function hasScopeLeaveHook(string $scope): bool
    {
        return isset($this->scopeLeaveHookScopes[$scope]);
    }

    /**
     * Check whether the frozen runtime uses dependency injection rather than generic invocation.
     */
    public function injectionEnabled(): bool
    {
        return $this->injectionEnabled;
    }

    /**
     * Check whether frozen method attribute processing participates in planning.
     */
    public function methodAttributesEnabled(): bool
    {
        return $this->methodAttributes;
    }

    /**
     * Check whether frozen property attribute processing participates in planning.
     */
    public function propertyAttributesEnabled(): bool
    {
        return $this->propertyAttributes;
    }

    /**
     * Expose frozen attribute-to-resolver class mappings.
     *
     * @return array<class-string, class-string>
     */
    public function registeredAttributeResolvers(): array
    {
        return $this->attributeResolvers;
    }

    /**
     * List attribute types with frozen resolver registrations.
     *
     * @return array<int, string>
     */
    public function registeredAttributeTypes(): array
    {
        return array_keys($this->attributeResolvers);
    }

    /**
     * Check whether the identifier was explicitly designated for runtime resolution.
     */
    public function requiresDynamicService(string $id): bool
    {
        return isset($this->dynamicServiceIds[$id]);
    }

    /**
     * Detect opaque definitions, callbacks or resources that cannot be authenticated by native
     * plans alone.
     */
    public function requiresReleaseIdentity(): bool
    {
        return $this->hasOpaqueCallbacks()
            || $this->hasOpaqueDefinitions()
            || $this->hasOpaqueContextualBindings()
            || $this->hasOpaqueClassResources();
    }

    /**
     * List entries with post-construction callbacks for manifest identity and fallback planning.
     *
     * @return array<int, string>
     */
    public function resolvedHookIds(): array
    {
        return array_keys($this->resolvedHookIds);
    }

    /**
     * List entries with pre-construction callbacks for manifest identity and fallback planning.
     *
     * @return array<int, string>
     */
    public function resolvingHookIds(): array
    {
        return array_keys($this->resolvingHookIds);
    }

    /**
     * List scopes with cleanup callbacks for manifest identity and fallback planning.
     *
     * @return array<int, string>
     */
    public function scopeLeaveHookScopes(): array
    {
        return array_keys($this->scopeLeaveHookScopes);
    }

    /**
     * @return array<string, class-string>
     * @throws ContainerException
     */
    private static function selectedEnvironmentBindings(Repository $repository): array
    {
        $bindings = [];
        foreach ($repository->activeEnvironmentBindings() as $interface => $concrete) {
            if (!interface_exists($interface) || !class_exists($concrete) || !is_a($concrete, $interface, true)) {
                throw new ContainerException("Invalid environment implementation '{$concrete}' for '{$interface}'.");
            }
            $bindings[$interface] = $concrete;
        }

        ksort($bindings, SORT_STRING);

        return $bindings;
    }

    private function definitionIsOpaque(string $id, mixed $definition): bool
    {
        if (($id === ContainerInterface::class || $id === RuntimeContainerInterface::class)
            && $definition instanceof Container
        ) {
            return false;
        }
        if ($definition instanceof RuntimeFactoryDefinition) {
            return true;
        }
        if ($definition instanceof ValueDefinition) {
            return !$this->isPortableMetadata($definition->value);
        }
        if ($definition instanceof AutowireDefinition) {
            return !$this->isPortableMetadata($definition->arguments)
                || !$this->isPortableMetadata($definition->properties);
        }
        if ($definition instanceof AliasDefinition
            || $definition instanceof FactoryDefinition
            || $definition instanceof InputDefinition
        ) {
            return false;
        }

        return !$this->isPortableMetadata($definition);
    }

    private function hasOpaqueCallbacks(): bool
    {
        return $this->closureResources !== []
            || $this->resolvingHookIds !== []
            || $this->resolvedHookIds !== []
            || $this->scopeLeaveHookScopes !== [];
    }

    private function hasOpaqueClassResources(): bool
    {
        return array_any(
            $this->classResources,
            fn(array $resources): bool => !$this->isPortableMetadata($resources),
        );
    }

    private function hasOpaqueDefinitions(): bool
    {
        return array_any(
            $this->definitions,
            fn(mixed $definition, int|string $rawId): bool => $this->definitionIsOpaque(
                (string) $rawId,
                $definition,
            ),
        );
    }

    private function isPortableMetadata(mixed $value): bool
    {
        if ($value instanceof ValueDefinition) {
            return BoundedValueInspector::isScalarNullArray($value->value);
        }
        if ($value instanceof FactoryDefinition || $value instanceof ServiceReference) {
            return true;
        }
        if (is_scalar($value) || $value === null) {
            return true;
        }
        if (!is_array($value)) {
            return false;
        }

        return BoundedValueInspector::isScalarNullArray($value);
    }
}
