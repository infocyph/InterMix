<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Closure;
use Infocyph\InterMix\DI\Support\AliasDefinition;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\InputDefinition;
use Infocyph\InterMix\DI\Support\RuntimeFactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference as ContextualServiceReference;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use ReflectionClass;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * @phpstan-type ServiceReference array{kind: 'service', id: string}
 * @phpstan-type DefinitionClass array{known: bool, class: class-string|null}
 * @internal
 */
final class StaticCompoundTypePlanner
{
    /**
     * Select a provably compatible contextual, declared or autowired dependency for compound types.
     *
     * @param ReflectionClass<object> $consumer
     * @return ServiceReference|string|null
     */
    public function plan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        ReflectionUnionType|ReflectionIntersectionType $type,
        string $label,
    ): array|string|null {
        $groups = $this->typeGroups($type);
        $declaring = $parameter->getDeclaringClass() ?? $consumer;
        $contextual = $this->contextualPlan($graph, $declaring, $groups, $label, $consumer->getName());
        if ($contextual !== null) {
            return $contextual;
        }

        $namedDefinition = $this->definitionPlan(
            $graph,
            $declaring,
            $groups,
            $parameter->getName(),
            $label,
        );
        if ($namedDefinition !== null) {
            return $namedDefinition;
        }

        foreach (array_merge(...$groups) as $named) {
            if ($named->isBuiltin()) {
                continue;
            }
            $dependency = $this->normalizeType($declaring, $named->getName());
            if ($dependency === null || !$graph->hasDefinition($dependency)) {
                continue;
            }

            $definition = $this->definitionPlan($graph, $declaring, $groups, $dependency, $label);
            if ($definition !== null) {
                return $definition;
            }
        }

        return $this->autowirePlan($graph, $declaring, $groups);
    }

    /**
     * @param array<string, true> $seen
     * @return DefinitionClass
     */
    private function aliasDefinitionClass(
        DefinitionGraph $graph,
        AliasDefinition $definition,
        array $seen,
    ): array {
        if ($graph->hasDefinition($definition->target)) {
            return $this->definitionClass($graph, $definition->target, $seen);
        }
        if (class_exists($definition->target)) {
            return ['known' => true, 'class' => $definition->target];
        }

        return ['known' => false, 'class' => null];
    }

    /**
     * @param array<int|string, mixed> $definition
     * @return DefinitionClass
     */
    private function arrayDefinitionClass(array $definition): array
    {
        $class = $definition[0] ?? null;
        $method = $definition[1] ?? null;
        if (is_string($class) && class_exists($class) && !is_string($method)) {
            return ['known' => true, 'class' => $class];
        }

        return is_string($method)
            ? ['known' => false, 'class' => null]
            : ['known' => true, 'class' => null];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param list<list<ReflectionNamedType>> $groups
     * @return ServiceReference|null
     */
    private function autowirePlan(DefinitionGraph $graph, ReflectionClass $consumer, array $groups): ?array
    {
        foreach ($groups as $group) {
            foreach ($group as $named) {
                $dependency = $this->normalizeType($consumer, $named->getName());
                if ($dependency === null || $named->isBuiltin()) {
                    continue;
                }

                $concrete = $graph->environmentConcrete($dependency) ?? $dependency;
                if (!class_exists($concrete) || !$this->classSatisfiesGroup($consumer, $concrete, $group)) {
                    continue;
                }

                return ['kind' => 'service', 'id' => $concrete];
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $seen
     * @return DefinitionClass
     */
    private function classFromDefinition(DefinitionGraph $graph, mixed $definition, array $seen): array
    {
        return match (true) {
            $definition instanceof AliasDefinition => $this->aliasDefinitionClass($graph, $definition, $seen),
            $definition instanceof FactoryDefinition,
            $definition instanceof RuntimeFactoryDefinition,
            $definition instanceof Closure => ['known' => false, 'class' => null],
            $definition instanceof ValueDefinition => ['known' => true, 'class' => is_object($definition->value) ? $definition->value::class : null],
            is_string($definition) => $this->stringDefinitionClass($graph, $definition, $seen),
            is_array($definition) => $this->arrayDefinitionClass($definition),
            is_object($definition) => ['known' => true, 'class' => $definition::class],
            default => ['known' => true, 'class' => null],
        };
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param class-string $class
     * @param list<list<ReflectionNamedType>> $groups
     */
    private function classSatisfiesAnyGroup(ReflectionClass $consumer, string $class, array $groups): bool
    {
        return array_any(
            $groups,
            fn(array $group): bool => $this->classSatisfiesGroup($consumer, $class, $group),
        );
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param class-string $class
     * @param list<ReflectionNamedType> $group
     */
    private function classSatisfiesGroup(ReflectionClass $consumer, string $class, array $group): bool
    {
        foreach ($group as $named) {
            if ($named->isBuiltin()) {
                return false;
            }
            $required = $this->normalizeType($consumer, $named->getName());
            if ($required === null
                || (!class_exists($required) && !interface_exists($required))
                || !is_a($class, $required, true)
            ) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param list<list<ReflectionNamedType>> $groups
     * @return ServiceReference|string|null
     */
    private function contextualBindingPlan(DefinitionGraph $graph, ReflectionClass $consumer, array $groups, string $dependency, string $label, string $consumerId): array|string|null
    {
        $binding = $graph->contextualBinding($consumerId, $dependency);
        if ($binding instanceof ContextualServiceReference) {
            $binding = $binding->id;
        }
        if (!is_string($binding)) {
            return "{$label} dependency '$dependency' has a dynamic contextual binding";
        }
        $candidate = $this->contextualCandidate($graph, $binding);
        if (is_string($candidate)) {
            return $candidate;
        }

        return $candidate !== null && $this->classSatisfiesAnyGroup($consumer, $candidate['class'], $groups)
            ? ['kind' => 'service', 'id' => $candidate['id']]
            : null;
    }

    /** @return array{id: string, class: class-string}|string|null */
    private function contextualCandidate(DefinitionGraph $graph, string $binding): array|string|null
    {
        if ($graph->hasDefinition($binding)) {
            $resolved = $this->definitionClass($graph, $binding);
            if (!$resolved['known']) {
                return "contextual service '$binding' has an unknown runtime type";
            }

            return $resolved['class'] === null
                ? null
                : ['id' => $binding, 'class' => $resolved['class']];
        }
        if (!class_exists($binding) && !interface_exists($binding)) {
            return null;
        }

        $concrete = $graph->environmentConcrete($binding) ?? $binding;
        if (!class_exists($concrete)) {
            return "contextual type '$binding' does not resolve to an instantiable class";
        }

        return ['id' => $concrete, 'class' => $concrete];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param list<list<ReflectionNamedType>> $groups
     * @return ServiceReference|string|null
     */
    private function contextualPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        array $groups,
        string $label,
        string $consumerId,
    ): array|string|null {
        foreach (array_merge(...$groups) as $named) {
            $dependency = $this->normalizeType($consumer, $named->getName());
            if ($named->isBuiltin() || $dependency === null || !$graph->hasContextualBinding($consumerId, $dependency)) {
                continue;
            }

            $plan = $this->contextualBindingPlan($graph, $consumer, $groups, $dependency, $label, $consumerId);
            if ($plan !== null) {
                return $plan;
            }
        }

        return null;
    }

    /**
     * @param array<string, true> $seen
     * @return DefinitionClass
     */
    private function definitionClass(DefinitionGraph $graph, string $id, array $seen = []): array
    {
        if (isset($seen[$id])) {
            return ['known' => false, 'class' => null];
        }
        $seen[$id] = true;
        $definition = $graph->definitions()[$id] ?? null;
        if ($definition instanceof AutowireDefinition) {
            return ['known' => true, 'class' => $graph->environmentConcrete($id) ?? $definition->class];
        }
        if ($definition instanceof InputDefinition) {
            return class_exists($id) || interface_exists($id)
                ? ['known' => true, 'class' => $id]
                : ['known' => false, 'class' => null];
        }

        return $this->classFromDefinition($graph, $definition, $seen);
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param list<list<ReflectionNamedType>> $groups
     * @return ServiceReference|string|null
     */
    private function definitionPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        array $groups,
        string $id,
        string $label,
    ): array|string|null {
        if (!$graph->hasDefinition($id)) {
            return null;
        }

        $resolved = $this->definitionClass($graph, $id);
        if (!$resolved['known']) {
            return "{$label} definition '$id' has an unknown runtime type";
        }
        if ($resolved['class'] === null
            || !$this->classSatisfiesAnyGroup($consumer, $resolved['class'], $groups)
        ) {
            return null;
        }

        return ['kind' => 'service', 'id' => $id];
    }

    /** @return list<ReflectionNamedType> */
    private function namedIntersectionMembers(ReflectionIntersectionType $type): array
    {
        /** @var list<ReflectionNamedType> $members */
        $members = $type->getTypes();

        return $members;
    }

    /** @param ReflectionClass<object> $consumer */
    private function normalizeType(ReflectionClass $consumer, string $type): ?string
    {
        if ($type === 'self') {
            return $consumer->getName();
        }
        if ($type === 'parent') {
            $parent = $consumer->getParentClass();

            return $parent instanceof ReflectionClass ? $parent->getName() : null;
        }

        return $type === 'static' ? null : $type;
    }

    /**
     * @param array<string, true> $seen
     * @return DefinitionClass
     */
    private function stringDefinitionClass(DefinitionGraph $graph, string $definition, array $seen): array
    {
        if (class_exists($definition)) {
            return ['known' => true, 'class' => $definition];
        }
        if ($graph->hasDefinition($definition)) {
            return $this->definitionClass($graph, $definition, $seen);
        }

        return ['known' => true, 'class' => null];
    }

    /** @return list<list<ReflectionNamedType>> */
    private function typeGroups(ReflectionUnionType|ReflectionIntersectionType $type): array
    {
        if ($type instanceof ReflectionIntersectionType) {
            return [$this->namedIntersectionMembers($type)];
        }

        $groups = [];
        foreach ($type->getTypes() as $candidate) {
            $groups[] = $candidate instanceof ReflectionNamedType
                ? [$candidate]
                : $this->namedIntersectionMembers($candidate);
        }

        return $groups;
    }
}
