<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Resolver;

use Infocyph\InterMix\DI\Attribute\AttributeResolution;
use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Internal\ClassResolution;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionClass;
use ReflectionMethod;

/** @internal */
final class ClassResolver
{
    use TracksResolutionAncestry;

    private readonly ParameterResolver $parameterResolver;

    private readonly PropertyResolver $propertyResolver;

    /** @var array<int|string, array<int, string>> Tracing-only class ancestry by carrier. */
    private array $classStacks = [];

    /**
     * Share repository, parameter and property resolution state for reflected class construction.
     */
    public function __construct(private readonly Repository $repository)
    {
        $this->parameterResolver = new ParameterResolver($repository, $this);
        $this->propertyResolver = new PropertyResolver($repository, $this);
    }

    /** @return array{ParameterResolver, PropertyResolver} */
    public function reflectionResolvers(): array
    {
        return [$this->parameterResolver, $this->propertyResolver];
    }

    /**
     * Construct or reuse an instance and retain any requested post-construction method result
     * separately.
     *
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $constructorParameters
     * @param array<int|string, mixed> $methodParameters
     * @param array<string, mixed> $propertyParameters
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    public function resolve(
        ReflectionClass $class,
        mixed $supplied = null,
        string|bool|null $callMethod = null,
        bool $make = false,
        array $constructorParameters = [],
        array $methodParameters = [],
        array $propertyParameters = [],
    ): ClassResolution {
        $requestedClassName = $class->getName();
        $isInterface = $class->isInterface();
        $activated = $isInterface
            && $this->repository->getEnvConcrete($requestedClassName) === null
            && $this->repository->hasMissingHooks()
                ? $this->resolveMissingInterface($requestedClassName)
                : null;
        if ($activated instanceof ClassResolution) {
            if (!is_string($callMethod) || $callMethod === '') {
                return $activated;
            }

            return new ClassResolution(
                $activated->instance,
                $this->invokeResolvedMethod(
                    $activated->instance::class,
                    $callMethod,
                    $activated->instance,
                    $methodParameters,
                ),
                true,
            );
        }

        $class = $isInterface ? $this->getConcreteClassForInterface($class, $supplied) : $class;
        $className = $class->getName();
        $traceOwner = $this->beginTrace($className);

        try {
            $resolved = $make
                ? $this->resolveMake(
                    $class,
                    $callMethod,
                    $constructorParameters,
                    $methodParameters,
                    $propertyParameters,
                )
                : $this->resolveClassResources(
                    $class,
                    $className,
                    $callMethod,
                    $constructorParameters,
                    $methodParameters,
                    $propertyParameters,
                );
            if ($requestedClassName !== $className) {
                $this->repository->markResolved($requestedClassName);
            }
            $this->repository->markResolved($className);

            return $resolved;
        } finally {
            $this->endTrace($traceOwner);
        }
    }

    /**
     * Resolve the reflected class using current resources and return only its instance.
     *
     * @param ReflectionClass<object> $class
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    public function resolveClassInstance(ReflectionClass $class): object
    {
        return $this->resolve($class)->instance;
    }

    /**
     * Resolve an explicit injection target, returning the unresolved marker when no target is
     * applicable.
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public function resolveInject(Inject $inject): mixed
    {
        $typeData = $inject->getParameterData();
        if (!is_array($typeData)) {
            return AttributeResolution::Unresolved;
        }

        $type = $typeData['type'] ?? null;
        $data = $typeData['data'] ?? [];
        if (!is_string($type) || $type === '') {
            return AttributeResolution::Unresolved;
        }

        $fromDefinition = $this->resolveInjectFromDefinition($type);
        if ($fromDefinition !== AttributeResolution::Unresolved) {
            return $fromDefinition;
        }

        $fromFunction = $this->resolveInjectFromFunction($type, (array) $data);
        if ($fromFunction !== AttributeResolution::Unresolved) {
            return $fromFunction;
        }

        return $this->resolveInjectFromClassOrInterface($type);
    }

    private function beginTrace(string $className): int|string|null
    {
        if (!$this->repository->isTracingEnabled()) {
            return null;
        }

        $context = $this->resolutionOwner();
        $stack = $this->classStacks[$context] ?? [];
        $parent = end($stack);
        if (is_string($parent) && $parent !== $className) {
            $this->repository->tracer()->recordDependency($parent, $className, 'class');
        }
        $stack[] = $className;
        $this->classStacks[$context] = $stack;
        $this->repository->tracer()->push("class:$className");

        return $context;
    }

    private function endTrace(int|string|null $context): void
    {
        if ($context === null) {
            return;
        }

        array_pop($this->classStacks[$context]);
        if ($this->classStacks[$context] === []) {
            unset($this->classStacks[$context]);
        }
    }

    /**
     * @param ReflectionClass<object> $class
     * @return ReflectionClass<object>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    private function getConcreteClassForInterface(ReflectionClass $class, mixed $supplied): ReflectionClass
    {
        $className = $class->getName();
        $envConcrete = $this->repository->getEnvConcrete($className);
        if ($envConcrete !== null) {
            $concrete = ReflectionResource::getClassReflection($envConcrete);
            if (!$concrete->implementsInterface($className)) {
                throw new ContainerException("$envConcrete doesn't implement $className");
            }

            return $concrete;
        }

        if (!is_string($supplied) || !class_exists($supplied)) {
            $provided = is_scalar($supplied) || $supplied === null
                ? (string) $supplied
                : get_debug_type($supplied);

            throw new ContainerException("Resolution failed ($provided) for interface $className");
        }

        $concrete = ReflectionResource::getClassReflection($supplied);
        if (!$concrete->implementsInterface($className)) {
            throw new ContainerException("$supplied doesn't implement $className");
        }

        return $concrete;
    }

    /**
     * @param array<int|string, mixed> $supplied
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    private function invokeResolvedMethod(
        string $className,
        string $method,
        object $instance,
        array $supplied = [],
    ): mixed {
        /** @var ReflectionMethod $refMethod */
        $refMethod = ReflectionResource::getCallableReflection([$className, $method]);

        return $refMethod->invokeArgs(
            $instance,
            $this->resolveMethodArguments($className, $refMethod, $supplied),
        );
    }

    private function readConfiguredMethod(string $className): ?string
    {
        $classRes = $this->repository->getClassResourceFor($className);
        $method = is_array($classRes['method'] ?? null)
            ? ($classRes['method']['on'] ?? null)
            : null;

        return is_string($method) ? $method : null;
    }

    /**
     * @return array<int|string, mixed>
     */
    private function readConstructorParams(string $className): array
    {
        return $this->readResourceParams($className, 'constructor');
    }

    /**
     * @return array<int|string, mixed>
     */
    private function readMethodParams(string $className): array
    {
        return $this->readResourceParams($className, 'method');
    }

    /**
     * @return array<int|string, mixed>
     */
    private function readResourceParams(string $className, string $scope): array
    {
        $resource = $this->repository->getClassResourceFor($className)[$scope] ?? null;
        $params = is_array($resource) ? ($resource['params'] ?? []) : [];

        return is_array($params) ? $params : [];
    }

    /**
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $constructorParameters
     * @param array<int|string, mixed> $methodParameters
     * @param array<string, mixed> $propertyParameters
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveClassResources(
        ReflectionClass $class,
        string $className,
        string|bool|null $callMethod,
        array $constructorParameters,
        array $methodParameters,
        array $propertyParameters,
    ): ClassResolution {
        $owner = $this->beginResolutionEntry(
            $className,
            "Circular dependency on {$className}",
        );

        try {
            $resolved = $this->repository->getResolvedResourceFor($className);
            if (!$resolved instanceof ClassResolution) {
                $instance = $this->resolveConstructor($class, $constructorParameters);
                $this->propertyResolver->resolve($class, $instance, $propertyParameters);
                $resolved = new ClassResolution($instance);
                $this->repository->setResolvedResource($className, $resolved);
            }

            return $this->resolveMethod($class, $callMethod, $resolved, $methodParameters);
        } finally {
            $this->endResolutionEntry($className, $owner);
        }
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private function resolveConfiguredTargetMethod(
        ReflectionClass $class,
        string $className,
        string|bool|null $callMethod,
    ): ?string {
        $method = $callMethod === null || $callMethod === false || $callMethod === '' || $callMethod === '0'
            ? $this->readConfiguredMethod($className)
            : $callMethod;

        return is_string($method) && $class->hasMethod($method) ? $method : null;
    }

    /**
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $supplied
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveConstructor(ReflectionClass $class, array $supplied = []): object
    {
        $className = $class->getName();
        if (!$class->isInstantiable()) {
            throw new ContainerException("$className is not instantiable!");
        }

        $constructor = $class->getConstructor();
        if ($constructor === null) {
            return $class->newInstanceWithoutConstructor();
        }

        return $class->newInstanceArgs(
            $this->parameterResolver->resolve(
                $constructor,
                $supplied + $this->readConstructorParams($className),
                'constructor',
                $className,
            ),
        );
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function resolveInjectFromClassOrInterface(string $type): mixed
    {
        if ($this->repository->hasFunctionReference($type)) {
            return $this->repository->container()->get($type);
        }

        if ($this->repository->hasMissingHooks()
            && !$this->repository->container()->has($type)
            && $this->repository->tryResolveMissing($type)
            && $this->repository->hasFunctionReference($type)
        ) {
            return $this->repository->container()->get($type);
        }

        if (!class_exists($type) && !interface_exists($type)) {
            return AttributeResolution::Unresolved;
        }

        if (interface_exists($type)) {
            $envConcrete = $this->repository->getEnvConcrete($type);
            if ($envConcrete !== null && class_exists($envConcrete)) {
                $type = $envConcrete;
            }
        }

        return $this->resolveClassInstance(ReflectionResource::getClassReflection($type));
    }

    private function resolveInjectFromDefinition(string $type): mixed
    {
        return $this->repository->hasFunctionReference($type)
            ? $this->repository->container()->get($type)
            : AttributeResolution::Unresolved;
    }

    /**
     * @param array<int|string, mixed> $data
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveInjectFromFunction(string $type, array $data): mixed
    {
        if (!function_exists($type)) {
            return AttributeResolution::Unresolved;
        }

        $reflectionFn = ReflectionResource::getFunctionReflection($type);

        return $type(...$this->parameterResolver->resolve($reflectionFn, $data, 'constructor'));
    }

    /**
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $constructorParameters
     * @param array<int|string, mixed> $methodParameters
     * @param array<string, mixed> $propertyParameters
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveMake(
        ReflectionClass $class,
        string|bool|null $callMethod,
        array $constructorParameters,
        array $methodParameters,
        array $propertyParameters,
    ): ClassResolution {
        $instance = $this->resolveConstructor($class, $constructorParameters);
        $this->propertyResolver->resolve($class, $instance, $propertyParameters);

        return $this->resolveMethod(
            $class,
            $callMethod,
            new ClassResolution($instance),
            $methodParameters,
        );
    }

    /**
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $methodParameters
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveMethod(
        ReflectionClass $class,
        string|bool|null $callMethod,
        ClassResolution $resolved,
        array $methodParameters = [],
    ): ClassResolution {
        if ($callMethod === false) {
            return $resolved;
        }

        $className = $class->getName();
        $method = $this->resolveTargetMethod($class, $className, $callMethod);
        if ($method === null) {
            return $resolved;
        }

        return new ClassResolution(
            $resolved->instance,
            $this->invokeResolvedMethod($className, $method, $resolved->instance, $methodParameters),
            true,
        );
    }

    /**
     * @param array<int|string, mixed> $supplied
     * @return array<int|string, mixed>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveMethodArguments(
        string $className,
        ReflectionMethod $refMethod,
        array $supplied = [],
    ): array {
        return $this->parameterResolver->resolve(
            $refMethod,
            $supplied + $this->readMethodParams($className),
            'method',
            $className,
        );
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function resolveMissingInterface(string $interface): ?ClassResolution
    {
        if (!$this->repository->tryResolveMissing($interface)
            || !$this->repository->hasFunctionReference($interface)
        ) {
            return null;
        }

        $resolved = $this->repository->container()->get($interface);
        if (!is_object($resolved) || !$resolved instanceof $interface) {
            throw new ContainerException("Resolved service doesn't implement $interface");
        }

        return new ClassResolution($resolved);
    }

    /**
     * @param ReflectionClass<object> $class
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function resolveTargetMethod(
        ReflectionClass $class,
        string $className,
        string|bool|null $callMethod,
    ): ?string {
        if (is_string($callMethod) && $callMethod !== '') {
            if (!$class->hasMethod($callMethod)) {
                throw new ContainerException("Method {$className}::{$callMethod}() does not exist.");
            }

            return $callMethod;
        }

        return $this->resolveConfiguredTargetMethod($class, $className, $callMethod);
    }
}
