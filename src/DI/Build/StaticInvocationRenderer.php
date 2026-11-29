<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Support\LifetimeEnum;

/**
 * @phpstan-import-type ServiceArgument from StaticRuntimePlanner
 * @psalm-import-type ServiceArgument from StaticRuntimePlanner
 * @phpstan-import-type PropertyPlan from StaticRuntimePlanner
 * @psalm-import-type PropertyPlan from StaticRuntimePlanner
 * @phpstan-import-type MethodPlan from StaticRuntimePlanner
 * @psalm-import-type MethodPlan from StaticRuntimePlanner
 * @phpstan-import-type InvocationPlan from StaticRuntimePlanner
 * @psalm-import-type InvocationPlan from StaticRuntimePlanner
 * @phpstan-import-type ServicePlan from StaticRuntimePlanner
 * @psalm-import-type ServicePlan from StaticRuntimePlanner
 * @internal
 */
final class StaticInvocationRenderer
{
    /**
     * Render invocation resolution with seed precedence, lifetime caching and optional lifecycle
     * hooks.
     *
     * @param array{kind: 'invocation', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    public function renderMethod(
        int $slot,
        array $plan,
        array $slots,
        string $id,
        bool $resolvingHook = false,
        bool $resolvedHook = false,
        bool $guardCaptive = true,
    ): string {
        if (!$resolvingHook && !$resolvedHook) {
            return $this->renderPlainMethod($slot, $plan, $slots, $id, $guardCaptive);
        }

        $source = "    private function s{$slot}(): mixed\n    {\n";
        $source .= new StaticScopeAccessRenderer()->seedGuard($slot, $plan['lifetime'], $id, $guardCaptive);
        $source .= $this->cacheGuard($slot, $plan['lifetime']);
        $source .= new StaticScopeAccessRenderer()->constructionGuard($plan['lifetime'], $id);
        if ($resolvingHook) {
            $source .= '        $this->dispatchCompiledResolvingHooks(' . var_export($id, true) . ");\n\n";
        }
        $source .= $this->statements($plan, $slots);
        $source .= $this->cacheResult($slot, $plan['lifetime']);
        if ($resolvedHook) {
            $source .= '        $this->dispatchCompiledResolvedHooks(' . var_export($id, true) . ", \$result);\n";
        }
        $source .= "\n        return \$result;\n";

        return $source . "    }\n\n";
    }

    /**
     * Emit invocation singleton storage only when a plan requires it.
     *
     * @param array<int|string, ServicePlan> $plans
     */
    public function renderSingletonProperties(array $plans): string
    {
        foreach ($plans as $plan) {
            if ($plan['kind'] === 'invocation' && $plan['lifetime'] === LifetimeEnum::Singleton) {
                return "    /** @var array<int, mixed> */\n    private array \$invocationSingletons = [];\n\n";
            }
        }

        return '';
    }

    private function cacheGuard(int $slot, LifetimeEnum $lifetime): string
    {
        if ($lifetime === LifetimeEnum::Scoped) {
            return "        if (array_key_exists({$slot}, \$scope->resolved)) {\n"
                . "            return \$scope->resolved[{$slot}];\n"
                . "        }\n\n";
        }
        if ($lifetime === LifetimeEnum::Singleton) {
            return "        if (array_key_exists({$slot}, \$this->invocationSingletons)) {\n"
                . "            return \$this->invocationSingletons[{$slot}];\n"
                . "        }\n\n";
        }

        return '';
    }

    private function cacheResult(int $slot, LifetimeEnum $lifetime): string
    {
        if ($lifetime === LifetimeEnum::Scoped) {
            return "\n        \$scope->resolved[{$slot}] = \$result;\n";
        }
        if ($lifetime === LifetimeEnum::Singleton) {
            return "\n        \$this->invocationSingletons[{$slot}] = \$result;\n";
        }

        return '';
    }

    /**
     * @param array{kind: 'invocation', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function renderPlainMethod(
        int $slot,
        array $plan,
        array $slots,
        string $id,
        bool $guardCaptive,
    ): string {
        $source = "    private function s{$slot}(): mixed\n    {\n";
        $source .= new StaticScopeAccessRenderer()->seedGuard($slot, $plan['lifetime'], $id, $guardCaptive);

        if ($plan['lifetime'] === LifetimeEnum::Scoped) {
            $source .= "        if (array_key_exists({$slot}, \$scope->resolved)) {\n";
            $source .= "            return \$scope->resolved[{$slot}];\n";
            $source .= "        }\n\n";
            $source .= new StaticScopeAccessRenderer()->constructionGuard($plan['lifetime'], $id);
            $source .= $this->statements($plan, $slots);
            $source .= "\n        return \$scope->resolved[{$slot}] = \$result;\n";
        } elseif ($plan['lifetime'] === LifetimeEnum::Singleton) {
            $source .= "        if (array_key_exists({$slot}, \$this->invocationSingletons)) {\n";
            $source .= "            return \$this->invocationSingletons[{$slot}];\n";
            $source .= "        }\n\n";
            $source .= $this->statements($plan, $slots);
            $source .= "\n        return \$this->invocationSingletons[{$slot}] = \$result;\n";
        } else {
            $source .= $this->statements($plan, $slots);
            $source .= "\n        return \$result;\n";
        }

        return $source . "    }\n\n";
    }

    /**
     * @param array{kind: 'invocation', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, invocation: MethodPlan, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function statements(array $plan, array $slots): string
    {
        $constructorArguments = [];
        foreach ($plan['arguments'] as $argument) {
            $constructorArguments[] = StaticRuntimeIslandRenderer::argumentExpression($argument, $slots);
        }

        $class = '\\' . ltrim($plan['class'], '\\');
        $source = '        $instance = new ' . $class . '(' . implode(', ', $constructorArguments) . ");\n";
        $islands = new StaticRuntimeIslandRenderer();
        $source .= $islands->propertyStatements($plan['properties'], $slots);
        $method = $islands->methodExpression($plan['class'], $plan['invocation'], $slots);

        return $source . "        \$result = {$method};\n";
    }
}
