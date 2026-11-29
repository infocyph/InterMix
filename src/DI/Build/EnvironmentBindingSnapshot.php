<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Resolver\Repository;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;

/** @internal */
final class EnvironmentBindingSnapshot
{
    /**
     * Freeze reachable environment-selected implementations without constructing the dependency
     * graph.
     *
     * @param array<int|string, mixed> $definitions
     * @param array<string, array<string, mixed>> $contextualBindings
     * @return array<string, class-string>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    public function capture(
        Repository $repository,
        array $definitions,
        array $contextualBindings,
    ): array {
        if ($repository->getEnvironment() === null) {
            return [];
        }

        $pending = $this->seedTypes($repository, $definitions, $contextualBindings);
        $bindings = [];
        $seen = [];
        while (($type = array_pop($pending)) !== null) {
            if (isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            $type = $this->resolveEnvironmentType($repository, $type, $pending, $bindings);
            if (class_exists($type)) {
                $class = ReflectionResource::getClassReflection($type);
                $this->appendConstructorTypes($class, $pending);
                $resource = $repository->getClassResourceFor($class->getName())['method'] ?? null;
                $this->appendMethodTypes($repository, $class, is_array($resource) ? ($resource['on'] ?? null) : null, $pending);
                if ($repository->isPropertyAttributeEnabled()) {
                    $this->appendPropertyTypes($repository, $class, $pending);
                }
            }
        }
        ksort($bindings, SORT_STRING);

        return $bindings;
    }

    /** @param list<string> $pending */
    private function appendCallableTypes(ReflectionMethod $method, bool $attributes, array &$pending): void
    {
        foreach ($method->getParameters() as $parameter) {
            foreach ($this->namedTypes($parameter->getType()) as $parameterType) {
                if (!$parameterType->isBuiltin()) {
                    $this->appendDependency($parameterType->getName(), $pending);
                }
            }
            if ($attributes) {
                $target = StaticInjectPlanner::parameterTarget($parameter);
                if ($target !== null) {
                    $this->appendDependency($target, $pending);
                }
            }
        }
    }

    /**
     * @param ReflectionClass<object> $class
     * @param list<string> $pending
     */
    private function appendConstructorTypes(ReflectionClass $class, array &$pending): void
    {
        $constructor = $class->getConstructor();
        if ($constructor !== null) {
            $this->appendCallableTypes($constructor, false, $pending);
        }
    }

    /**
     * @param list<string> $pending
     */
    private function appendDependency(string $dependency, array &$pending): void
    {
        if (class_exists($dependency) || interface_exists($dependency)) {
            $pending[] = $dependency;
        }
    }

    /**
     * @param ReflectionClass<object> $class
     * @param list<string> $pending
     * @throws \ReflectionException
     */
    private function appendMethodTypes(Repository $repository, ReflectionClass $class, mixed $method, array &$pending): void
    {
        if (is_string($method) && $class->hasMethod($method)) {
            $this->appendCallableTypes($class->getMethod($method), $repository->isMethodAttributeEnabled(), $pending);
        }
    }

    /**
     * @param array<array-key, mixed> $definition
     * @param list<string> $pending
     * @throws \ReflectionException
     */
    private function appendRecipeTypes(Repository $repository, array $definition, array &$pending): void
    {
        $class = $definition[0] ?? null;
        if (!is_string($class) || !class_exists($class)) {
            return;
        }

        $pending[] = $class;
        $this->appendMethodTypes($repository, ReflectionResource::getClassReflection($class), $definition[1] ?? null, $pending);
    }

    /**
     * Discover the same built-in attribute targets as the static property planner.
     * @param ReflectionClass<object> $class
     * @param list<string> $pending
     */
    private function appendPropertyTypes(Repository $repository, ReflectionClass $class, array &$pending): void
    {
        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            $registered = $repository->getClassResourceFor($current->getName())['property'] ?? [];
            foreach ($current->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $current->getName()
                    || (is_array($registered) && array_key_exists($property->getName(), $registered))
                ) {
                    continue;
                }

                $target = StaticPropertyPlanner::attributeTarget($property);
                if ($target !== null) {
                    $this->appendDependency($target, $pending);
                }
            }
        }
    }

    /**
     * @param array<string, array<string, mixed>> $contextualBindings
     * @return list<string>
     */
    private function contextualTypes(array $contextualBindings): array
    {
        $types = [];
        foreach ($contextualBindings as $bindings) {
            foreach ($bindings as $binding) {
                if (is_string($binding) && (class_exists($binding) || interface_exists($binding))) {
                    $types[] = $binding;
                }
            }
        }

        return $types;
    }

    /** @return list<ReflectionNamedType> */
    private function namedTypes(?ReflectionType $type): array
    {
        if ($type instanceof ReflectionNamedType) {
            return [$type];
        }
        if (!$type instanceof ReflectionUnionType && !$type instanceof ReflectionIntersectionType) {
            return [];
        }

        $types = [];
        foreach ($type->getTypes() as $member) {
            foreach ($this->namedTypes($member) as $named) {
                $types[] = $named;
            }
        }

        return $types;
    }

    /**
     * @param list<string> $pending
     * @param array<string, class-string> $bindings
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function resolveEnvironmentType(
        Repository $repository,
        string $type,
        array &$pending,
        array &$bindings,
    ): string {
        $concrete = $repository->getEnvConcrete($type);
        if ($concrete === null) {
            return $type;
        }
        if (!interface_exists($type) || !class_exists($concrete) || !is_a($concrete, $type, true)) {
            throw new ContainerException("Invalid environment implementation '$concrete' for '$type'.");
        }

        $bindings[$type] = $concrete;
        $pending[] = $concrete;

        return $concrete;
    }

    /**
     * @param array<int|string, mixed> $definitions
     * @param array<string, array<string, mixed>> $contextualBindings
     * @return list<string>
     * @throws \ReflectionException
     */
    private function seedTypes(Repository $repository, array $definitions, array $contextualBindings): array
    {
        $types = [];
        foreach ($definitions as $id => $definition) {
            if ($definition instanceof AutowireDefinition) {
                if (is_string($id) && interface_exists($id)) {
                    $types[] = $id;
                }
                $types[] = $definition->class;
            } elseif (is_string($definition) && class_exists($definition)) {
                $types[] = $definition;
            } elseif (is_array($definition)) {
                $this->appendRecipeTypes($repository, $definition, $types);
            }
        }

        return array_merge($types, $this->contextualTypes($contextualBindings));
    }
}
