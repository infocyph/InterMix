<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\BoundedValueInspector;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\AliasDefinition;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\InputDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use Infocyph\InterMix\Internal\ReflectionResource;
use Psr\Container\ContainerInterface;
use ReflectionClass;

/**
 * @phpstan-type ServiceArgument array{kind: 'service', id: string, bind?: class-string, nullable?: bool}|array{kind: 'value', code: string, bind?: class-string, nullable?: bool}
 * @psalm-type ServiceArgument = array{kind: 'service', id: string, bind?: class-string, nullable?: bool}|array{kind: 'value', code: string, bind?: class-string, nullable?: bool}
 * @phpstan-type PropertyPlan array{declaring: class-string, property: string, static: bool, argument: ServiceArgument|null, runtime?: 'attribute'|'assign'}
 * @psalm-type PropertyPlan = array{declaring: class-string, property: string, static: bool, argument: ServiceArgument|null, runtime?: 'attribute'|'assign'}
 * @phpstan-type MethodPlan array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool}
 * @psalm-type MethodPlan = array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool}
 * @phpstan-type AliasPlan array{kind: 'alias', target: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
 * @psalm-type AliasPlan = array{kind: 'alias', target: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
 * @phpstan-type ClassPlan array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>}
 * @psalm-type ClassPlan = array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>}
 * @phpstan-type FactoryPlan array{kind: 'factory', class: class-string, method: string|null, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
 * @psalm-type FactoryPlan = array{kind: 'factory', class: class-string, method: string|null, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
 * @phpstan-type InvocationPlan array{kind: 'invocation', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan, dependencies: list<string>}
 * @psalm-type InvocationPlan = array{kind: 'invocation', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan, dependencies: list<string>}
 * @phpstan-type ValuePlan array{kind: 'value', code: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
 * @psalm-type ValuePlan = array{kind: 'value', code: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
 * @phpstan-type InputPlan array{kind: 'input', lifetime: LifetimeEnum::Scoped, arguments: array{}, properties: array{}, dependencies: array{}}
 * @psalm-type InputPlan = array{kind: 'input', lifetime: LifetimeEnum::Scoped, arguments: array{}, properties: array{}, dependencies: array{}}
 * @phpstan-type ServicePlan AliasPlan|ClassPlan|FactoryPlan|InvocationPlan|ValuePlan|InputPlan
 * @psalm-type ServicePlan = AliasPlan|ClassPlan|FactoryPlan|InvocationPlan|ValuePlan|InputPlan
 * @internal
 */
final class StaticRuntimePlanner
{
    /**
     * Expand explicit plans with reachable implicit classes before final availability and cycle
     * pruning.
     *
     * @return array<int|string, ServicePlan>
     * @throws \ReflectionException
     */
    public function dependencyPlans(DefinitionGraph $graph): array
    {
        [$plans, $skipped] = $this->buildPlans($graph);

        return $this->expandImplicitClasses($graph, $plans, $skipped);
    }

    /**
     * Build native plans, remove unavailable or cyclic dependencies and retain skip reasons for
     * fallback validation.
     *
     * @return array{plans: array<int|string, ServicePlan>, skipped: array<int|string, string>}
     * @throws \ReflectionException
     */
    public function plan(DefinitionGraph $graph): array
    {
        [$plans, $skipped] = $this->buildPlans($graph);
        $plans = $this->expandImplicitClasses($graph, $plans, $skipped);
        $plans = $this->pruneDependencies($plans, $skipped);
        ksort($plans, SORT_STRING);

        return ['plans' => $plans, 'skipped' => $skipped];
    }

    /**
     * @return array{array<int|string, ServicePlan>, array<int|string, string>}
     * @throws \ReflectionException
     */
    private function buildPlans(DefinitionGraph $graph): array
    {
        $plans = [];
        $skipped = [];
        $definitions = $graph->definitions();
        $aliasTargets = DefinitionGraph::aliasTargets($definitions);
        ksort($definitions, SORT_STRING);

        foreach ($definitions as $rawId => $definition) {
            $id = (string) $rawId;
            if ($definition instanceof AliasDefinition && $aliasTargets[$id] === false) {
                $skipped[$id] = 'alias graph contains a cycle';

                continue;
            }

            $plan = is_string($target = $aliasTargets[$id] ?? null)
                ? $this->planAlias($graph, $target)
                : $this->planDefinition($graph, $id, $definition);
            if (is_string($plan)) {
                $skipped[$id] = $plan;

                continue;
            }
            $plans[$id] = $plan;
        }

        return [$plans, $skipped];
    }

    /**
     * @param array<int|string, mixed> $definition
     * @return class-string|null
     */
    private function callableArrayClass(array $definition): ?string
    {
        $class = $definition[0] ?? null;

        return is_string($class) && class_exists($class) ? $class : null;
    }

    /**
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $constructorParameters
     * @param array<string, mixed> $propertyParameters
     * @return array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>}|string
     * @throws \ReflectionException
     */
    private function classPlan(
        DefinitionGraph $graph,
        string $id,
        ReflectionClass $class,
        array $constructorParameters = [],
        array $propertyParameters = [],
    ): array|string {
        if (!$class->isInstantiable()) {
            return 'class definition is not instantiable';
        }
        if (!$graph->injectionEnabled()) {
            return $this->genericClassPlan($graph, $id, $class);
        }

        $dynamicReason = $this->dynamicReason($graph, $class);
        if ($dynamicReason !== null) {
            return $dynamicReason;
        }

        $constructor = new StaticParameterPlanner()->constructorPlan(
            $graph,
            $class,
            $constructorParameters,
        );
        if (is_string($constructor)) {
            return $constructor;
        }
        $property = new StaticPropertyPlanner()->plan($graph, $class, $propertyParameters);
        $postMethod = new StaticMethodPlanner()->plan($graph, $class);
        $methodDependencies = is_array($postMethod) ? $postMethod['dependencies'] : [];

        return [
            'kind' => 'class',
            'class' => $class->getName(),
            'lifetime' => $graph->definitionMetaFor($id)['lifetime'],
            'arguments' => $constructor['arguments'],
            'properties' => $property['properties'],
            'postMethod' => $postMethod,
            'dependencies' => array_values(array_unique([
                ...$constructor['dependencies'],
                ...$property['dependencies'],
                ...$methodDependencies,
            ])),
        ];
    }

    /**
     * Explain class features requiring runtime resolution, or return null when native planning is
     * permitted.
     *
     * @param ReflectionClass<object> $class
     */
    private function dynamicReason(DefinitionGraph $graph, ReflectionClass $class): ?string
    {
        if (!$graph->injectionEnabled()) {
            return 'injection-off class requires generic runtime';
        }

        return array_diff_key(
            $graph->classResourcesFor($class->getName()),
            ['constructor' => true, 'method' => true, 'property' => true],
        ) !== [] ? 'class has registered runtime resources' : null;
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, string> $skipped
     * @return array<int|string, ServicePlan>
     * @throws \ReflectionException
     */
    private function expandImplicitClasses(
        DefinitionGraph $graph,
        array $plans,
        array &$skipped,
    ): array {
        $pending = [];
        foreach ($plans as $plan) {
            array_push($pending, ...$plan['dependencies']);
        }
        while (($dependency = array_pop($pending)) !== null) {
            if ($this->isKnownDependency($graph, $plans, $skipped, $dependency)) {
                continue;
            }
            $implicit = $this->implicitDependencyPlan($graph, $dependency);
            if (is_string($implicit)) {
                $skipped[$dependency] = $implicit;

                continue;
            }
            $plans[$dependency] = $implicit;
            array_push($pending, ...$implicit['dependencies']);
        }

        return $plans;
    }

    /**
     * Translate an exportable constructor or static factory into literal and service-slot
     * arguments.
     *
     * @return array{kind: 'factory', class: class-string, method: string|null, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
     */
    private function factoryPlan(DefinitionGraph $graph, string $id, FactoryDefinition $definition): array
    {
        $arguments = [];
        $dependencies = [];

        foreach ($definition->arguments as $argument) {
            if (!$argument instanceof ServiceReference) {
                $arguments[] = ['kind' => 'value', 'code' => var_export($argument, true)];

                continue;
            }

            $arguments[] = ['kind' => 'service', 'id' => $argument->id];
            $dependencies[$argument->id] = $argument->id;
        }

        return [
            'kind' => 'factory',
            'class' => $definition->class,
            'method' => $definition->method,
            'lifetime' => $graph->definitionMetaFor($id)['lifetime'],
            'arguments' => $arguments,
            'properties' => [],
            'dependencies' => array_values($dependencies),
        ];
    }

    /**
     * @param ReflectionClass<object> $class
     * @return array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>}|string
     */
    private function genericClassPlan(
        DefinitionGraph $graph,
        string $id,
        ReflectionClass $class,
    ): array|string {
        if ($graph->classResourcesFor($class->getName()) !== []) {
            return 'injection-off class has registered generic resources';
        }
        if ($graph->defaultMethod() !== null) {
            return 'injection-off class has a configured default method';
        }

        if (($class->getConstructor()?->getNumberOfRequiredParameters() ?? 0) > 0) {
            return 'injection-off class requires constructor parameters';
        }

        return [
            'kind' => 'class',
            'class' => $class->getName(),
            'lifetime' => $graph->definitionMetaFor($id)['lifetime'],
            'arguments' => [],
            'properties' => [],
            'postMethod' => null,
            'dependencies' => [],
        ];
    }

    /**
     * @return array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>}|string
     * @throws \ReflectionException
     */
    private function implicitDependencyPlan(DefinitionGraph $graph, string $dependency): array|string
    {
        if (!class_exists($dependency)) {
            return 'implicit dependency is not an autowireable class';
        }

        return $this->classPlan(
            $graph,
            $dependency,
            ReflectionResource::getClassReflection($dependency),
        );
    }

    /**
     * Plan a callable definition's construction and invocation, retaining unsupported reasons.
     *
     * @param ReflectionClass<object> $class
     * @return array{kind: 'invocation', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan, dependencies: list<string>}|string
     * @throws \ReflectionException
     */
    private function invocationPlan(DefinitionGraph $graph, string $id, ReflectionClass $class, string $methodName): array|string
    {
        if (!$class->isInstantiable()) {
            return 'invocation class is not instantiable';
        }

        $dynamicReason = $this->dynamicReason($graph, $class);
        if ($dynamicReason !== null) {
            return $dynamicReason;
        }

        $constructor = new StaticParameterPlanner()->constructorPlan($graph, $class);
        if (is_string($constructor)) {
            return $constructor;
        }
        $property = new StaticPropertyPlanner()->plan($graph, $class);
        $invocation = new StaticMethodPlanner()->explicitPlan($graph, $class, $methodName);
        if (is_string($invocation)) {
            return $invocation;
        }

        return [
            'kind' => 'invocation',
            'class' => $class->getName(),
            'lifetime' => $graph->definitionMetaFor($id)['lifetime'],
            'arguments' => $constructor['arguments'],
            'properties' => $property['properties'],
            'invocation' => $invocation,
            'dependencies' => array_values(array_unique([
                ...$constructor['dependencies'],
                ...$property['dependencies'],
                ...$invocation['dependencies'],
            ])),
        ];
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, string> $skipped
     */
    private function isKnownDependency(
        DefinitionGraph $graph,
        array $plans,
        array $skipped,
        string $dependency,
    ): bool {
        return isset($plans[$dependency])
            || isset($skipped[$dependency])
            || $graph->hasDefinition($dependency);
    }

    /** @return array{kind: 'alias', target: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>} */
    private function planAlias(DefinitionGraph $graph, string $target): array
    {
        return [
            'kind' => 'alias',
            'target' => $target,
            'lifetime' => $graph->definitionMetaFor($target)['lifetime'],
            'arguments' => [],
            'properties' => [],
            'dependencies' => [$target],
        ];
    }

    /**
     * @param array<int|string, mixed> $definition
     * @param class-string $className
     * @return array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>}|InvocationPlan|string
     * @throws \ReflectionException
     */
    private function planArrayDefinition(DefinitionGraph $graph, string $id, array $definition, string $className): array|string
    {
        $class = ReflectionResource::getClassReflection($className);
        $methodName = $definition[1] ?? null;

        return is_string($methodName)
            ? $this->invocationPlan($graph, $id, $class, $methodName)
            : $this->classPlan($graph, $id, $class);
    }

    /**
     * @return ClassPlan|FactoryPlan|InvocationPlan|ValuePlan|InputPlan|string
     * @throws \ReflectionException
     */
    private function planDefinition(DefinitionGraph $graph, string $id, mixed $definition): array|string
    {
        if ($graph->requiresDynamicService($id)) {
            return 'service requires the dynamic runtime';
        }

        if ($definition instanceof InputDefinition) {
            return [
                'kind' => 'input',
                'lifetime' => LifetimeEnum::Scoped,
                'arguments' => [],
                'properties' => [],
                'dependencies' => [],
            ];
        }
        if ($definition instanceof AutowireDefinition) {
            return $this->classPlan(
                $graph,
                $id,
                ReflectionResource::getClassReflection($graph->environmentConcrete($id) ?? $definition->class),
                $definition->arguments,
                $definition->properties,
            );
        }
        if ($definition instanceof FactoryDefinition) {
            return $this->factoryPlan($graph, $id, $definition);
        }
        if ($definition instanceof ValueDefinition) {
            return $this->valuePlan($graph, $id, $definition->value, true)
                ?? 'literal value requires the frozen dynamic fallback';
        }
        if (is_array($definition) && ($className = $this->callableArrayClass($definition)) !== null) {
            return $this->planArrayDefinition($graph, $id, $definition, $className);
        }

        $valuePlan = $this->valuePlan($graph, $id, $definition);
        if ($valuePlan !== null) {
            return $valuePlan;
        }
        if (!is_string($definition) || !class_exists($definition)) {
            return 'definition requires the dynamic runtime';
        }

        return $this->classPlan(
            $graph,
            $id,
            ReflectionResource::getClassReflection($definition),
        );
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, string> $skipped
     * @return array<int|string, ServicePlan>
     */
    private function pruneDependencies(array $plans, array &$skipped): array
    {
        $dependents = DefinitionGraph::dependents($plans);
        $missing = array_keys(array_diff_key($dependents, $plans));
        $unavailable = DefinitionGraph::dependentCauses($missing, $dependents);
        foreach (array_intersect_key($unavailable, $plans) as $id => $dependency) {
            $skipped[$id] = "dependency '{$dependency}' is not statically compiled";
            unset($plans[$id]);
        }

        $remaining = array_map(static fn(array $plan): int => count($plan['dependencies']), $plans);
        $ready = array_keys(array_filter($remaining, static fn(int $count): bool => $count === 0));
        while (($id = array_pop($ready)) !== null) {
            unset($remaining[$id]);
            foreach ($dependents[$id] ?? [] as $dependent) {
                if (isset($remaining[$dependent]) && --$remaining[$dependent] === 0) {
                    $ready[] = $dependent;
                }
            }
        }
        foreach ($remaining as $id => $_) {
            $skipped[$id] = 'static dependency graph contains or depends on a cycle';
            unset($plans[$id]);
        }

        return $plans;
    }

    /** @return array{kind: 'value', code: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}|null */
    private function valuePlan(
        DefinitionGraph $graph,
        string $id,
        mixed $definition,
        bool $literal = false,
    ): ?array {
        if (($id === ContainerInterface::class || $id === RuntimeContainerInterface::class)
            && $definition instanceof Container
        ) {
            return [
                'kind' => 'value',
                'code' => '$this',
                'lifetime' => LifetimeEnum::Singleton,
                'arguments' => [],
                'properties' => [],
                'dependencies' => [],
            ];
        }
        if (!BoundedValueInspector::isScalarNullArray($definition)
            || (!$literal && is_array($definition) && $this->callableArrayClass($definition) !== null)
        ) {
            return null;
        }
        if (!$literal && is_string($definition) && class_exists($definition)) {
            return null;
        }

        return [
            'kind' => 'value',
            'code' => var_export($definition, true),
            'lifetime' => $graph->definitionMetaFor($id)['lifetime'],
            'arguments' => [],
            'properties' => [],
            'dependencies' => [],
        ];
    }
}
