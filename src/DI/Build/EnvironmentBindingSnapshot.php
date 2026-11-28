<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Resolver\Repository;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionIntersectionType;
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

        $pending = $this->seedTypes($definitions, $contextualBindings);
        $bindings = [];
        $seen = [];
        while (($type = array_pop($pending)) !== null) {
            if (isset($seen[$type])) {
                continue;
            }
            $seen[$type] = true;
            $type = $this->resolveEnvironmentType($repository, $type, $pending, $bindings);
            $this->appendConstructorTypes($type, $pending);
        }
        ksort($bindings, SORT_STRING);

        return $bindings;
    }

    /**
     * @param list<string> $pending
     * @throws \ReflectionException
     */
    private function appendConstructorTypes(string $type, array &$pending): void
    {
        if (!class_exists($type)) {
            return;
        }

        $constructor = ReflectionResource::getClassReflection($type)->getConstructor();
        if ($constructor === null) {
            return;
        }

        foreach ($constructor->getParameters() as $parameter) {
            foreach ($this->namedTypes($parameter->getType()) as $parameterType) {
                if ($parameterType->isBuiltin()) {
                    continue;
                }
                $this->appendDependency($parameterType->getName(), $pending);
            }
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
     */
    private function seedTypes(array $definitions, array $contextualBindings): array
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
            }
        }

        return array_merge($types, $this->contextualTypes($contextualBindings));
    }
}
