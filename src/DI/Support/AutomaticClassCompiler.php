<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Support;

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Build\DefinitionGraph;
use Infocyph\InterMix\DI\Internal\BoundedValueInspector;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionUnionType;

/**
 * Builds direct class recipes only when dynamic DI behavior cannot apply.
 *
 * @internal
 */
final class AutomaticClassCompiler
{
    /**
     * Try generating a direct class resolver; unsupported class features leave resolution dynamic.
     *
     * @param DefinitionGraph $graph Immutable build-time container state.
     * @param string $definition Registered class-string definition.
     * @return array{code: string|null, signature: array<string, mixed>|null, reason: string}
     * @throws \ReflectionException
     */
    public function compile(DefinitionGraph $graph, string $definition): array
    {
        $class = ReflectionResource::getClassReflection($definition);
        if (!$class->isInstantiable()) {
            return $this->skipped('class definition is not instantiable');
        }

        $issue = $this->eligibilityIssue($graph, $class);
        if ($issue !== null) {
            return $this->skipped($issue);
        }

        $constructor = $class->getConstructor();
        $arguments = $constructor === null
            ? []
            : $this->compileConstructorArguments($class, $constructor->getParameters());
        $fqcn = '\\' . ltrim($class->getName(), '\\');

        return [
            'code' => "new {$fqcn}(" . implode(', ', $arguments) . ')',
            'signature' => ['kind' => 'class', 'class' => $class->getName()],
            'reason' => '',
        ];
    }

    /**
     * @param ReflectionClass<object> $class Constructor owner.
     * @param array<int, ReflectionParameter> $parameters Constructor parameters.
     * @return array<int, string>
     */
    private function compileConstructorArguments(ReflectionClass $class, array $parameters): array
    {
        $arguments = [];
        foreach ($parameters as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
                $dependency = $this->normalizedDependencyType($class, $type->getName());
                $arguments[] = '$c->get(\\' . ltrim((string) $dependency, '\\') . '::class)';

                continue;
            }
            if ($parameter->isDefaultValueAvailable()) {
                $arguments[] = var_export($parameter->getDefaultValue(), true);

                continue;
            }
            if ($parameter->allowsNull()) {
                $arguments[] = 'null';
            }
        }

        return $arguments;
    }

    /**
     * @param DefinitionGraph $graph Immutable build-time container state.
     * @param ReflectionClass<object> $class Constructor owner.
     * @param ReflectionParameter $parameter Constructor parameter being inspected.
     * @param array<string, true> $resolvedTypes Previously inspected dependency types.
     */
    private function constructorParameterIssue(
        DefinitionGraph $graph,
        ReflectionClass $class,
        ReflectionParameter $parameter,
        array &$resolvedTypes,
    ): ?string {
        $type = $parameter->getType();
        $unsupported = match (true) {
            $parameter->isVariadic() => 'is variadic',
            $parameter->getAttributes() !== [] => 'has attributes',
            $type instanceof ReflectionUnionType, $type instanceof ReflectionIntersectionType => 'has a union or intersection type',
            default => null,
        };
        if ($unsupported !== null) {
            return "constructor parameter '{$parameter->getName()}' {$unsupported}";
        }
        if (!$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return $this->defaultParameterIssue($parameter);
        }

        $dependency = $this->normalizedDependencyType($class, $type->getName());
        if ($dependency === null) {
            return "constructor parameter '{$parameter->getName()}' has an unsupported relative type";
        }

        if ($graph->hasDefinition($parameter->getName())) {
            return "constructor parameter '{$parameter->getName()}' is shadowed by a named definition";
        }
        if ($graph->hasContextualBinding($class->getName(), $dependency)) {
            return "constructor dependency '$dependency' has a contextual binding";
        }
        if (isset($resolvedTypes[$dependency])) {
            return "constructor dependency '$dependency' occurs more than once";
        }
        $resolvedTypes[$dependency] = true;

        return null;
    }

    private function defaultParameterIssue(ReflectionParameter $parameter): ?string
    {
        if ($parameter->isDefaultValueAvailable()) {
            return BoundedValueInspector::isScalarNullArray($parameter->getDefaultValue())
                ? null
                : "constructor parameter '{$parameter->getName()}' has a non-exportable default";
        }

        return $parameter->allowsNull()
            ? null
            : "constructor parameter '{$parameter->getName()}' cannot be represented safely";
    }

    /**
     * @param DefinitionGraph $graph Immutable build-time container state.
     * @param ReflectionClass<object> $class Reflected automatic class definition.
     */
    private function eligibilityIssue(DefinitionGraph $graph, ReflectionClass $class): ?string
    {
        $className = $class->getName();
        $resources = array_keys($graph->classResourcesFor($className));
        if ($resources !== []) {
            sort($resources, SORT_STRING);

            return 'class has registered ' . implode(', ', $resources) . ' resources';
        }

        if ($this->hasInjectablePropertyAttribute($graph, $class)) {
            return 'class has an enabled injectable property attribute';
        }

        $constructor = $class->getConstructor();
        if ($constructor === null) {
            return null;
        }

        $resolvedTypes = [];
        foreach ($constructor->getParameters() as $parameter) {
            $issue = $this->constructorParameterIssue($graph, $class, $parameter, $resolvedTypes);
            if ($issue !== null) {
                return $issue;
            }
        }

        return null;
    }

    /**
     * @param DefinitionGraph $graph Immutable build-time container state.
     * @param ReflectionClass<object> $class Class being inspected.
     */
    private function hasInjectablePropertyAttribute(DefinitionGraph $graph, ReflectionClass $class): bool
    {
        if (!$graph->propertyAttributesEnabled()) {
            return false;
        }

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            foreach ($current->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() === $current->getName()
                    && $this->propertyHasRegisteredAttribute($graph, $property)
                ) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param ReflectionClass<object> $class Declaring class used for relative types.
     * @param string $type Reflected dependency type.
     */
    private function normalizedDependencyType(ReflectionClass $class, string $type): ?string
    {
        if ($type === 'self') {
            return $class->getName();
        }
        if ($type === 'parent') {
            $parent = $class->getParentClass();

            return $parent instanceof ReflectionClass ? $parent->getName() : null;
        }

        return $type === 'static' ? null : $type;
    }

    /**
     * @param DefinitionGraph $graph Immutable build-time container state.
     * @param ReflectionProperty $property Property being inspected.
     */
    private function propertyHasRegisteredAttribute(DefinitionGraph $graph, ReflectionProperty $property): bool
    {
        return array_any($property->getAttributes(), fn($attribute) => $attribute->getName() === Inject::class
            || $graph->hasAttributeType($attribute->getName()));
    }

    /**
     * @param string $reason Human-readable cache report reason.
     * @return array{code: null, signature: null, reason: string}
     */
    private function skipped(string $reason): array
    {
        return ['code' => null, 'signature' => null, 'reason' => $reason];
    }
}
