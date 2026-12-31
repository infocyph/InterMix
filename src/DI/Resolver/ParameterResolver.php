<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Resolver;

use Infocyph\InterMix\DI\Attribute\AttributeResolution;
use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Internal\ContainerAccess;
use Infocyph\InterMix\DI\Managers\InvocationManager;
use Infocyph\InterMix\DI\Resolver\Concerns\ResolvesAssociativeParameters;
use Infocyph\InterMix\DI\Resolver\Concerns\ResolvesNumericAndVariadicParameters;
use Infocyph\InterMix\DI\Resolver\Concerns\ResolvesParameterAttributes;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\RuntimeFactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/** @internal */
final class ParameterResolver
{
    use ResolvesAssociativeParameters;
    use ResolvesNumericAndVariadicParameters;
    use ResolvesParameterAttributes;

    private const int AUTO_BIND_PLAN_CACHE_LIMIT = 1024;

    private const int INJECT_CACHE_LIMIT = 1024;

    private const int PARAM_ATTRIBUTE_PLAN_CACHE_LIMIT = 4096;

    private const int RESOLUTION_PLAN_CACHE_LIMIT = 2048;

    private const int TYPE_GROUP_CACHE_LIMIT = 4096;

    /** @var array<class-string, bool> Immutable method support only; never bound values or results. */
    private static array $autoBindPlanCache = [];

    private readonly InvocationManager $invocationManager;

    /** @var array<string, array<int, ReflectionAttribute<Inject>>> */
    private array $injectCache = [];

    /** @var array<string, array{inject: array<int, ReflectionAttribute<Inject>>, all: array<int, ReflectionAttribute<object>>}> */
    private array $parameterAttributePlanCache = [];

    /** @var array<string, array{availableParams: array<int, ReflectionParameter>, applyAttribute: bool, attributeData: array<string, mixed>}> */
    private array $resolutionPlanCache = [];

    /** @var array<string, array<int, array<int, ReflectionNamedType>>> */
    private array $typeGroupCache = [];

    /**
     * Reuse the container's invocation guard while resolving reflected parameter dependencies.
     */
    public function __construct(
        private readonly Repository $repository,
        private readonly ClassResolver $classResolver,
    ) {
        $this->invocationManager = ContainerAccess::invocationManager($repository->container());
    }

    /**
     * Check builtin parameter compatibility without coercing configured scalar values.
     *
     * @internal
     */
    public static function acceptsBuiltinValue(mixed $value, string $type): bool
    {
        return match ($type) {
            'mixed' => true,
            'null' => $value === null,
            'true' => $value === true,
            'false' => $value === false,
            'float' => is_float($value) || is_int($value),
            'iterable' => is_iterable($value),
            'callable' => is_callable($value),
            'object' => is_object($value),
            default => get_debug_type($value) === $type,
        };
    }

    /**
     * Convert a bound value without caching execution-owned results; invalid conversions fail closed.
     *
     * @param class-string $class
     * @internal
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public static function bindValue(string $class, mixed $value, bool $nullable = false): mixed
    {
        if ($value instanceof $class || ($nullable && $value === null)) {
            return $value;
        }
        if (!self::supportsAutoBinding($class)) {
            return $value;
        }

        $resolved = $class::fromBoundValue($value);
        if (!$resolved instanceof $class) {
            throw new ContainerException("Auto-binding {$class}::fromBoundValue must return an instance of {$class}.");
        }

        return $resolved;
    }

    /**
     * @param array<int, ReflectionParameter> $parameters
     * @param array<int|string, mixed> $supplied
     * @return array<int|string, mixed>
     */
    public static function normalizeSuppliedParameters(array $parameters, array $supplied): array
    {
        if ($supplied === []) {
            return [];
        }

        $names = [];
        foreach ($parameters as $position => $parameter) {
            if ($parameter->isVariadic() || !array_key_exists($position, $supplied)) {
                continue;
            }

            $name = $parameter->getName();
            if (array_key_exists($name, $supplied)) {
                unset($supplied[$position]);
            } else {
                $names[$position] = $name;
            }
        }
        if ($names === []) {
            return $supplied;
        }

        // Renaming by rebuilding the keys preserves references in the values.
        $keys = array_map(static fn(int|string $key): int|string => $names[$key] ?? $key, array_keys($supplied));

        return array_combine($keys, $supplied);
    }

    /**
     * Detect and validate the class-defined conversion convention without executing user code.
     *
     * @param class-string $class
     * @internal
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public static function supportsAutoBinding(string $class): bool
    {
        if (isset(self::$autoBindPlanCache[$class])) {
            return self::$autoBindPlanCache[$class];
        }
        self::evictCacheKeyIfNeeded(self::$autoBindPlanCache, $class, self::AUTO_BIND_PLAN_CACHE_LIMIT);
        $reflection = ReflectionResource::getClassReflection($class);
        if (!$reflection->hasMethod('fromBoundValue')) {
            return self::$autoBindPlanCache[$class] = false;
        }

        $method = $reflection->getMethod('fromBoundValue');
        $parameters = $method->getParameters();
        if (!$method->isPublic() || !$method->isStatic() || $method->isAbstract()
            || count($parameters) !== 1 || $parameters[0]->isPassedByReference()
        ) {
            throw new ContainerException(
                "Auto-binding requires {$class}::fromBoundValue to be public, static and accept one value by value.",
            );
        }

        return self::$autoBindPlanCache[$class] = true;
    }

    /**
     * Combine named, positional, default, attribute and variadic arguments in declaration order.
     *
     * @param array<int|string, mixed> $suppliedParameters
     * @return array<int<0, max>|string, mixed>
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function resolve(
        ReflectionFunctionAbstract $reflector,
        array $suppliedParameters,
        string $type,
        ?string $consumer = null,
    ): array {
        if ($this->repository->isTracingEnabled()) {
            $this->repository->tracer()->push(
                "{$reflector->getShortName()}() params",
                TraceLevelEnum::Verbose,
            );
        }

        $plan = $this->getResolutionPlan($reflector, $type);
        $availableParams = $plan['availableParams'];
        if ($availableParams === []) {
            return [];
        }

        $suppliedParameters = self::normalizeSuppliedParameters($availableParams, $suppliedParameters);

        [
            'availableParams' => $paramsLeft,
            'processed' => $processed,
            'availableSupply' => $availableSupply,
            'sort' => $sort,
        ] = $this->resolveAssociativeParameters(
            $reflector,
            $availableParams,
            $type,
            $suppliedParameters,
            $plan['attributeData'],
            $consumer ?? $this->ownerFor($reflector),
        );
        if ($paramsLeft === []) {
            return $processed;
        }

        [
            'processed' => $numProcessed,
            'variadic' => $variadic,
        ] = $this->resolveNumericDefaultParameters(
            $reflector,
            $paramsLeft,
            $availableSupply,
            $plan['applyAttribute'],
        );
        $processed += $numProcessed;

        return $variadic !== null
            ? $this->processVariadic($processed, $variadic, $sort)
            : $processed;
    }

    /**
     * Prefer named declarations and seeds before compatible type declarations; preserve captive
     * guards.
     * @param array<int, array<int, ReflectionNamedType>>|null $groups
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public function resolveByDefinitionType(string $name, ReflectionParameter $parameter, ?array $groups = null): mixed
    {
        $container = $this->repository->container();
        if ($this->repository->hasFunctionReference($name)) {
            return $container->get($name);
        }

        $seeded = null;
        if ($this->repository->findScopeSeed($name, $seeded)) {
            $this->invocationManager->assertScopedResolutionAllowed($name);

            return $seeded;
        }
        $groups ??= $this->extractTypeGroups($parameter);
        $declaring = $parameter->getDeclaringClass();
        if (isset($groups[1]) || isset($groups[0][1])) {
            return $this->resolveCompoundDefinition($groups, $declaring);
        }

        $named = $groups[0][0] ?? null;

        return $named === null || $named->isBuiltin()
            ? AttributeResolution::Unresolved
            : $this->resolveNamedDefinitionType(
                $this->normalizeSelfParent($named->getName(), $declaring),
                $seeded,
            );
    }

    /**
     * Resolve a consumer-specific override or return the unresolved marker when absent.
     *
     * @param ReflectionClass<object> $dependency
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public function resolveContextualDependency(string $consumer, ReflectionClass $dependency): mixed
    {
        return $this->resolveContextualBinding($consumer, $dependency->getName());
    }

    /**
     * @template TKey of string
     * @template TValue
     * @param array<TKey, TValue> $cache
     * @param TKey $key
     */
    private static function evictCacheKeyIfNeeded(array &$cache, string $key, int $limit): void
    {
        if (!isset($cache[$key]) && count($cache) >= $limit) {
            $firstKey = array_key_first($cache);
            if (is_string($firstKey)) {
                unset($cache[$firstKey]);
            }
        }
    }

    /**
     * @param array<int|string, mixed> $parameters
     */
    private function alreadyExist(string $className, array $parameters): bool
    {
        return array_any($parameters, fn($value) => $value instanceof $className);
    }

    private function applyEnvOverride(string $fqcn): string
    {
        $concrete = $this->repository->getEnvConcrete($fqcn);

        return $concrete !== null && class_exists($concrete) ? $concrete : $fqcn;
    }

    /**
     * @return array{availableParams: array<int, ReflectionParameter>, applyAttribute: bool, attributeData: array<string, mixed>}
     */
    private function buildResolutionPlan(ReflectionFunctionAbstract $reflector, string $type): array
    {
        $availableParams = $reflector->getParameters();
        $isMethod = $reflector instanceof ReflectionMethod;
        $applyAttribute = $this->repository->isMethodAttributeEnabled()
            && ($type === 'constructor' xor $isMethod);

        return [
            'availableParams' => $availableParams,
            'applyAttribute' => $applyAttribute,
            'attributeData' => $applyAttribute
                ? $this->resolveMethodAttributes($this->getInjectAttributes($reflector))
                : [],
        ];
    }

    /**
     * @return array<int, array<int, ReflectionNamedType>>
     */
    private function buildTypeGroups(ReflectionParameter $parameter): array
    {
        $type = $parameter->getType();

        return match (true) {
            $type instanceof ReflectionNamedType => [[$type]],
            $type instanceof ReflectionIntersectionType => [$this->namedIntersectionMembers($type)],
            !$type instanceof ReflectionUnionType => [],
            default => $this->unionTypeGroups($type),
        };
    }

    /**
     * @return array<int, array<int, ReflectionNamedType>>
     */
    private function extractTypeGroups(ReflectionParameter $parameter): array
    {
        $declaring = $parameter->getDeclaringFunction();
        if ($declaring->isClosure()) {
            return $this->buildTypeGroups($parameter);
        }

        $key = $this->makeParameterTypeGroupKey($parameter);
        if (isset($this->typeGroupCache[$key])) {
            return $this->typeGroupCache[$key];
        }

        $groups = $this->buildTypeGroups($parameter);
        self::evictCacheKeyIfNeeded($this->typeGroupCache, $key, self::TYPE_GROUP_CACHE_LIMIT);
        $this->typeGroupCache[$key] = $groups;

        return $groups;
    }

    /**
     * @return array<int, ReflectionAttribute<Inject>>
     */
    private function getInjectAttributes(ReflectionFunctionAbstract $reflector): array
    {
        if ($reflector->isClosure()) {
            return $reflector->getAttributes(Inject::class);
        }

        $key = $this->reflectorCacheKey($reflector);

        return $this->injectCache[$key] ?? $this->rememberInject(
            $key,
            $reflector->getAttributes(Inject::class),
        );
    }

    /**
     * @return array{
     *   inject: array<int, ReflectionAttribute<Inject>>,
     *   all: array<int, ReflectionAttribute<object>>
     * }
     */
    private function getParameterAttributePlan(ReflectionParameter $parameter): array
    {
        if ($parameter->getDeclaringFunction()->isClosure()) {
            return [
                'inject' => $parameter->getAttributes(Inject::class),
                'all' => $parameter->getAttributes(),
            ];
        }

        $key = $this->makeParameterAttributePlanKey($parameter);

        return $this->parameterAttributePlanCache[$key] ?? $this->rememberParameterAttributePlan($key, [
            'inject' => $parameter->getAttributes(Inject::class),
            'all' => $parameter->getAttributes(),
        ]);
    }

    /**
     * @return array{availableParams: array<int, ReflectionParameter>, applyAttribute: bool, attributeData: array<string, mixed>}
     */
    private function getResolutionPlan(ReflectionFunctionAbstract $reflector, string $type): array
    {
        if ($reflector->isClosure()) {
            return $this->buildResolutionPlan($reflector, $type);
        }

        $key = $this->makeResolutionPlanKey($reflector, $type);

        return $this->resolutionPlanCache[$key]
            ?? $this->rememberResolutionPlan($key, $this->buildResolutionPlan($reflector, $type));
    }

    private function makeParameterAttributePlanKey(ReflectionParameter $parameter): string
    {
        return $this->reflectorCacheKey($parameter->getDeclaringFunction())
            . '|p:' . $parameter->getPosition();
    }

    private function makeParameterTypeGroupKey(ReflectionParameter $parameter): string
    {
        return $this->reflectorCacheKey($parameter->getDeclaringFunction())
            . '|t:' . $parameter->getPosition();
    }

    private function makeResolutionPlanKey(ReflectionFunctionAbstract $reflector, string $type): string
    {
        return $this->reflectorCacheKey($reflector)
            . "|$type|ma:"
            . ($this->repository->isMethodAttributeEnabled() ? '1' : '0');
    }

    /** @return list<ReflectionNamedType> */
    private function namedIntersectionMembers(ReflectionIntersectionType $type): array
    {
        /** @var list<ReflectionNamedType> $members */
        $members = $type->getTypes();

        return $members;
    }

    /**
     * @param ReflectionClass<object>|null $declaring
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function normalizeSelfParent(string $className, ?ReflectionClass $declaring): string
    {
        if ($className === 'self') {
            return $declaring?->getName() ?? $className;
        }

        if ($className === 'parent') {
            $parent = $declaring?->getParentClass();
            if (!$parent instanceof ReflectionClass) {
                throw new ContainerException("Parameter uses 'parent' but no parent class found.");
            }

            return $parent->getName();
        }

        return $className;
    }

    private function ownerFor(ReflectionFunctionAbstract $reflector): string
    {
        return $reflector instanceof ReflectionMethod
            ? $reflector->getDeclaringClass()->getName()
            : '';
    }

    private function reflectorCacheKey(ReflectionFunctionAbstract $reflector): string
    {
        if ($reflector instanceof ReflectionMethod) {
            return $reflector->getDeclaringClass()->getName() . '::' . $reflector->getName();
        }

        return $reflector->getName();
    }

    /**
     * @param array<int, ReflectionAttribute<Inject>> $value
     * @return array<int, ReflectionAttribute<Inject>>
     */
    private function rememberInject(string $key, array $value): array
    {
        self::evictCacheKeyIfNeeded($this->injectCache, $key, self::INJECT_CACHE_LIMIT);
        $this->injectCache[$key] = $value;

        return $value;
    }

    /**
     * @param array{
     *   inject: array<int, ReflectionAttribute<Inject>>,
     *   all: array<int, ReflectionAttribute<object>>
     * } $value
     * @return array{
     *   inject: array<int, ReflectionAttribute<Inject>>,
     *   all: array<int, ReflectionAttribute<object>>
     * }
     */
    private function rememberParameterAttributePlan(string $key, array $value): array
    {
        self::evictCacheKeyIfNeeded(
            $this->parameterAttributePlanCache,
            $key,
            self::PARAM_ATTRIBUTE_PLAN_CACHE_LIMIT,
        );
        $this->parameterAttributePlanCache[$key] = $value;

        return $value;
    }

    /**
     * @param array{availableParams: array<int, ReflectionParameter>, applyAttribute: bool, attributeData: array<string, mixed>} $value
     * @return array{availableParams: array<int, ReflectionParameter>, applyAttribute: bool, attributeData: array<string, mixed>}
     */
    private function rememberResolutionPlan(string $key, array $value): array
    {
        self::evictCacheKeyIfNeeded($this->resolutionPlanCache, $key, self::RESOLUTION_PLAN_CACHE_LIMIT);
        $this->resolutionPlanCache[$key] = $value;

        return $value;
    }

    /**
     * @param array<int, array<int, ReflectionNamedType>> $groups
     * @param ReflectionClass<object>|null $declaring
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function resolveCompoundDefinition(array $groups, ?ReflectionClass $declaring): mixed
    {
        $seen = [];
        $seeded = null;
        foreach (array_merge(...$groups) as $named) {
            $typeName = $this->normalizeSelfParent($named->getName(), $declaring);
            if ($named->isBuiltin() || isset($seen[$typeName])) {
                continue;
            }
            $seen[$typeName] = true;

            $resolved = $this->resolveNamedDefinitionType($typeName, $seeded);
            if ($resolved !== AttributeResolution::Unresolved
                && $this->satisfiesAnyTypeGroup($resolved, $groups, $declaring)
            ) {
                return $resolved;
            }
        }

        return AttributeResolution::Unresolved;
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function resolveContextualBinding(string $consumer, string $dependency): mixed
    {
        if ($consumer === ''
            || !$this->repository->hasContextualBinding($consumer, $dependency)
        ) {
            return AttributeResolution::Unresolved;
        }

        $binding = $this->repository->getContextualBinding($consumer, $dependency);
        $container = $this->repository->container();

        if ($binding instanceof ServiceReference) {
            return $container->get($binding->id);
        }
        if ($binding instanceof ValueDefinition) {
            return $binding->value;
        }
        if ($binding instanceof RuntimeFactoryDefinition || $binding instanceof FactoryDefinition) {
            return $binding->resolve($container);
        }
        if (is_string($binding) && (class_exists($binding) || interface_exists($binding))) {
            return $this->classResolver->resolveClassInstance(
                ReflectionResource::getClassReflection($this->applyEnvOverride($binding)),
            );
        }

        // Transitional 10.x runtime contextual semantics. Builder-owned 11.0
        // configuration stores only the explicit wrapper/class forms above.
        if (is_callable($binding)) {
            return $binding($container);
        }
        if (is_string($binding) && $this->repository->hasFunctionReference($binding)) {
            return $container->get($binding);
        }

        return $binding;
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function resolveNamedDefinitionType(string $name, mixed &$seeded): mixed
    {
        $container = $this->repository->container();
        if ($this->repository->hasFunctionReference($name)) {
            return $container->get($name);
        }

        if ($this->repository->findScopeSeed($name, $seeded)) {
            $this->invocationManager->assertScopedResolutionAllowed($name);

            return $seeded;
        }
        if (!$this->repository->hasMissingHooks()
            || $container->has($name)
            || !$this->repository->tryResolveMissing($name)
            || !$this->repository->hasFunctionReference($name)
        ) {
            return AttributeResolution::Unresolved;
        }

        return $container->get($name);
    }

    /**
     * @return array<int, array<int, ReflectionNamedType>>
     */
    private function unionTypeGroups(ReflectionUnionType $type): array
    {
        $groups = [];
        foreach ($type->getTypes() as $candidate) {
            $groups[] = $candidate instanceof ReflectionNamedType
                ? [$candidate]
                : $this->namedIntersectionMembers($candidate);
        }

        return $groups;
    }
}
