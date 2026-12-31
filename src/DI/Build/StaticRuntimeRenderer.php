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
 * @internal
 */
final class StaticRuntimeRenderer
{
    /**
     * Emit a source-free native container using immutable plans and slot assignments.
     *
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function render(DefinitionGraph $graph, array $plans, array $slots): string
    {
        $scopeRenderer = new StaticScopeAccessRenderer();
        $guardCaptive = $scopeRenderer->requiresCaptiveGuard($plans);
        $invocationRenderer = new StaticInvocationRenderer();
        $lifecycleRenderer = new StaticLifecycleHookRenderer();
        $source = "<?php\n\ndeclare(strict_types=1);\n\n";
        $source .= "use Infocyph\\InterMix\\DI\\ProductionContainer;\n";
        $source .= "use Infocyph\\InterMix\\DI\\Support\\LifetimeEnum;\n\n";
        $source .= "return new class extends ProductionContainer\n{\n";
        $source .= $this->renderInvokerConfiguration($graph);
        $source .= $this->renderFactorySingletonProperties($plans);
        $source .= $invocationRenderer->renderSingletonProperties($plans);
        $source .= $lifecycleRenderer->renderValueSingletonProperties($graph, $plans);
        $source .= $this->renderSingletonProperties($plans, $slots);
        $dispatchRenderer = new StaticRuntimeDispatchRenderer();
        $source .= $dispatchRenderer->renderGet($plans, $slots, $guardCaptive);
        $source .= $dispatchRenderer->renderHas($plans);
        $source .= $this->renderSlotMap($slots);
        $source .= $this->renderCompiledIds($plans);
        $source .= $this->renderCompiledLifetimes($plans);
        $source .= $this->renderCompiledScopedDefinitions($plans);
        $source .= $this->renderDefinitionMap($graph, $plans);
        $source .= $this->renderFreshMap($plans, $slots);
        $source .= $this->renderFreshMethods($plans, $slots);
        $source .= new StaticFreshInvocationRenderer()->render($plans, $slots);
        $source .= $this->renderCompiledSingletonValues($graph, $plans, $slots, $lifecycleRenderer);
        $source .= $this->renderTags($graph, $plans, $slots);
        $source .= $lifecycleRenderer->renderScopeLeaveHooks($graph);
        $source .= $this->renderServiceMethods(
            $graph,
            $plans,
            $slots,
            $invocationRenderer,
            $lifecycleRenderer,
            $scopeRenderer,
            $guardCaptive,
        );

        return rtrim($source) . "\n};\n";
    }

    /**
     * @param array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function classConstruction(array $plan, array $slots): string
    {
        $arguments = [];
        foreach ($plan['arguments'] as $argument) {
            $arguments[] = StaticRuntimeIslandRenderer::argumentExpression($argument, $slots);
        }

        return 'new \\' . ltrim($plan['class'], '\\') . '(' . implode(', ', $arguments) . ')';
    }

    /**
     * @param array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function classServiceStatements(array $plan, array $slots): string
    {
        $source = '        $instance = ' . $this->classConstruction($plan, $slots) . ";\n"
            . new StaticRuntimeIslandRenderer()->propertyStatements($plan['properties'], $slots);
        $postMethod = $plan['postMethod'];
        if (!is_array($postMethod)) {
            return $source;
        }

        $expression = new StaticRuntimeIslandRenderer()->methodExpression($plan['class'], $postMethod, $slots);

        return $source . "\n        {$expression};\n";
    }

    /**
     * @param array{kind: 'factory', class: class-string, method: string|null, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function factoryExpression(array $plan, array $slots): string
    {
        $arguments = [];
        foreach ($plan['arguments'] as $argument) {
            $arguments[] = StaticRuntimeIslandRenderer::argumentExpression($argument, $slots);
        }

        $class = '\\' . ltrim($plan['class'], '\\');
        if ($plan['method'] === null) {
            return 'new ' . $class . '(' . implode(', ', $arguments) . ')';
        }

        return $class . '::' . $plan['method'] . '(' . implode(', ', $arguments) . ')';
    }

    /**
     * @param array{kind: 'alias', target: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function renderAliasMethod(
        DefinitionGraph $graph,
        string $id,
        int $slot,
        array $plan,
        array $slots,
        StaticLifecycleHookRenderer $lifecycleRenderer,
    ): string {
        $target = '$this->s' . $slots[$plan['target']] . '()';
        $source = "    private function s{$slot}(): mixed\n    {\n";

        if ($graph->hasResolvingHook($id)) {
            $source .= '        $this->dispatchCompiledResolvingHooks(' . var_export($id, true) . ");\n\n";
        }

        if ($lifecycleRenderer->hasResolutionHooks($graph, $id)) {
            $source .= "        \$value = {$target};\n";
            if ($graph->hasResolvedHook($id)) {
                $source .= '        $this->dispatchCompiledResolvedHooks(' . var_export($id, true) . ", \$value);\n";
            }
            $source .= "\n        return \$value;\n";
        } else {
            $source .= "        return {$target};\n";
        }

        return $source . "    }\n\n";
    }

    /**
     * @param array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function renderClassMethod(
        DefinitionGraph $graph,
        string $id,
        int $slot,
        array $plan,
        array $slots,
        StaticLifecycleHookRenderer $lifecycleRenderer,
        bool $guardCaptive,
    ): string {
        if ($lifecycleRenderer->hasResolutionHooks($graph, $id)) {
            return $lifecycleRenderer->renderClassMethod(
                $graph,
                $slot,
                $id,
                $plan['lifetime'],
                $this->classServiceStatements($plan, $slots),
                $guardCaptive,
            );
        }

        $source = "    private function s{$slot}(): mixed\n    {\n";
        $source .= new StaticScopeAccessRenderer()->seedGuard($slot, $plan['lifetime'], $id, $guardCaptive);
        if ($plan['lifetime'] === LifetimeEnum::Scoped) {
            $source .= "        if (isset(\$scope->resolved[{$slot}])) {\n";
            $source .= "            return \$scope->resolved[{$slot}];\n";
            $source .= "        }\n\n";
            $source .= new StaticScopeAccessRenderer()->constructionGuard($plan['lifetime'], $id);
            $source .= $this->renderClassReturn($plan, $slots, "\$scope->resolved[{$slot}] = ");
        } elseif ($plan['lifetime'] === LifetimeEnum::Singleton) {
            $source .= "        if (\$this->v{$slot} !== null) {\n";
            $source .= "            return \$this->v{$slot};\n";
            $source .= "        }\n\n";
            $source .= $this->renderClassReturn($plan, $slots, "\$this->v{$slot} = ");
        } else {
            $source .= $this->renderClassReturn($plan, $slots);
        }

        return $source . "    }\n\n";
    }

    /**
     * @param array{kind: 'class', class: class-string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, postMethod: MethodPlan|null, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function renderClassReturn(array $plan, array $slots, string $assignment = ''): string
    {
        if ($plan['properties'] === [] && $plan['postMethod'] === null) {
            return '        return ' . $assignment . $this->classConstruction($plan, $slots) . ";\n";
        }

        return $this->classServiceStatements($plan, $slots)
            . "\n        return {$assignment}\$instance;\n";
    }

    /** @param array<int|string, ServicePlan> $plans */
    private function renderCompiledIds(array $plans): string
    {
        $ids = array_map(
            static fn(int|string $id): string => (string) $id,
            array_keys($plans),
        );

        return "    /** {@inheritDoc} */\n    protected function compiledIds(): array\n"
            . "    {\n"
            . '        return ' . var_export($ids, true) . ";\n"
            . "    }\n\n";
    }

    /** @param array<int|string, ServicePlan> $plans */
    private function renderCompiledLifetimes(array $plans): string
    {
        $source = "    /** {@inheritDoc} */\n    protected function compiledLifetimeFor(string \$id): ?LifetimeEnum\n"
            . "    {\n"
            . "        return match (\$id) {\n";
        foreach ($plans as $id => $plan) {
            $source .= '            ' . var_export((string) $id, true)
                . ' => LifetimeEnum::' . $plan['lifetime']->name . ",\n";
        }
        $source .= "            default => null,\n"
            . "        };\n"
            . "    }\n\n";

        return $source;
    }

    /** @param array<int|string, ServicePlan> $plans */
    private function renderCompiledScopedDefinitions(array $plans): string
    {
        $ids = [];
        foreach ($plans as $id => $plan) {
            if ($plan['lifetime'] === LifetimeEnum::Scoped && $plan['kind'] !== 'alias') {
                $ids[] = (string) $id;
            }
        }
        if ($ids === []) {
            return '';
        }

        return "    /** {@inheritDoc} */\n    protected function isCompiledScopedDefinition(string \$id): bool\n"
            . "    {\n"
            . '        return in_array($id, ' . var_export($ids, true) . ", true);\n"
            . "    }\n\n";
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     */
    private function renderCompiledSingletonValues(
        DefinitionGraph $graph,
        array $plans,
        array $slots,
        StaticLifecycleHookRenderer $lifecycleRenderer,
    ): string {
        $entries = [];
        foreach ($plans as $rawId => $plan) {
            $id = (string) $rawId;
            if ($plan['lifetime'] !== LifetimeEnum::Singleton) {
                continue;
            }
            $slot = $slots[$id];
            if ($plan['kind'] === 'class') {
                $entries[] = [
                    'guard' => "\$this->v{$slot} !== null",
                    'id' => $id,
                    'value' => "\$this->v{$slot}",
                ];
            } elseif ($plan['kind'] === 'alias') {
                continue;
            } elseif ($plan['kind'] === 'factory') {
                $entries[] = [
                    'guard' => "array_key_exists({$slot}, \$this->factorySingletons)",
                    'id' => $id,
                    'value' => "\$this->factorySingletons[{$slot}]",
                ];
            } elseif ($plan['kind'] === 'invocation') {
                $entries[] = [
                    'guard' => "array_key_exists({$slot}, \$this->invocationSingletons)",
                    'id' => $id,
                    'value' => "\$this->invocationSingletons[{$slot}]",
                ];
            } elseif ($lifecycleRenderer->hasResolutionHooks($graph, $id)) {
                $entries[] = [
                    'guard' => "array_key_exists({$slot}, \$this->hookedValueSingletons)",
                    'id' => $id,
                    'value' => "\$this->hookedValueSingletons[{$slot}]",
                ];
            }
        }
        if ($entries === []) {
            return '';
        }

        $source = "    /** {@inheritDoc} */\n    protected function compiledSingletonValues(): array\n    {\n        \$values = [];\n";
        foreach ($entries as $entry) {
            $id = var_export($entry['id'], true);
            $source .= "        if ({$entry['guard']}) {\n";
            $source .= "            \$values[{$id}] = {$entry['value']};\n";
            $source .= "        }\n";
        }
        $source .= "\n        return \$values;\n";

        return $source . "    }\n\n";
    }

    /** @param array<int|string, ServicePlan> $plans */
    private function renderDefinitionMap(DefinitionGraph $graph, array $plans): string
    {
        $definitions = [];
        foreach (array_keys($plans) as $rawId) {
            $id = (string) $rawId;
            if ($graph->hasDefinition($id)) {
                $definitions[] = $id;
            }
        }
        if ($definitions === []) {
            return '';
        }
        $ids = implode(', ', array_map(static fn(string $id): string => var_export($id, true), $definitions));

        return "    /** {@inheritDoc} */\n    protected function isCompiledDefinition(string \$id): bool\n"
            . "    {\n"
            . "        return match (\$id) {\n"
            . "            {$ids} => true,\n"
            . "            default => false,\n"
            . "        };\n"
            . "    }\n\n";
    }

    /**
     * @param array{kind: 'factory', class: class-string, method: string|null, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>} $plan
     * @param array<int|string, int> $slots
     */
    private function renderFactoryMethod(
        DefinitionGraph $graph,
        string $id,
        int $slot,
        array $plan,
        array $slots,
        StaticLifecycleHookRenderer $lifecycleRenderer,
        bool $guardCaptive,
    ): string {
        $expression = $this->factoryExpression($plan, $slots);
        if ($lifecycleRenderer->hasResolutionHooks($graph, $id)) {
            return $lifecycleRenderer->renderExpressionMethod(
                $graph,
                $slot,
                $id,
                $plan['lifetime'],
                $expression,
                'factorySingletons',
                $guardCaptive,
            );
        }

        $source = "    private function s{$slot}(): mixed\n    {\n";
        $source .= new StaticScopeAccessRenderer()->seedGuard($slot, $plan['lifetime'], $id, $guardCaptive);

        if ($plan['lifetime'] === LifetimeEnum::Scoped) {
            $source .= "        if (array_key_exists({$slot}, \$scope->resolved)) {\n";
            $source .= "            return \$scope->resolved[{$slot}];\n";
            $source .= "        }\n\n";
            $source .= new StaticScopeAccessRenderer()->constructionGuard($plan['lifetime'], $id);
            $source .= "        return \$scope->resolved[{$slot}] = {$expression};\n";
        } elseif ($plan['lifetime'] === LifetimeEnum::Singleton) {
            $source .= "        if (array_key_exists({$slot}, \$this->factorySingletons)) {\n";
            $source .= "            return \$this->factorySingletons[{$slot}];\n";
            $source .= "        }\n\n";
            $source .= "        return \$this->factorySingletons[{$slot}] = {$expression};\n";
        } else {
            $source .= "        return {$expression};\n";
        }

        return $source . "    }\n\n";
    }

    /** @param array<int|string, ServicePlan> $plans */
    private function renderFactorySingletonProperties(array $plans): string
    {
        foreach ($plans as $plan) {
            if ($plan['kind'] === 'factory' && $plan['lifetime'] === LifetimeEnum::Singleton) {
                return "    /** @var array<int, mixed> */\n    private array \$factorySingletons = [];\n\n";
            }
        }

        return '';
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     */
    private function renderFreshMap(array $plans, array $slots): string
    {
        $fresh = [];
        foreach ($plans as $id => $plan) {
            if ($plan['kind'] !== 'class' || $id !== $plan['class']) {
                continue;
            }
            $fresh[$id] = $plan['properties'] === []
                ? $this->classConstruction($plan, $slots)
                : '$this->f' . $slots[$id] . '()';
        }
        if ($fresh === []) {
            return '';
        }

        $source = "    /** {@inheritDoc} */\n    protected function freshCompiled(string \$class): ?object\n    {\n        return match (\$class) {\n";
        foreach ($fresh as $class => $construction) {
            $source .= '            ' . var_export($class, true) . " => {$construction},\n";
        }
        $source .= "            default => null,\n";

        return $source . "        };\n    }\n\n";
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     */
    private function renderFreshMethods(array $plans, array $slots): string
    {
        $source = '';
        foreach ($plans as $id => $plan) {
            if ($plan['kind'] !== 'class' || $id !== $plan['class'] || $plan['properties'] === []) {
                continue;
            }
            $slot = $slots[$id];
            $source .= "    private function f{$slot}(): object\n    {\n";
            $source .= '        $instance = ' . $this->classConstruction($plan, $slots) . ";\n"
            . new StaticRuntimeIslandRenderer()->propertyStatements($plan['properties'], $slots);
            $source .= "\n        return \$instance;\n    }\n\n";
        }

        return $source;
    }

    private function renderInputMethod(string $id, int $slot, bool $guardCaptive): string
    {
        $message = var_export("Required scoped input '{$id}' was not supplied.", true);

        return "    private function s{$slot}(): mixed\n"
            . "    {\n"
            . new StaticScopeAccessRenderer()->seedGuard($slot, LifetimeEnum::Scoped, $id, $guardCaptive)
            . new StaticScopeAccessRenderer()->constructionGuard(LifetimeEnum::Scoped, $id)
            . "        throw new \\Infocyph\\InterMix\\Exceptions\\ContainerException({$message});\n"
            . "    }\n\n";
    }

    private function renderInvokerConfiguration(DefinitionGraph $graph): string
    {
        $options = [
            'injection' => $graph->injectionEnabled(),
            'methodAttributes' => $graph->methodAttributesEnabled(),
            'propertyAttributes' => $graph->propertyAttributesEnabled(),
            'defaultMethod' => $graph->defaultMethod(),
        ];
        if (!$graph->autoBindEnabled() && $options === [
            'injection' => true, 'methodAttributes' => false, 'propertyAttributes' => false, 'defaultMethod' => null,
        ]) {
            return '';
        }
        $arguments = [];
        foreach ($options as $name => $value) {
            $arguments[] = $name . ': ' . var_export($value, true);
        }

        return "    /** {@inheritDoc} */\n"
            . "    protected function configureRuntimeInvoker(\\Infocyph\\InterMix\\DI\\Internal\\ConfigurationContainer \$runtime): void\n    {\n"
            . '        $runtime->options()->enableAutoBind(' . var_export($graph->autoBindEnabled(), true) . ')->setOptions('
            . implode(', ', $arguments) . ");\n"
            . "    }\n\n";
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function renderServiceMethods(
        DefinitionGraph $graph,
        array $plans,
        array $slots,
        StaticInvocationRenderer $invocationRenderer,
        StaticLifecycleHookRenderer $lifecycleRenderer,
        StaticScopeAccessRenderer $scopeRenderer,
        bool $guardCaptive,
    ): string {
        $source = '';
        foreach ($plans as $rawId => $plan) {
            $id = (string) $rawId;
            $method = match ($plan['kind']) {
                'alias' => $this->renderAliasMethod(
                    $graph,
                    $id,
                    $slots[$id],
                    $plan,
                    $slots,
                    $lifecycleRenderer,
                ),
                'class' => $this->renderClassMethod(
                    $graph,
                    $id,
                    $slots[$id],
                    $plan,
                    $slots,
                    $lifecycleRenderer,
                    $guardCaptive,
                ),
                'factory' => $this->renderFactoryMethod(
                    $graph,
                    $id,
                    $slots[$id],
                    $plan,
                    $slots,
                    $lifecycleRenderer,
                    $guardCaptive,
                ),
                'invocation' => $invocationRenderer->renderMethod(
                    $slots[$id],
                    $plan,
                    $slots,
                    $id,
                    $graph->hasResolvingHook($id),
                    $graph->hasResolvedHook($id),
                    $guardCaptive,
                ),
                'input' => $this->renderInputMethod($id, $slots[$id], $guardCaptive),
                'value' => $this->renderValueMethod(
                    $graph,
                    $id,
                    $slots[$id],
                    $plan,
                    $lifecycleRenderer,
                    $guardCaptive,
                ),
            };
            $source .= $scopeRenderer->guardMethod($method, $slots[$id], $id, $plan['lifetime']);
        }

        return $source;
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     */
    private function renderSingletonProperties(array $plans, array $slots): string
    {
        $source = '';
        foreach ($plans as $id => $plan) {
            if ($plan['kind'] !== 'class' || $plan['lifetime'] !== LifetimeEnum::Singleton) {
                continue;
            }
            $class = '\\' . ltrim($plan['class'], '\\');
            $source .= "    private ?{$class} \$v{$slots[$id]} = null;\n";
        }

        return $source === '' ? '' : $source . "\n";
    }

    /** @param array<int|string, int> $slots */
    private function renderSlotMap(array $slots): string
    {
        $source = "    /** {@inheritDoc} */\n    protected function slotFor(string \$id): ?int\n    {\n        return match (\$id) {\n";
        foreach ($slots as $rawId => $slot) {
            $id = (string) $rawId;
            $source .= '            ' . var_export($id, true) . " => {$slot},\n";
        }
        $source .= "            default => null,\n";

        return $source . "        };\n    }\n\n";
    }

    /**
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     */
    private function renderTags(DefinitionGraph $graph, array $plans, array $slots): string
    {
        $tags = [];
        foreach (array_keys($plans) as $rawId) {
            $id = (string) $rawId;
            foreach ($graph->definitionMetaFor($id)['tags'] as $tag) {
                $tags[$tag][] = $id;
            }
        }
        if ($tags === []) {
            return '';
        }
        ksort($tags, SORT_STRING);

        $source = "    /** {@inheritDoc} */\n    protected function taggedIds(string \$tag): array\n    {\n        return match (\$tag) {\n";
        foreach ($tags as $tag => $ids) {
            $source .= '            ' . var_export($tag, true) . ' => ' . var_export($ids, true) . ",\n";
        }
        $source .= "            default => [],\n";
        $source .= "        };\n    }\n\n";

        $source .= "    /** {@inheritDoc} */\n    protected function compiledTagged(string \$tag): ?array\n    {\n        return match (\$tag) {\n";
        foreach ($tags as $tag => $ids) {
            $source .= '            ' . var_export($tag, true) . " => [\n";
            foreach ($ids as $id) {
                $exportedId = var_export($id, true);
                $slot = $slots[$id];
                $source .= "                {$exportedId} => \$this->isDeoptimized()"
                    . " ? \$this->fallbackGet({$exportedId}) : \$this->s{$slot}(),\n";
            }
            $source .= "            ],\n";
        }
        $source .= "            default => null,\n";
        $source .= "        };\n    }\n\n";

        $source .= "    /** {@inheritDoc} */\n    protected function compiledTaggedLazy(string \$tag): ?iterable\n    {\n        return match (\$tag) {\n";
        foreach ($tags as $tag => $ids) {
            $source .= '            ' . var_export($tag, true) . " => [\n";
            foreach ($ids as $id) {
                $exportedId = var_export($id, true);
                $slot = $slots[$id];
                $source .= "                {$exportedId} => fn() => \$this->isDeoptimized()"
                    . " ? \$this->fallbackGet({$exportedId}) : \$this->s{$slot}(),\n";
            }
            $source .= "            ],\n";
        }
        $source .= "            default => null,\n";

        return $source . "        };\n    }\n\n";
    }

    /** @param array{kind: 'value', code: string, lifetime: LifetimeEnum, arguments: list<ServiceArgument>, properties: list<PropertyPlan>, dependencies: list<string>} $plan */
    private function renderValueMethod(
        DefinitionGraph $graph,
        string $id,
        int $slot,
        array $plan,
        StaticLifecycleHookRenderer $lifecycleRenderer,
        bool $guardCaptive,
    ): string {
        if ($lifecycleRenderer->hasResolutionHooks($graph, $id)) {
            return $lifecycleRenderer->renderExpressionMethod(
                $graph,
                $slot,
                $id,
                $plan['lifetime'],
                $plan['code'],
                'hookedValueSingletons',
                $guardCaptive,
            );
        }

        return "    private function s{$slot}(): mixed\n"
            . "    {\n"
            . new StaticScopeAccessRenderer()->seedGuard($slot, $plan['lifetime'], $id, $guardCaptive)
            . new StaticScopeAccessRenderer()->constructionGuard($plan['lifetime'], $id)
            . '        return ' . $plan['code'] . ";\n"
            . "    }\n\n";
    }
}
