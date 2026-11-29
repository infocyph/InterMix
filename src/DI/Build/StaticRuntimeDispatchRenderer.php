<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Psr\Container\ContainerInterface;

/**
 * @phpstan-import-type ServicePlan from StaticRuntimePlanner
 * @psalm-import-type ServicePlan from StaticRuntimePlanner
 * @internal
 */
final class StaticRuntimeDispatchRenderer
{
    /**
     * Emit native identifier dispatch with singleton capture tracking and fallback handling.
     *
     * @param array<int|string, ServicePlan> $plans
     * @param array<int|string, int> $slots
     */
    public function renderGet(array $plans, array $slots, bool $guardCaptive): string
    {
        $source = "    /** {@inheritDoc} */\n    public function get(string \$id): mixed\n    {\n";
        $source .= "        return match (\$id) {\n";
        foreach ($plans as $rawId => $plan) {
            $id = (string) $rawId;
            if ($this->isRuntimeSelfId($id)) {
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
    public function renderHas(array $plans): string
    {
        $source = "    /** {@inheritDoc} */\n    public function has(string \$id): bool\n    {\n";
        $source .= "        return match (\$id) {\n";

        $ids = [];
        foreach (array_keys($plans) as $rawId) {
            $id = (string) $rawId;
            if (!$this->isRuntimeSelfId($id)) {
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

    private function isRuntimeSelfId(string $id): bool
    {
        return $id === ContainerInterface::class || $id === RuntimeContainerInterface::class;
    }
}
