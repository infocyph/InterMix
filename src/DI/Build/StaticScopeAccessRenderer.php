<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Exceptions\ContainerException;

/**
 * @phpstan-import-type ServicePlan from StaticRuntimePlanner
 * @psalm-import-type ServicePlan from StaticRuntimePlanner
 * @internal
 */
final class StaticScopeAccessRenderer
{
    /**
     * Render rejection of scoped construction outside an active execution scope.
     */
    public function constructionGuard(LifetimeEnum $lifetime, ?string $id = null): string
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
    public function guardMethod(string $method, int $slot, string $id, LifetimeEnum $lifetime): string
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
     * Detect singleton construction plans that require scoped-dependency capture checks.
     *
     * @param array<int|string, ServicePlan> $plans
     */
    public function requiresCaptiveGuard(array $plans): bool
    {
        return array_any(
            $plans,
            fn(array $plan): bool => $plan['lifetime'] === LifetimeEnum::Singleton
                && $plan['kind'] !== 'value',
        );
    }

    /**
     * Render scope-slot seed lookup with null preservation and optional singleton capture
     * enforcement.
     */
    public function seedGuard(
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
}
