<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Internal\BoundedValueInspector;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\InterMix\DI\Support\ValueDefinition;

/**
 * @phpstan-import-type ServiceArgument from StaticRuntimePlanner
 * @psalm-import-type ServiceArgument from StaticRuntimePlanner
 * @phpstan-import-type PropertyPlan from StaticRuntimePlanner
 * @psalm-import-type PropertyPlan from StaticRuntimePlanner
 * @phpstan-import-type MethodPlan from StaticRuntimePlanner
 * @psalm-import-type MethodPlan from StaticRuntimePlanner
 * @internal
 */
final class StaticRuntimeIslandRenderer
{
    /**
     * Render one planned argument, preserving native slot lookup before optional value conversion.
     *
     * @param array{kind: 'service', id: string, bind?: class-string, nullable?: bool}|array{kind: 'value', code: string, bind?: class-string, nullable?: bool} $argument
     * @param array<int|string, int> $slots
     */
    public static function argumentExpression(array $argument, array $slots, ?string $expression = null): string
    {
        $expression ??= $argument['kind'] === 'service'
            ? '$this->s' . $slots[$argument['id']] . '()'
            : $argument['code'];

        return isset($argument['bind'])
            ? '\\Infocyph\\InterMix\\DI\\Resolver\\ParameterResolver::bindValue('
                . var_export($argument['bind'], true) . ', ' . $expression . ', '
                . (($argument['nullable'] ?? false) ? 'true' : 'false') . ')'
            : $expression;
    }

    /**
     * Restore portable invocation configuration if the runtime lazily opens a reflection island.
     */
    public static function invokerConfiguration(DefinitionGraph $graph): string
    {
        $source = '';
        if (!$graph->injectionEnabled() || $graph->methodAttributesEnabled()
            || $graph->propertyAttributesEnabled() || $graph->defaultMethod() !== null
            || $graph->autoBindEnabled()
        ) {
            $source .= '        $runtime->options()->enableAutoBind(' . var_export($graph->autoBindEnabled(), true)
                . ')->setOptions(injection: ' . var_export($graph->injectionEnabled(), true)
                . ', methodAttributes: ' . var_export($graph->methodAttributesEnabled(), true)
                . ', propertyAttributes: ' . var_export($graph->propertyAttributesEnabled(), true)
                . ', defaultMethod: ' . var_export($graph->defaultMethod(), true) . ");\n";
        }

        $source .= self::invokerBindings($graph);
        foreach ($graph->registeredAttributeResolvers() as $attribute => $resolver) {
            $source .= '        $runtime->getRepository()->attributeRegistry()->register('
                . var_export($attribute, true) . ', ' . var_export($resolver, true) . ");\n";
        }

        return $source === '' ? '' : "    /** {@inheritDoc} */\n"
            . "    protected function configureRuntimeInvoker(\\Infocyph\\InterMix\\DI\\Internal\\ConfigurationContainer \$runtime): void\n    {\n"
            . $source . "    }\n\n";
    }

    /**
     * Render direct method dispatch or the shared runtime bridge for unsupported reflection work.
     *
     * @param array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool} $method
     * @param array<int|string, int> $slots
     */
    public static function methodExpression(
        string $class,
        array $method,
        array $slots,
        string $instance = '$instance',
    ): string {
        if ($method['runtime'] ?? false) {
            return '$this->invokeCompiledRuntimeMethod('
                . $instance . ', '
                . var_export($class, true) . ', '
                . var_export($method['method'], true)
                . ')';
        }

        $arguments = [];
        foreach ($method['arguments'] as $argument) {
            $arguments[] = self::argumentExpression($argument, $slots);
        }

        $target = ($method['static'] ?? false)
            ? '\\' . ltrim($class, '\\') . '::'
            : $instance . '->';

        return $target . $method['method'] . '(' . implode(', ', $arguments) . ')';
    }

    /**
     * Render direct assignments or runtime property bridges according to each planned property.
     *
     * @param list<PropertyPlan> $properties
     * @param array<int|string, int> $slots
     */
    public static function propertyStatements(
        array $properties,
        array $slots,
        string $instance = '$instance',
    ): string {
        $source = '';
        foreach ($properties as $property) {
            $runtime = $property['runtime'] ?? null;
            if ($runtime === 'attribute') {
                $source .= '        $this->applyCompiledRuntimePropertyAttribute('
                    . $instance . ', '
                    . var_export($property['declaring'], true) . ', '
                    . var_export($property['property'], true)
                    . ");\n";

                continue;
            }

            $argument = $property['argument'];
            if (!is_array($argument)) {
                continue;
            }
            $value = self::argumentExpression($argument, $slots);
            if ($runtime === 'assign') {
                $source .= '        $this->assignCompiledRuntimeProperty('
                    . $instance . ', '
                    . var_export($property['declaring'], true) . ', '
                    . var_export($property['property'], true) . ', '
                    . $value
                    . ");\n";

                continue;
            }

            if ($property['static']) {
                $class = '\\' . ltrim($property['declaring'], '\\');
                $source .= '        ' . $class . '::$' . $property['property'] . " = {$value};\n";
            } else {
                $source .= '        ' . $instance . '->' . $property['property'] . " = {$value};\n";
            }
        }

        return $source;
    }

    private static function contextualExpression(mixed $binding): ?string
    {
        if ($binding instanceof ServiceReference) {
            return 'new \\' . ServiceReference::class . '(' . var_export($binding->id, true) . ')';
        }
        if ($binding instanceof ValueDefinition) {
            return BoundedValueInspector::isScalarNullArray($binding->value)
                ? 'new \\' . ValueDefinition::class . '(' . var_export($binding->value, true) . ')'
                : null;
        }
        if ($binding instanceof FactoryDefinition) {
            $arguments = array_map(self::contextualExpression(...), $binding->arguments);
            $target = var_export($binding->class, true);
            $supplied = '[' . implode(', ', $arguments) . ']';

            $factory = '\\' . FactoryDefinition::class;

            return $binding->method === null
                ? $factory . '::construct(' . $target . ', ' . $supplied . ')'
                : $factory . '::staticFactory(' . $target . ', ' . var_export($binding->method, true) . ', ' . $supplied . ')';
        }

        return BoundedValueInspector::isScalarNullArray($binding) ? var_export($binding, true) : null;
    }

    private static function invokerBindings(DefinitionGraph $graph): string
    {
        $source = '';
        if ($graph->environment() !== null) {
            $environment = var_export($graph->environment(), true);
            $source .= '        $runtime->setEnvironment(' . $environment . ");\n";
            foreach ($graph->environmentBindings() as $interface => $concrete) {
                $source .= '        $runtime->getRepository()->bindInterfaceForEnv(' . $environment . ', '
                    . var_export($interface, true) . ', ' . var_export($concrete, true) . ");\n";
            }
        }
        foreach ($graph->contextualBindings() as $consumer => $bindings) {
            foreach ($bindings as $dependency => $binding) {
                $expression = self::contextualExpression($binding);
                if ($expression !== null) {
                    $source .= '        $runtime->getRepository()->setContextualBinding('
                        . var_export($consumer, true) . ', ' . var_export($dependency, true) . ', ' . $expression . ");\n";
                }
            }
        }

        return $source;
    }
}
