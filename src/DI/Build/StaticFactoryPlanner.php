<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;

/**
 * @phpstan-import-type ServiceArgument from StaticRuntimePlanner
 * @psalm-import-type ServiceArgument from StaticRuntimePlanner
 * @phpstan-import-type PropertyPlan from StaticRuntimePlanner
 * @psalm-import-type PropertyPlan from StaticRuntimePlanner
 * @phpstan-import-type FactoryPlan from StaticRuntimePlanner
 * @psalm-import-type FactoryPlan from StaticRuntimePlanner
 * @internal
 */
final class StaticFactoryPlanner
{
    /**
     * Translate an exportable constructor or static factory into literal and service-slot
     * arguments.
     *
     * @return array{kind: 'factory', class: class-string, method: string|null, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>}
     */
    public function plan(DefinitionGraph $graph, string $id, FactoryDefinition $definition): array
    {
        $arguments = [];
        $dependencies = [];
        $seenDependencies = [];

        foreach ($definition->arguments as $argument) {
            if (!$argument instanceof ServiceReference) {
                $arguments[] = ['kind' => 'value', 'code' => var_export($argument, true)];

                continue;
            }

            $arguments[] = ['kind' => 'service', 'id' => $argument->id];
            if (!isset($seenDependencies[$argument->id])) {
                $seenDependencies[$argument->id] = true;
                $dependencies[] = $argument->id;
            }
        }

        return [
            'kind' => 'factory',
            'class' => $definition->class,
            'method' => $definition->method,
            'lifetime' => $graph->definitionMetaFor($id)['lifetime'],
            'arguments' => $arguments,
            'properties' => [],
            'dependencies' => $dependencies,
        ];
    }
}
