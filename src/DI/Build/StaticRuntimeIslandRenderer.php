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
     * Render direct method dispatch or the shared runtime bridge for unsupported reflection work.
     *
     * @param array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool} $method
     * @param array<int|string, int> $slots
     */
    public function methodExpression(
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
    public function propertyStatements(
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
}
