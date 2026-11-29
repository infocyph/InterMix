<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Support\LifetimeEnum;

/**
 * @phpstan-import-type ServicePlan from StaticRuntimePlanner
 * @psalm-import-type ServicePlan from StaticRuntimePlanner
 * @internal
 */
final class StaticLifecycleHookRenderer
{
    /**
     * Check whether native construction must dispatch matching fallback lifecycle callbacks.
     */
    public function hasResolutionHooks(DefinitionGraph $graph, string $id): bool
    {
        return $graph->hasResolvingHook($id) || $graph->hasResolvedHook($id);
    }

    /**
     * Emit class resolution with native lifetime caching and protected lifecycle hook dispatch.
     */
    public function renderClassMethod(
        DefinitionGraph $graph,
        int $slot,
        string $id,
        LifetimeEnum $lifetime,
        string $serviceStatements,
        bool $guardCaptive = true,
    ): string {
        $source = "    private function s{$slot}(): mixed\n    {\n";
        $source .= new StaticScopeAccessRenderer()->seedGuard($slot, $lifetime, $id, $guardCaptive);
        if ($lifetime === LifetimeEnum::Scoped) {
            $source .= "        if (isset(\$scope->resolved[{$slot}])) {\n";
            $source .= "            return \$scope->resolved[{$slot}];\n";
            $source .= "        }\n\n";
        } elseif ($lifetime === LifetimeEnum::Singleton) {
            $source .= "        if (\$this->v{$slot} !== null) {\n";
            $source .= "            return \$this->v{$slot};\n";
            $source .= "        }\n\n";
        }
        $source .= new StaticScopeAccessRenderer()->constructionGuard($lifetime, $id);
        if ($graph->hasResolvingHook($id)) {
            $source .= '        $this->dispatchCompiledResolvingHooks(' . var_export($id, true) . ");\n\n";
        }
        $source .= $serviceStatements;
        if ($lifetime === LifetimeEnum::Scoped) {
            $source .= "\n        \$scope->resolved[{$slot}] = \$instance;\n";
        } elseif ($lifetime === LifetimeEnum::Singleton) {
            $source .= "\n        \$this->v{$slot} = \$instance;\n";
        }
        if ($graph->hasResolvedHook($id)) {
            $source .= '        $this->dispatchCompiledResolvedHooks(' . var_export($id, true) . ", \$instance);\n";
        }

        return $source . "\n        return \$instance;\n    }\n\n";
    }

    /**
     * Emit value or factory resolution with null-preserving caches and lifecycle hooks.
     */
    public function renderExpressionMethod(
        DefinitionGraph $graph,
        int $slot,
        string $id,
        LifetimeEnum $lifetime,
        string $expression,
        string $singletonStore,
        bool $guardCaptive = true,
    ): string {
        $source = "    private function s{$slot}(): mixed\n    {\n";
        $source .= new StaticScopeAccessRenderer()->seedGuard($slot, $lifetime, $id, $guardCaptive);
        if ($lifetime === LifetimeEnum::Scoped) {
            $source .= "        if (array_key_exists({$slot}, \$scope->resolved)) {\n";
            $source .= "            return \$scope->resolved[{$slot}];\n";
            $source .= "        }\n\n";
        } elseif ($lifetime === LifetimeEnum::Singleton) {
            $source .= "        if (array_key_exists({$slot}, \$this->{$singletonStore})) {\n";
            $source .= "            return \$this->{$singletonStore}[{$slot}];\n";
            $source .= "        }\n\n";
        }
        $source .= new StaticScopeAccessRenderer()->constructionGuard($lifetime, $id);
        if ($graph->hasResolvingHook($id)) {
            $source .= '        $this->dispatchCompiledResolvingHooks(' . var_export($id, true) . ");\n\n";
        }
        $source .= "        \$value = {$expression};\n";
        if ($lifetime === LifetimeEnum::Scoped) {
            $source .= "        \$scope->resolved[{$slot}] = \$value;\n";
        } elseif ($lifetime === LifetimeEnum::Singleton) {
            $source .= "        \$this->{$singletonStore}[{$slot}] = \$value;\n";
        }
        if ($graph->hasResolvedHook($id)) {
            $source .= '        $this->dispatchCompiledResolvedHooks(' . var_export($id, true) . ", \$value);\n";
        }

        return $source . "\n        return \$value;\n    }\n\n";
    }

    /**
     * Emit the scope-name predicate that activates matching fallback cleanup callbacks.
     */
    public function renderScopeLeaveHooks(DefinitionGraph $graph): string
    {
        $scopes = $graph->scopeLeaveHookScopes();
        if ($scopes === []) {
            return '';
        }
        sort($scopes, SORT_STRING);
        $values = implode(', ', array_map(static fn(string $scope): string => var_export($scope, true), $scopes));

        return "    /** {@inheritDoc} */\n    protected function requiresScopeLeaveHook(string \$scope): bool\n"
            . "    {\n"
            . "        return match (\$scope) {\n"
            . "            {$values} => true,\n"
            . "            default => false,\n"
            . "        };\n"
            . "    }\n\n";
    }

    /**
     * Emit value singleton storage only when lifecycle hooks require construction tracking.
     *
     * @param array<int|string, ServicePlan> $plans
     */
    public function renderValueSingletonProperties(DefinitionGraph $graph, array $plans): string
    {
        foreach ($plans as $rawId => $plan) {
            $id = (string) $rawId;
            if ($plan['kind'] === 'value'
                && $plan['lifetime'] === LifetimeEnum::Singleton
                && $this->hasResolutionHooks($graph, $id)
            ) {
                return "    /** @var array<int, mixed> */\n    private array \$hookedValueSingletons = [];\n\n";
            }
        }

        return '';
    }
}
