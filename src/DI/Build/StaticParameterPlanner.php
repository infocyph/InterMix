<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Internal\BoundedValueInspector;
use Infocyph\InterMix\DI\Resolver\ParameterResolver;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionIntersectionType;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/**
 * @phpstan-type ServiceArgument array{kind: 'service', id: string, bind?: class-string, nullable?: bool}|array{kind: 'value', code: string, bind?: class-string, nullable?: bool}
 * @internal
 */
final class StaticParameterPlanner
{
    /**
     * Plan ordered argument expressions and dependencies, returning a reason when runtime work is
     * required.
     *
     * @param ReflectionClass<object> $consumer
     * @param array<int|string, mixed> $supplied
     * @param array<string, ServiceArgument> $attributeArguments
     * @return array{arguments: list<ServiceArgument>, dependencies: list<string>}|string
     */
    public function callablePlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionFunctionAbstract $reflector,
        array $supplied = [],
        string $label = 'parameter',
        bool $applyParameterAttributes = false,
        array $attributeArguments = [],
    ): array|string {
        $parameters = $reflector->getParameters();
        $supplied = $this->normalizeSuppliedParameters($parameters, $supplied);
        $arguments = [];
        $dependencies = [];
        $seenDependencies = [];

        foreach ($parameters as $parameter) {
            if ($parameter->isVariadic()) {
                if ($supplied !== []) {
                    return "{$label} parameter '{$parameter->getName()}' has runtime variadic arguments";
                }

                continue;
            }

            $argument = $this->parameterPlan(
                $graph,
                $consumer,
                $parameter,
                $supplied,
                $label,
                $applyParameterAttributes,
                $attributeArguments,
            );
            if (is_string($argument)) {
                return $argument;
            }
            $argument = $this->autoBindArgument($graph, $consumer, $parameter, $argument);
            if ($argument['kind'] === 'service' && !isset($seenDependencies[$argument['id']])) {
                $seenDependencies[$argument['id']] = true;
                $dependencies[] = $argument['id'];
            }
            $arguments[] = $argument;
        }

        return ['arguments' => $arguments, 'dependencies' => $dependencies];
    }

    /**
     * Plan constructor arguments using explicit overrides or registered resources.
     *
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $supplied
     * @return array{arguments: list<ServiceArgument>, dependencies: list<string>}|string
     */
    public function constructorPlan(
        DefinitionGraph $graph,
        ReflectionClass $class,
        array $supplied = [],
    ): array|string {
        $constructor = $class->getConstructor();
        if ($constructor === null) {
            return ['arguments' => [], 'dependencies' => []];
        }

        return $this->callablePlan(
            $graph,
            $class,
            $constructor,
            $supplied !== []
                ? $supplied
                : $this->resourceParameters($graph, $class->getName(), 'constructor'),
            'constructor',
            false,
        );
    }

    /** @return array{kind: 'service', id: string}|string|null */
    private function attributeParameterPlan(
        DefinitionGraph $graph,
        ReflectionParameter $parameter,
        bool $applyParameterAttributes,
    ): array|string|null {
        if (!$applyParameterAttributes || !$graph->methodAttributesEnabled()) {
            return null;
        }

        return new StaticInjectPlanner()->parameterArgument($graph, $parameter);
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param ServiceArgument $argument
     * @return ServiceArgument
     */
    private function autoBindArgument(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        array $argument,
    ): array {
        $type = $parameter->getType();
        if (!$graph->autoBindEnabled() || !$type instanceof ReflectionNamedType || $type->isBuiltin()) {
            return $argument;
        }

        $class = $this->normalizedDependencyType($consumer, $type->getName());
        if ($class !== null && (class_exists($class) || interface_exists($class))
            && ParameterResolver::supportsAutoBinding($class)
        ) {
            $argument['bind'] = $class;
            $argument['nullable'] = $type->allowsNull();
        }

        return $argument;
    }

    /** @return array{kind: 'service', id: string}|null */
    private function namedDefinitionPlan(DefinitionGraph $graph, ReflectionParameter $parameter): ?array
    {
        $type = $parameter->getType();
        if (!$graph->hasDefinition($parameter->getName())
            || ($type !== null && (!$type instanceof ReflectionNamedType || !$type->isBuiltin()))
        ) {
            return null;
        }

        $definition = $graph->definitions()[$parameter->getName()];
        if ($type !== null && $definition instanceof ValueDefinition
            && !ParameterResolver::acceptsBuiltinValue($definition->value, $type->getName())
            && !($definition->value === null && $type->allowsNull())
        ) {
            return null;
        }

        return ['kind' => 'service', 'id' => $parameter->getName()];
    }

    /** @param ReflectionClass<object> $class */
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
     * @param array<int, ReflectionParameter> $parameters
     * @param array<int|string, mixed> $supplied
     * @return array<int|string, mixed>
     */
    private function normalizeSuppliedParameters(array $parameters, array $supplied): array
    {
        foreach ($parameters as $position => $parameter) {
            if ($parameter->isVariadic() || !array_key_exists($position, $supplied)) {
                continue;
            }

            if (!array_key_exists($parameter->getName(), $supplied)) {
                $supplied[$parameter->getName()] = $supplied[$position];
            }
            unset($supplied[$position]);
        }

        return $supplied;
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @param array<int|string, mixed> $supplied
     * @param array<string, ServiceArgument> $attributeArguments
     * @return ServiceArgument|string
     */
    private function parameterPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        array $supplied,
        string $label,
        bool $applyParameterAttributes,
        array $attributeArguments,
    ): array|string {
        $name = $parameter->getName();

        $suppliedPlan = $this->suppliedParameterPlan($parameter, $supplied, $label);
        if ($suppliedPlan !== null) {
            return $suppliedPlan;
        }

        if ($graph->hasContextualBinding($consumer->getName(), '
        if ($untypedDefinition !== null) {
            return $untypedDefinition;
        }

        $typePlan = $this->typeParameterPlan($graph, $consumer, $parameter, $label);
        if ($typePlan !== null) {
            return $typePlan;
        }
        if (isset($attributeArguments[$name])) {
            return $attributeArguments[$name];
        }

        $attributePlan = $this->attributeParameterPlan($graph, $parameter, $applyParameterAttributes);
        if ($attributePlan !== null) {
            return $attributePlan;
        }
        if ($parameter->isDefaultValueAvailable()) {
            return BoundedValueInspector::isScalarNullArray($parameter->getDefaultValue())
                ? ['kind' => 'value', 'code' => var_export($parameter->getDefaultValue(), true)]
                : "{$label} parameter '{$name}' has a non-exportable default";
        }
        if ($parameter->allowsNull()) {
            return ['kind' => 'value', 'code' => 'null'];
        }

        return "{$label} parameter '{$name}' cannot be represented statically";
    }

    /** @return array<int|string, mixed> */
    private function resourceParameters(DefinitionGraph $graph, string $class, string $scope): array
    {
        $resource = $graph->classResourcesFor($class)[$scope] ?? null;
        if (!is_array($resource)) {
            return [];
        }

        $parameters = $resource['params'] ?? [];

        return is_array($parameters) ? $parameters : [];
    }

    /**
     * @param array<int|string, mixed> $supplied
     * @return array{kind: 'value', code: string}|string|null
     */
    private function suppliedParameterPlan(
        ReflectionParameter $parameter,
        array $supplied,
        string $label,
    ): array|string|null {
        $name = $parameter->getName();
        if (!array_key_exists($name, $supplied)) {
            return null;
        }
        if (!BoundedValueInspector::isScalarNullArray($supplied[$name])) {
            return "{$label} parameter '{$name}' has a non-exportable supplied value";
        }

        return ['kind' => 'value', 'code' => var_export($supplied[$name], true)];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @return ServiceArgument|string
     */
    private function typedParameterPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        ReflectionNamedType $type,
        string $label,
    ): array|string {
        $dependency = $this->normalizedDependencyType($consumer, $type->getName());
        if ($dependency === null) {
            return "{$label} parameter '{$parameter->getName()}' has an unsupported relative type";
        }
        if ($graph->hasContextualBinding($consumer->getName(), $dependency)) {
            return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
        }
        if ($graph->hasDefinition($parameter->getName())) {
            $definition = $graph->definitions()[$parameter->getName()];
            if ($definition instanceof ValueDefinition
                && !($definition->value instanceof $dependency)
                && !($definition->value === null && $type->allowsNull())
                && !($graph->autoBindEnabled() && ParameterResolver::supportsAutoBinding(ReflectionResource::getClassReflection($dependency)->getName()))
            ) {
                return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
            }

            return ['kind' => 'service', 'id' => $parameter->getName()];
        }

        return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
    }

    /** @return ServiceArgument|string */
    private function typedServicePlan(
        DefinitionGraph $graph,
        string $consumer,
        string $dependency,
        string $label,
    ): array|string {
        if (!$graph->hasContextualBinding($consumer, $dependency)) {
            return [
                'kind' => 'service',
                'id' => $graph->hasDefinition($dependency)
                    ? $dependency
                    : ($graph->environmentConcrete($dependency) ?? $dependency),
            ];
        }

        $binding = $graph->contextualBinding($consumer, $dependency);
        if ($binding instanceof ServiceReference) {
            return ['kind' => 'service', 'id' => $binding->id];
        }
        if ($binding instanceof ValueDefinition) {
            return BoundedValueInspector::isScalarNullArray($binding->value)
                ? ['kind' => 'value', 'code' => var_export($binding->value, true)]
                : "{$label} dependency '$dependency' has a dynamic contextual value";
        }
        if (!is_string($binding)) {
            return "{$label} dependency '$dependency' has a dynamic contextual binding";
        }
        if (!class_exists($binding) && !interface_exists($binding)) {
            return "{$label} dependency '$dependency' has an invalid contextual class";
        }

        return [
            'kind' => 'service',
            'id' => $graph->environmentConcrete($binding) ?? $binding,
        ];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @return ServiceArgument|string|null
     */
    private function typeParameterPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        string $label,
    ): array|string|null {
        $type = $parameter->getType();
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            return new StaticCompoundTypePlanner()->plan(
                $graph,
                $consumer,
                $parameter,
                $type,
                $label,
            );
        }
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $this->typedParameterPlan($graph, $consumer, $parameter, $type, $label);
        }

        return null;
    }
}
 . $name)) {
            return $this->typedServicePlan($graph, $consumer->getName(), '
        if ($untypedDefinition !== null) {
            return $untypedDefinition;
        }

        $typePlan = $this->typeParameterPlan($graph, $consumer, $parameter, $label);
        if ($typePlan !== null) {
            return $typePlan;
        }
        if (isset($attributeArguments[$name])) {
            return $attributeArguments[$name];
        }

        $attributePlan = $this->attributeParameterPlan($graph, $parameter, $applyParameterAttributes);
        if ($attributePlan !== null) {
            return $attributePlan;
        }
        if ($parameter->isDefaultValueAvailable()) {
            return BoundedValueInspector::isScalarNullArray($parameter->getDefaultValue())
                ? ['kind' => 'value', 'code' => var_export($parameter->getDefaultValue(), true)]
                : "{$label} parameter '{$name}' has a non-exportable default";
        }
        if ($parameter->allowsNull()) {
            return ['kind' => 'value', 'code' => 'null'];
        }

        return "{$label} parameter '{$name}' cannot be represented statically";
    }

    /** @return array<int|string, mixed> */
    private function resourceParameters(DefinitionGraph $graph, string $class, string $scope): array
    {
        $resource = $graph->classResourcesFor($class)[$scope] ?? null;
        if (!is_array($resource)) {
            return [];
        }

        $parameters = $resource['params'] ?? [];

        return is_array($parameters) ? $parameters : [];
    }

    /**
     * @param array<int|string, mixed> $supplied
     * @return array{kind: 'value', code: string}|string|null
     */
    private function suppliedParameterPlan(
        ReflectionParameter $parameter,
        array $supplied,
        string $label,
    ): array|string|null {
        $name = $parameter->getName();
        if (!array_key_exists($name, $supplied)) {
            return null;
        }
        if (!BoundedValueInspector::isScalarNullArray($supplied[$name])) {
            return "{$label} parameter '{$name}' has a non-exportable supplied value";
        }

        return ['kind' => 'value', 'code' => var_export($supplied[$name], true)];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @return ServiceArgument|string
     */
    private function typedParameterPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        ReflectionNamedType $type,
        string $label,
    ): array|string {
        $dependency = $this->normalizedDependencyType($consumer, $type->getName());
        if ($dependency === null) {
            return "{$label} parameter '{$parameter->getName()}' has an unsupported relative type";
        }
        if ($graph->hasContextualBinding($consumer->getName(), $dependency)) {
            return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
        }
        if ($graph->hasDefinition($parameter->getName())) {
            $definition = $graph->definitions()[$parameter->getName()];
            if ($definition instanceof ValueDefinition
                && !($definition->value instanceof $dependency)
                && !($definition->value === null && $type->allowsNull())
                && !($graph->autoBindEnabled() && ParameterResolver::supportsAutoBinding(ReflectionResource::getClassReflection($dependency)->getName()))
            ) {
                return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
            }

            return ['kind' => 'service', 'id' => $parameter->getName()];
        }

        return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
    }

    /** @return ServiceArgument|string */
    private function typedServicePlan(
        DefinitionGraph $graph,
        string $consumer,
        string $dependency,
        string $label,
    ): array|string {
        if (!$graph->hasContextualBinding($consumer, $dependency)) {
            return [
                'kind' => 'service',
                'id' => $graph->environmentConcrete($dependency) ?? $dependency,
            ];
        }

        $binding = $graph->contextualBinding($consumer, $dependency);
        if ($binding instanceof ServiceReference) {
            return ['kind' => 'service', 'id' => $binding->id];
        }
        if ($binding instanceof ValueDefinition) {
            return BoundedValueInspector::isScalarNullArray($binding->value)
                ? ['kind' => 'value', 'code' => var_export($binding->value, true)]
                : "{$label} dependency '$dependency' has a dynamic contextual value";
        }
        if (!is_string($binding)) {
            return "{$label} dependency '$dependency' has a dynamic contextual binding";
        }
        if (!class_exists($binding) && !interface_exists($binding)) {
            return "{$label} dependency '$dependency' has an invalid contextual class";
        }

        return [
            'kind' => 'service',
            'id' => $graph->environmentConcrete($binding) ?? $binding,
        ];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @return ServiceArgument|string|null
     */
    private function typeParameterPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        string $label,
    ): array|string|null {
        $type = $parameter->getType();
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            return new StaticCompoundTypePlanner()->plan(
                $graph,
                $consumer,
                $parameter,
                $type,
                $label,
            );
        }
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $this->typedParameterPlan($graph, $consumer, $parameter, $type, $label);
        }

        return null;
    }
}
 . $name, $label);
        }

        $untypedDefinition = $this->namedDefinitionPlan($graph, $parameter);
        if ($untypedDefinition !== null) {
            return $untypedDefinition;
        }

        $typePlan = $this->typeParameterPlan($graph, $consumer, $parameter, $label);
        if ($typePlan !== null) {
            return $typePlan;
        }
        if (isset($attributeArguments[$name])) {
            return $attributeArguments[$name];
        }

        $attributePlan = $this->attributeParameterPlan($graph, $parameter, $applyParameterAttributes);
        if ($attributePlan !== null) {
            return $attributePlan;
        }
        if ($parameter->isDefaultValueAvailable()) {
            return BoundedValueInspector::isScalarNullArray($parameter->getDefaultValue())
                ? ['kind' => 'value', 'code' => var_export($parameter->getDefaultValue(), true)]
                : "{$label} parameter '{$name}' has a non-exportable default";
        }
        if ($parameter->allowsNull()) {
            return ['kind' => 'value', 'code' => 'null'];
        }

        return "{$label} parameter '{$name}' cannot be represented statically";
    }

    /** @return array<int|string, mixed> */
    private function resourceParameters(DefinitionGraph $graph, string $class, string $scope): array
    {
        $resource = $graph->classResourcesFor($class)[$scope] ?? null;
        if (!is_array($resource)) {
            return [];
        }

        $parameters = $resource['params'] ?? [];

        return is_array($parameters) ? $parameters : [];
    }

    /**
     * @param array<int|string, mixed> $supplied
     * @return array{kind: 'value', code: string}|string|null
     */
    private function suppliedParameterPlan(
        ReflectionParameter $parameter,
        array $supplied,
        string $label,
    ): array|string|null {
        $name = $parameter->getName();
        if (!array_key_exists($name, $supplied)) {
            return null;
        }
        if (!BoundedValueInspector::isScalarNullArray($supplied[$name])) {
            return "{$label} parameter '{$name}' has a non-exportable supplied value";
        }

        return ['kind' => 'value', 'code' => var_export($supplied[$name], true)];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @return ServiceArgument|string
     */
    private function typedParameterPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        ReflectionNamedType $type,
        string $label,
    ): array|string {
        $dependency = $this->normalizedDependencyType($consumer, $type->getName());
        if ($dependency === null) {
            return "{$label} parameter '{$parameter->getName()}' has an unsupported relative type";
        }
        if ($graph->hasContextualBinding($consumer->getName(), $dependency)) {
            return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
        }
        if ($graph->hasDefinition($parameter->getName())) {
            $definition = $graph->definitions()[$parameter->getName()];
            if ($definition instanceof ValueDefinition
                && !($definition->value instanceof $dependency)
                && !($definition->value === null && $type->allowsNull())
                && !($graph->autoBindEnabled() && ParameterResolver::supportsAutoBinding(ReflectionResource::getClassReflection($dependency)->getName()))
            ) {
                return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
            }

            return ['kind' => 'service', 'id' => $parameter->getName()];
        }

        return $this->typedServicePlan($graph, $consumer->getName(), $dependency, $label);
    }

    /** @return ServiceArgument|string */
    private function typedServicePlan(
        DefinitionGraph $graph,
        string $consumer,
        string $dependency,
        string $label,
    ): array|string {
        if (!$graph->hasContextualBinding($consumer, $dependency)) {
            return [
                'kind' => 'service',
                'id' => $graph->environmentConcrete($dependency) ?? $dependency,
            ];
        }

        $binding = $graph->contextualBinding($consumer, $dependency);
        if ($binding instanceof ServiceReference) {
            return ['kind' => 'service', 'id' => $binding->id];
        }
        if ($binding instanceof ValueDefinition) {
            return BoundedValueInspector::isScalarNullArray($binding->value)
                ? ['kind' => 'value', 'code' => var_export($binding->value, true)]
                : "{$label} dependency '$dependency' has a dynamic contextual value";
        }
        if (!is_string($binding)) {
            return "{$label} dependency '$dependency' has a dynamic contextual binding";
        }
        if (!class_exists($binding) && !interface_exists($binding)) {
            return "{$label} dependency '$dependency' has an invalid contextual class";
        }

        return [
            'kind' => 'service',
            'id' => $graph->environmentConcrete($binding) ?? $binding,
        ];
    }

    /**
     * @param ReflectionClass<object> $consumer
     * @return ServiceArgument|string|null
     */
    private function typeParameterPlan(
        DefinitionGraph $graph,
        ReflectionClass $consumer,
        ReflectionParameter $parameter,
        string $label,
    ): array|string|null {
        $type = $parameter->getType();
        if ($type instanceof ReflectionUnionType || $type instanceof ReflectionIntersectionType) {
            return new StaticCompoundTypePlanner()->plan(
                $graph,
                $consumer,
                $parameter,
                $type,
                $label,
            );
        }
        if ($type instanceof ReflectionNamedType && !$type->isBuiltin()) {
            return $this->typedParameterPlan($graph, $consumer, $parameter, $type, $label);
        }

        return null;
    }
}
