<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Exceptions\ContainerException;
use Psr\Container\ContainerInterface;

/**
 * @phpstan-import-type ServicePlan from StaticRuntimePlanner
 * @psalm-import-type ServicePlan from StaticRuntimePlanner
 * @internal
 */
final class StaticRuntimeDispatchRenderer
{
    /**
     * Render rejection of scoped construction outside an active execution scope.
     */
    public static function constructionGuard(LifetimeEnum $lifetime, ?string $id = null): string
    {
        if ($lifetime !== LifetimeEnum::Scoped) {
            return '';
        }

        $message = var_export(
            'Scoped entry \'' . ($id ?? '') . '\' requires an active scope.',
            true,
        );

        return "        if (\$scope->name === 'root') {\n"
            . "            throw new \\Infocyph\\InterMix\\Exceptions\\ContainerException({$message});\n"
            . "        }\n\n";
    }

    /**
     * Emit the guard around one generated construction method.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public static function guardMethod(string $method, int $slot, string $id, LifetimeEnum $lifetime): string
    {
        if ($lifetime !== LifetimeEnum::Scoped) {
            return $method;
        }

        $declaration = "    private function s{$slot}(): mixed\n";
        if (!str_starts_with($method, $declaration)) {
            throw new ContainerException("Unable to install scoped construction guard for compiled service '{$id}'.");
        }

        $exportedId = var_export($id, true);

        return "    private function s{$slot}Unguarded(): mixed\n" . substr($method, strlen($declaration))
            . $declaration
            . "    {\n"
            . "        if (\$this->compiledSingletonResolutionActive) {\n"
            . "            \$this->assertCompiledScopedResolution({$exportedId});\n"
            . "        }\n"
            . "        \$scope = (\$this->requiresCarrierLookup || \\Fiber::getCurrent() !== null) ? \$this->compiledScope() : \$this->scope;\n"
            . "        if (\$scope->hasSeeds && array_key_exists({$slot}, \$scope->seeds)) {\n"
            . "            return \$scope->seeds[{$slot}];\n"
            . "        }\n"
            . "        if (array_key_exists({$slot}, \$scope->resolved)) {\n"
            . "            return \$scope->resolved[{$slot}];\n"
            . "        }\n\n"
            . "        return \$this->constructCompiledScoped(\n"
            . "            \$scope,\n"
            . "            {$slot},\n"
            . "            {$exportedId},\n"
            . "            fn(): mixed => \$this->s{$slot}Unguarded(),\n"
            . "        );\n"
            . "    }\n\n";
    }

    /**
     * Emit native identifier dispatch with singleton capture tracking and fallback handling.
     *
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     */
    public static function renderGet(array $plans, array $slots, bool $guardCaptive): string
    {
        $source = "    /** {@inheritDoc} */\n    public function get(string \$id): mixed\n    {\n";
        $source .= "        return match (\$id) {\n";
        foreach ($plans as $rawId => $plan) {
            $id = (string) $rawId;
            if (self::isRuntimeSelfId($id)) {
                continue;
            }

            $call = '$this->s' . $slots[$id] . '()';
            if ($plan['lifetime'] === LifetimeEnum::Singleton) {
                $call = '$this->resolveCompiledSingleton(fn(): mixed => ' . $call . ')';
            } elseif ($plan['lifetime'] === LifetimeEnum::Scoped) {
                $slot = $slots[$id];
                $call = '(!$this->requiresCarrierLookup'
                    . ($guardCaptive ? ' && !$this->compiledSingletonResolutionActive' : '')
                    . ' && \\Fiber::getCurrent() === null)'
                    . ' ? ($this->scope->resolved[' . $slot . '] ?? ' . $call . ') : ' . $call;
            }
            $source .= '            ' . var_export($id, true) . ' => ' . $call . ",\n";
        }
        $source .= "            default => \$this->runtimeSelfOrFallback(\$id),\n";

        return $source . "        };\n    }\n\n";
    }

    /**
     * Emit declaration presence dispatch without constructing native services.
     *
     * @param array<int|string, ServicePlan> $plans
     */
    public static function renderHas(array $plans): string
    {
        $source = "    /** {@inheritDoc} */\n    public function has(string \$id): bool\n    {\n";
        $source .= "        return match (\$id) {\n";

        $ids = [];
        foreach (array_keys($plans) as $rawId) {
            $id = (string) $rawId;
            if (!self::isRuntimeSelfId($id)) {
                $ids[] = $id;
            }
        }
        if ($ids !== []) {
            $values = implode(', ', array_map(
                static fn(string $id): string => var_export($id, true),
                $ids,
            ));
            $source .= "            {$values} => true,\n";
        }
        $source .= "            default => \$this->runtimeSelfOrFallbackHas(\$id),\n";

        return $source . "        };\n    }\n\n";
    }

    /**
     * Detect singleton construction plans that require scoped-dependency capture checks.
     *
     * @param array<int|string, ServicePlan> $plans
     */
    public static function requiresCaptiveGuard(array $plans): bool
    {
        return array_any(
            $plans,
            static fn(array $plan): bool => $plan['lifetime'] === LifetimeEnum::Singleton
                && $plan['kind'] !== 'value',
        );
    }

    /**
     * Render scope-slot seed lookup with null preservation and optional singleton capture
     * enforcement.
     */
    public static function seedGuard(
        int $slot,
        LifetimeEnum $lifetime,
        ?string $id = null,
        bool $guardCaptive = true,
    ): string {
        if ($lifetime === LifetimeEnum::Scoped) {
            $source = "        \$scope = (\$this->requiresCarrierLookup || \\Fiber::getCurrent() !== null) ? \$this->compiledScope() : \$this->scope;\n";
            if ($guardCaptive) {
                $serviceId = var_export($id ?? '', true);
                $source .= "        if (\$this->compiledSingletonResolutionActive) {\n"
                    . "            \$this->assertCompiledScopedResolution({$serviceId});\n"
                    . "        }\n";
            }

            return $source
                . "        if (\$scope->hasSeeds && array_key_exists({$slot}, \$scope->seeds)) {\n"
                . "            return \$scope->seeds[{$slot}];\n"
                . "        }\n\n";
        }

        return "        if (\$this->requiresCarrierLookup) {\n"
            . "            \$scope = \$this->compiledScope();\n"
            . "            if (\$scope->hasSeeds && array_key_exists({$slot}, \$scope->seeds)) {\n"
            . "                return \$scope->seeds[{$slot}];\n"
            . "            }\n"
            . "        } elseif (\$this->scope->hasSeeds && array_key_exists({$slot}, \$this->scope->seeds)) {\n"
            . "            return \$this->scope->seeds[{$slot}];\n"
            . "        }\n\n";
    }

    private static function isRuntimeSelfId(string $id): bool
    {
        return $id === ContainerInterface::class || $id === RuntimeContainerInterface::class;
    }
}
