<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Internal\ReflectionResource;

/**
 * @phpstan-import-type ServiceArgument from StaticRuntimePlanner
 * @psalm-import-type ServiceArgument from StaticRuntimePlanner
 * @phpstan-import-type PropertyPlan from StaticRuntimePlanner
 * @psalm-import-type PropertyPlan from StaticRuntimePlanner
 * @phpstan-import-type MethodPlan from StaticRuntimePlanner
 * @psalm-import-type MethodPlan from StaticRuntimePlanner
 * @phpstan-import-type InvocationPlan from StaticRuntimePlanner
 * @psalm-import-type InvocationPlan from StaticRuntimePlanner
 * @internal
 */
final class StaticInvocationPlanner
{
    /**
     * Plan a callable definition's construction and invocation, retaining unsupported reasons.
     *
     * @return array{kind: 'invocation', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan, dependencies: list<string>}|string
     * @throws \ReflectionException
     */
    public function plan(DefinitionGraph $graph, string $id, string $className, string $methodName): array|string
    {
        if (!class_exists($className)) {
            return 'invocation class does not exist';
        }

        $class = ReflectionResource::getClassReflection($className);
        if (!$class->isInstantiable()) {
            return 'invocation class is not instantiable';
        }

        $dynamicReason = new StaticFeatureClassifier()->dynamicReason($graph, $class);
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
}
