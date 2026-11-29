<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Invoker;

use Infocyph\InterMix\DI\Internal\ClassResolution;
use Infocyph\InterMix\DI\Resolver\Repository;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\DI\Support\DirectFactory;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\InputDefinition;
use Infocyph\InterMix\DI\Support\RuntimeFactoryDefinition;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use InvalidArgumentException;
use ReflectionException;

final readonly class GenericCall
{
    /**
     * Constructor for the GenericCall class.
     *
     * @param Repository $repository The repository instance used for resource management.
     */
    public function __construct(
        private Repository $repository,
    ) {}

    /**
     * Resolves a class instance (without any DI magic),
     * sets properties, and optionally invokes a method.
     *
     * @param string $class Fully-qualified class name to instantiate.
     * @param string|false|null $method Method to call, false to construct only, or null for configured behavior.
     * @param bool $make Kept for resolver-contract parity.
     * @param array<int|string, mixed> $constructorParameters Ephemeral constructor arguments.
     * @param array<int|string, mixed> $methodParameters Ephemeral method arguments.
     * @param array<string, mixed> $propertyParameters Ephemeral property overrides.
     * @throws ReflectionException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    public function classSettler(
        string $class,
        string|false|null $method = null,
        bool $make = false,
        array $constructorParameters = [],
        array $methodParameters = [],
        array $propertyParameters = [],
    ): ClassResolution {
        // Generic resolution always constructs a fresh object, so the parity flag has no further effect.
        unset($make);
        $classResource = $this->repository->getClassResourceFor($class);

        // Constructor parameters
        $ctorParams = $constructorParameters
            + $this->readNestedArray($classResource, ['constructor', 'params']);
        // Reflection consumes integer keys positionally; preserve order and named arguments.
        /** @var array<int<0, max>|string, mixed> $arguments */
        $arguments = array_merge($ctorParams);
        $instance = ReflectionResource::getClassReflection($class)->newInstanceArgs($arguments);
        $this->repository->markResolved($class);

        // Set class properties (if any)
        $props = $propertyParameters + $this->readNestedArray($classResource, ['property']);
        $this->setProperties($instance, $props);

        // Determine method to invoke (method param, or classResource's configured "method", or defaultMethod)
        if ($method === false) {
            return new ClassResolution($instance);
        }

        $explicitMethod = is_string($method) && $method !== '';
        $method ??= $this->readNestedString($classResource, ['method', 'on']) ?? $this->repository->getDefaultMethod();
        if ($method === null || $method === '' || $method === '0' || !method_exists($instance, $method)) {
            if ($explicitMethod) {
                throw new ContainerException('Method ' . $instance::class . "::{$method}() does not exist.");
            }

            return new ClassResolution($instance);
        }

        return new ClassResolution(
            $instance,
            $this->invokeMethod($instance, $method, $classResource, $methodParameters),
            true,
        );
    }

    /**
     * Executes a closure with given parameters and returns the result.
     *
     * @param callable $closure The closure to execute.
     * @param array<int|string, mixed> $params Additional parameters to pass to the closure.
     * @return mixed The result of calling the closure.
     */
    public function closureSettler(callable $closure, array $params = []): mixed
    {
        return $closure(...$params);
    }

    /**
     * Resolves a definition without dependency-injection semantics.
     *
     * @throws ReflectionException
     */
    public function resolveByDefinition(string $name): mixed
    {
        $definition = $this->repository->getFunctionDefinition($name);

        $resolved = match (true) {
            $definition instanceof ValueDefinition => $definition->value,
            $definition instanceof InputDefinition => throw new ContainerException(
                "Required scoped input '{$name}' was not supplied.",
            ),
            $definition instanceof AutowireDefinition => $this->classSettler(
                $this->repository->getEnvConcrete($name) ?? $definition->class,
                false,
                true,
                $definition->arguments,
                [],
                $definition->properties,
            )->instance,
            $definition instanceof RuntimeFactoryDefinition,
            $definition instanceof FactoryDefinition => $definition->resolve($this->repository->container()),
            $definition instanceof DirectFactory => $definition->resolve(),
            $definition instanceof \Closure => $definition(),
            is_array($definition) => $this->resolveArrayDefinition($definition),
            default => $this->resolveScalarDefinition($definition),
        };
        $this->repository->markResolved($name);

        return $resolved;
    }

    /**
     * Invokes a method on an object, with optional parameters.
     *
     * @param object $instance Object on which to invoke the method.
     * @param string $method Method to invoke.
     * @param array<string, mixed> $classResource Class resource with method parameter data.
     * @return mixed The result of the method invocation.
     */
    /**
     * @param array<string, mixed> $classResource
     * @param array<int|string, mixed> $supplied
     * @throws \ReflectionException
     */
    private function invokeMethod(
        object $instance,
        string $method,
        array $classResource,
        array $supplied = [],
    ): mixed {
        $params = $supplied + $this->readNestedArray($classResource, ['method', 'params']);
        $reflectionMethod = ReflectionResource::getClassReflection($instance)->getMethod($method);

        return $reflectionMethod->invokeArgs($instance, $params);
    }

    /**
     * @param array<string, mixed> $source
     * @param array<int, string> $keys
     * @return array<int|string, mixed>
     */
    private function readNestedArray(array $source, array $keys): array
    {
        $value = $source;
        foreach ($keys as $key) {
            if (!is_array($value) || !isset($value[$key])) {
                return [];
            }
            $value = $value[$key];
        }

        return is_array($value) ? $value : [];
    }

    /**
     * @param array<string, mixed> $source
     * @param array<int, string> $keys
     */
    private function readNestedString(array $source, array $keys): ?string
    {
        $value = $source;
        foreach ($keys as $key) {
            if (!is_array($value) || !isset($value[$key])) {
                return null;
            }
            $value = $value[$key];
        }

        return is_string($value) ? $value : null;
    }

    /**
     * @param array<int|string, mixed> $definition
     *
     * @throws ReflectionException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    private function resolveArrayDefinition(array $definition): mixed
    {
        $class = $definition[0] ?? null;
        if (!is_string($class) || !class_exists($class)) {
            return $definition;
        }

        $method = isset($definition[1]) && is_string($definition[1]) ? $definition[1] : null;
        $resolved = $this->classSettler($class, $method);

        return $method !== null ? $resolved->returned : $resolved->instance;
    }

    /**
     * @throws ReflectionException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    private function resolveScalarDefinition(mixed $definition): mixed
    {
        if (is_string($definition) && class_exists($definition)) {
            return $this->classSettler($definition)->instance;
        }

        if (is_string($definition) && function_exists($definition)) {
            return $definition();
        }

        return $definition;
    }

    /**
     * Sets properties on an instance.
     *
     * @param object $instance Object to set properties on
     * @param array<int|string, mixed> $properties Properties to set
     *
     * @throws ReflectionException
     * @throws \InvalidArgumentException
     */
    private function setProperties(object $instance, array $properties): void
    {
        $refClass = ReflectionResource::getClassReflection($instance);

        foreach ($properties as $prop => $val) {
            if (!is_string($prop)) {
                continue;
            }
            if ($refClass->hasProperty($prop)) {
                $rProp = $refClass->getProperty($prop);

                // static vs non-static
                $target = $rProp->isStatic() ? null : $instance;
                $rProp->setValue($target, $val);
            } else {
                throw new InvalidArgumentException('Property ' . $prop . ' does not exist on class ' . $instance::class);
            }
        }
    }
}
