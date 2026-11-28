<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

/**
 * @phpstan-import-type ServiceArgument from StaticRuntimePlanner
 * @psalm-import-type ServiceArgument from StaticRuntimePlanner
 * @phpstan-import-type PropertyPlan from StaticRuntimePlanner
 * @psalm-import-type PropertyPlan from StaticRuntimePlanner
 * @phpstan-import-type MethodPlan from StaticRuntimePlanner
 * @psalm-import-type MethodPlan from StaticRuntimePlanner
 * @phpstan-import-type AliasPlan from StaticRuntimePlanner
 * @psalm-import-type AliasPlan from StaticRuntimePlanner
 * @phpstan-import-type ClassPlan from StaticRuntimePlanner
 * @psalm-import-type ClassPlan from StaticRuntimePlanner
 * @phpstan-import-type FactoryPlan from StaticRuntimePlanner
 * @psalm-import-type FactoryPlan from StaticRuntimePlanner
 * @phpstan-import-type InvocationPlan from StaticRuntimePlanner
 * @psalm-import-type InvocationPlan from StaticRuntimePlanner
 * @phpstan-import-type ValuePlan from StaticRuntimePlanner
 * @psalm-import-type ValuePlan from StaticRuntimePlanner
 * @phpstan-import-type InputPlan from StaticRuntimePlanner
 * @psalm-import-type InputPlan from StaticRuntimePlanner
 * @phpstan-import-type ServicePlan from StaticRuntimePlanner
 * @psalm-import-type ServicePlan from StaticRuntimePlanner
 * @phpstan-type FreshInvocationPlan array{class: class-string, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan}
 * @psalm-type FreshInvocationPlan = array{class: class-string, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan}
 * @internal
 */
final class StaticFreshInvocationRenderer
{
    /**
     * Emit fresh construction and method recipes without reusing declared service lifetime caches.
     *
     * @param array<string, ServicePlan> $plans
     * @param array<string, int> $slots
     */
    public function render(array $plans, array $slots): string
    {
        $recipes = $this->recipes($plans);
        if ($recipes === []) {
            return '';
        }

        $grouped = [];
        $parameterizedGrouped = [];
        $methods = '';
        $parameterizedMethods = '';
        $index = 0;
        foreach ($recipes as $recipe) {
            $class = $recipe['class'];
            $method = $recipe['invocation']['method'];
            $grouped[$class][$method] = $index;
            $methods .= $this->renderRecipeMethod($index, $recipe, $slots);
            if ($this->supportsRuntimeParameters($recipe)) {
                $parameterizedGrouped[$class][$method] = $index;
                $parameterizedMethods .= $this->renderParameterizedRecipeMethod($index, $recipe, $slots);
            }
            ++$index;
        }
        $this->sortDispatch($grouped);
        $this->sortDispatch($parameterizedGrouped);

        $source = $this->renderDispatch($grouped);
        if ($parameterizedGrouped !== []) {
            $source .= $this->renderDispatch($parameterizedGrouped, true);
        }

        return $source . $methods . $parameterizedMethods;
    }

    /**
     * @param array<string, ServicePlan> $plans
     * @return array<string, FreshInvocationPlan>
     */
    private function recipes(array $plans): array
    {
        $recipes = [];
        foreach ($plans as $plan) {
            $recipe = $this->toRecipe($plan);
            if ($recipe === null) {
                continue;
            }

            $key = $recipe['class'] . "\0" . $recipe['invocation']['method'];
            $recipes[$key] ??= $recipe;
        }
        ksort($recipes, SORT_STRING);

        return $recipes;
    }

    /**
     * Render either generated invocation dispatch using the same matching policy.
     * The optional arguments affect generated source only, not runtime invocation.
     *
     * @param array<string, array<string, int>> $grouped
     */
    private function renderDispatch(array $grouped, bool $withParameters = false): string
    {
        $method = $withParameters
            ? 'freshCompiledInvocationWithParameters'
            : 'freshCompiledInvocation';
        $prefix = $withParameters ? 'fip' : 'fi';
        $arguments = $withParameters ? '$parameters, $result' : '$result';

        $source = "    /** {@inheritDoc} */\n    protected function {$method}(\n";
        $source .= "        string \$class,\n";
        $source .= "        string \$method,\n";
        if ($withParameters) {
            $source .= "        array \$parameters,\n";
        }
        $source .= "        mixed &\$result,\n";
        $source .= "    ): bool {\n";
        $source .= "        return match (\$class) {\n";
        foreach ($grouped as $class => $methods) {
            $source .= '            ' . var_export($class, true) . " => match (\$method) {\n";
            foreach ($methods as $method => $index) {
                $source .= '                ' . var_export($method, true)
                    . " => \$this->{$prefix}{$index}({$arguments}),\n";
            }
            $source .= "                default => false,\n";
            $source .= "            },\n";
        }
        $source .= "            default => false,\n";
        $source .= "        };\n";

        return $source . "    }\n\n";
    }

    /**
     * @param FreshInvocationPlan $recipe
     * @param array<string, int> $slots
     */
    private function renderParameterizedRecipeMethod(int $index, array $recipe, array $slots): string
    {
        $constructorArguments = [];
        foreach ($recipe['arguments'] as $argument) {
            $constructorArguments[] = StaticRuntimeIslandRenderer::argumentExpression($argument, $slots);
        }

        $class = '\\' . ltrim($recipe['class'], '\\');
        $source = "    private function fip{$index}(array \$parameters, mixed &\$result): bool\n    {\n";
        foreach ($recipe['invocation']['parameterNames'] ?? [] as $position => $name) {
            $exported = var_export($name, true);
            $source .= "        if (array_key_exists({$position}, \$parameters)"
                . " && !array_key_exists({$exported}, \$parameters)) {\n";
            $source .= "            \$parameters[{$exported}] = \$parameters[{$position}];\n";
            $source .= "        }\n";
        }
        if (($recipe['invocation']['parameterNames'] ?? []) !== []) {
            $source .= "\n";
        }
        $source .= '        $instance = new ' . $class . '(' . implode(', ', $constructorArguments) . ");\n";
        $islands = new StaticRuntimeIslandRenderer();
        $source .= $islands->propertyStatements($recipe['properties'], $slots);
        $source .= '        $result = ' . $this->runtimeMethodExpression($recipe, $slots) . ";\n";
        $source .= "\n        return true;\n";

        return $source . "    }\n\n";
    }

    /**
     * @param FreshInvocationPlan $recipe
     * @param array<string, int> $slots
     */
    private function renderRecipeMethod(int $index, array $recipe, array $slots): string
    {
        $constructorArguments = [];
        foreach ($recipe['arguments'] as $argument) {
            $constructorArguments[] = StaticRuntimeIslandRenderer::argumentExpression($argument, $slots);
        }

        $class = '\\' . ltrim($recipe['class'], '\\');
        $source = "    private function fi{$index}(mixed &\$result): bool\n    {\n";
        $source .= '        $instance = new ' . $class . '(' . implode(', ', $constructorArguments) . ");\n";
        $islands = new StaticRuntimeIslandRenderer();
        $source .= $islands->propertyStatements($recipe['properties'], $slots);
        $method = $islands->methodExpression($recipe['class'], $recipe['invocation'], $slots);
        $source .= "        \$result = {$method};\n";
        $source .= "\n        return true;\n";

        return $source . "    }\n\n";
    }

    /**
     * @param FreshInvocationPlan $recipe
     * @param array<string, int> $slots
     */
    private function runtimeMethodExpression(array $recipe, array $slots): string
    {
        $arguments = [];
        $names = $recipe['invocation']['parameterNames'] ?? [];
        foreach ($recipe['invocation']['arguments'] as $index => $argument) {
            $name = var_export($names[$index], true);
            $fallback = StaticRuntimeIslandRenderer::argumentExpression($argument, $slots);
            $supplied = StaticRuntimeIslandRenderer::argumentExpression($argument, $slots, '$parameters[' . $name . ']');
            $arguments[] = "array_key_exists({$name}, \$parameters)"
                . " ? {$supplied} : {$fallback}";
        }

        $target = ($recipe['invocation']['static'] ?? false)
            ? '\\' . ltrim($recipe['class'], '\\') . '::'
            : '$instance->';

        return $target . $recipe['invocation']['method'] . '(' . implode(', ', $arguments) . ')';
    }

    /**
     * @param array<string, array<string, int>> $grouped
     */
    private function sortDispatch(array &$grouped): void
    {
        ksort($grouped, SORT_STRING);
        foreach ($grouped as &$byMethod) {
            ksort($byMethod, SORT_STRING);
        }
        unset($byMethod);
    }

    /** @param FreshInvocationPlan $recipe */
    private function supportsRuntimeParameters(array $recipe): bool
    {
        $names = $recipe['invocation']['parameterNames'] ?? null;

        return is_array($names) && count($names) === count($recipe['invocation']['arguments']);
    }

    /**
     * @param array $plan
     * @phpstan-param ServicePlan $plan
     * @psalm-param ServicePlan $plan
     * @return FreshInvocationPlan|null
     */
    private function toRecipe(array $plan): ?array
    {
        if ($plan['kind'] === 'invocation') {
            return [
                'class' => $plan['class'],
                'arguments' => $plan['arguments'],
                'properties' => $plan['properties'],
                'invocation' => $plan['invocation'],
            ];
        }
        if ($plan['kind'] !== 'class' || !is_array($plan['postMethod'])) {
            return null;
        }

        return [
            'class' => $plan['class'],
            'arguments' => $plan['arguments'],
            'properties' => $plan['properties'],
            'invocation' => $plan['postMethod'],
        ];
    }
}
