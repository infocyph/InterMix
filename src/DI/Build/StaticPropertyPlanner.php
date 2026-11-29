<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Internal\BoundedValueInspector;
use ReflectionClass;
use ReflectionNamedType;
use ReflectionProperty;

/**
 * @phpstan-import-type ServiceArgument from StaticRuntimePlanner
 * @psalm-import-type ServiceArgument from StaticRuntimePlanner
 * @phpstan-import-type PropertyPlan from StaticRuntimePlanner
 * @psalm-import-type PropertyPlan from StaticRuntimePlanner
 * @internal
 */
final class StaticPropertyPlanner
{
    /**
     * Plan property assignments and runtime attribute islands, retaining unsupported reasons.
     *
     * @param ReflectionClass<object> $class
     * @param array<string, mixed> $supplied
     * @return array{properties: list<PropertyPlan>, dependencies: list<string>}
     */
    public function plan(
        DefinitionGraph $graph,
        ReflectionClass $class,
        array $supplied = [],
    ): array {
        $properties = [];
        $dependencies = [];
        $seenDependencies = [];

        for ($current = $class; $current instanceof ReflectionClass; $current = $current->getParentClass()) {
            $registered = $supplied + $this->registeredProperties($graph, $current->getName());

            foreach ($current->getProperties() as $property) {
                if ($property->getDeclaringClass()->getName() !== $current->getName()) {
                    continue;
                }

                $plan = $this->propertyPlan($graph, $property, $registered);
                if ($plan === null) {
                    continue;
                }

                $properties[] = $plan;
                $this->appendDependency($plan, $dependencies, $seenDependencies);
            }
        }

        return ['properties' => $properties, 'dependencies' => $dependencies];
    }

    /**
     * @param array{declaring: class-string, property: string, static: bool, argument: ServiceArgument|null, runtime?: 'attribute'|'assign'} $plan
     * @param list<string> $dependencies
     * @param array<string, true> $seenDependencies
     */
    private function appendDependency(array $plan, array &$dependencies, array &$seenDependencies): void
    {
        $argument = $plan['argument'];
        if (!is_array($argument)
            || $argument['kind'] !== 'service'
            || isset($seenDependencies[$argument['id']])
        ) {
            return;
        }

        $seenDependencies[$argument['id']] = true;
        $dependencies[] = $argument['id'];
    }

    private function hasRuntimeAttribute(DefinitionGraph $graph, ReflectionProperty $property): bool
    {
        return array_any(
            $property->getAttributes(),
            static fn($attribute): bool => $attribute->getName() !== Inject::class
                && $graph->hasAttributeType($attribute->getName()),
        );
    }

    /**
     * Resolve the statically representable target shared by environment discovery and planning.
     */
    public static function attributeTarget(ReflectionProperty $property): ?string
    {
        $inject = $property->getAttributes(Inject::class)[0] ?? null;
        if ($inject === null) {
            return null;
        }

        if ($inject->getArguments() === []) {
            $type = $property->getType();

            return $type instanceof ReflectionNamedType && !$type->isBuiltin()
                ? self::normalizeRelativeType($property, $type->getName())
                : null;
        }

        $target = $inject->newInstance()->getParameterData('type');

        return is_string($target) && $target !== '' && !function_exists($target) ? $target : null;
    }

    private static function normalizeRelativeType(ReflectionProperty $property, string $type): string
    {
        if ($type === 'self') {
            return $property->getDeclaringClass()->getName();
        }
        if ($type === 'parent') {
            $parent = $property->getDeclaringClass()->getParentClass();

            return $parent instanceof ReflectionClass ? $parent->getName() : $type;
        }

        return $type;
    }

    /**
     * @param array<string, mixed> $registered
     * @return array{declaring: class-string, property: string, static: bool, argument: ServiceArgument|null, runtime?: 'attribute'|'assign'}|null
     */
    private function propertyPlan(
        DefinitionGraph $graph,
        ReflectionProperty $property,
        array $registered,
    ): ?array {
        $name = $property->getName();
        if (array_key_exists($name, $registered)) {
            $argument = BoundedValueInspector::isScalarNullArray($registered[$name])
                ? ['kind' => 'value', 'code' => var_export($registered[$name], true)]
                : 'non-exportable registered property';
        } elseif (!$graph->propertyAttributesEnabled()) {
            return null;
        } elseif ($property->getAttributes(Inject::class) !== []) {
            $target = self::attributeTarget($property);
            if ($target === null) {
                return $this->runtimePropertyPlan($property);
            }
            $argument = $this->serviceArgument($graph, $target);
        } else {
            return $this->hasRuntimeAttribute($graph, $property)
                ? $this->runtimePropertyPlan($property)
                : null;
        }

        return match (true) {
            is_string($argument) => $this->runtimePropertyPlan($property),
            $argument === null => null,
            default => [
                'declaring' => $property->getDeclaringClass()->getName(),
                'property' => $name,
                'static' => $property->isStatic(),
                'argument' => $argument,
                ...(!$property->isPublic() || $property->isReadOnly() ? ['runtime' => 'assign'] : []),
            ],
        };
    }

    /** @return array<string, mixed> */
    private function registeredProperties(DefinitionGraph $graph, string $class): array
    {
        $raw = $graph->classResourcesFor($class)['property'] ?? [];
        if (!is_array($raw)) {
            return [];
        }

        $properties = [];
        foreach ($raw as $name => $value) {
            if (is_string($name)) {
                $properties[$name] = $value;
            }
        }

        return $properties;
    }

    /** @return array{declaring: class-string, property: string, static: bool, argument: ServiceArgument|null, runtime?: 'attribute'|'assign'} */
    private function runtimePropertyPlan(ReflectionProperty $property): array
    {
        return [
            'declaring' => $property->getDeclaringClass()->getName(),
            'property' => $property->getName(),
            'static' => $property->isStatic(),
            'argument' => null,
            'runtime' => 'attribute',
        ];
    }

    /** @return array{kind: 'service', id: string}|string */
    private function serviceArgument(DefinitionGraph $graph, string $target): array|string
    {
        if ($graph->hasDefinition($target)) {
            return ['kind' => 'service', 'id' => $target];
        }

        $environment = $graph->environmentConcrete($target);
        if ($environment !== null) {
            return ['kind' => 'service', 'id' => $environment];
        }
        if (class_exists($target)) {
            return ['kind' => 'service', 'id' => $target];
        }

        return "property injection target '$target' is not statically resolvable";
    }
}
