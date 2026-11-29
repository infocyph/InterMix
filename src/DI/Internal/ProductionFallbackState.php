<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Infocyph\InterMix\Exceptions\ContainerException;
use Throwable;

/** @internal */
final class ProductionFallbackState
{
    /**
     * Snapshot fallback declarations once before native bridges replace them.
     *
     * @param array<int, string> $compiledIds
     * @param array<string, array{exists: bool, definition: mixed, lifetime: \Infocyph\InterMix\DI\Support\LifetimeEnum, tags: array<int, string>}> $existing
     * @return array<string, array{exists: bool, definition: mixed, lifetime: \Infocyph\InterMix\DI\Support\LifetimeEnum, tags: array<int, string>}>
     */
    public static function captureDefinitions(ConfigurationContainer $fallback, array $compiledIds, array $existing): array
    {
        $repository = $fallback->getRepository();
        foreach ($compiledIds as $id) {
            if (isset($existing[$id])) {
                continue;
            }

            $exists = $repository->hasFunctionReference($id);
            $meta = $repository->getDefinitionMeta($id);
            $existing[$id] = [
                'exists' => $exists,
                'definition' => $exists ? $repository->getFunctionDefinition($id) : null,
                'lifetime' => $meta['lifetime'],
                'tags' => $meta['tags'],
            ];
        }

        return $existing;
    }

    /**
     * Restore bridge-owned declarations while preserving explicit fallback overrides.
     *
     * @param array<string, array{exists: bool, definition: mixed, lifetime: \Infocyph\InterMix\DI\Support\LifetimeEnum, tags: array<int, string>}> $snapshots
     * @param array<string, mixed> $bridges
     * @return array<string, true>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    public static function restoreDefinitions(ConfigurationContainer $fallback, array $snapshots, array $bridges): array
    {
        $overridden = [];
        $repository = $fallback->getRepository();
        foreach ($snapshots as $id => $snapshot) {
            if (($bridges[$id] ?? null) !== $repository->getFunctionDefinition($id)) {
                $overridden[$id] = true;

                continue;
            }
            if (!$snapshot['exists']) {
                $fallback->unbind($id);

                continue;
            }

            $fallback->bind(
                $id,
                $snapshot['definition'],
                $snapshot['lifetime'],
                $snapshot['tags'],
            );
        }

        return $overridden;
    }

    /**
     * Mirror active scope ancestry into a late fallback while keeping native seeds out of it.
     *
     * @param array<int, string> $compiledIds
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public static function synchronizeScopes(ConfigurationContainer $fallback, ScopeState $current, array $compiledIds): void
    {
        if ($current->name === 'root' || $fallback->getRepository()->getScope() !== 'root') {
            return;
        }
        $compiled = array_fill_keys($compiledIds, true);
        $scopes = [];
        for ($scope = $current; $scope->parent instanceof ScopeState; $scope = $scope->parent) {
            $scopes[] = $scope;
        }

        try {
            foreach (array_reverse($scopes) as $scope) {
                $fallback->enterScope($scope->name, array_diff_key($scope->rawSeeds, $compiled));
            }
        } catch (Throwable $throwable) {
            throw new ContainerException('Unable to synchronize production fallback scope state.', previous: $throwable);
        }
    }

    /**
     * Copy cached native results into fallback state without overwriting explicit overrides.
     *
     * @param array<string, true> $overridden
     * @param array<string, mixed> $singletons
     * @param array<int, string> $ids
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public static function transferCompiledState(
        ConfigurationContainer $fallback,
        array $overridden,
        array $singletons,
        array $ids,
        ScopeState $current,
    ): void {
        $repository = $fallback->getRepository();
        foreach ($singletons as $id => $value) {
            if (isset($overridden[$id])) {
                continue;
            }
            $repository->setResolved($id, $value);
            $repository->markResolved($id);
        }

        for ($scope = $current; $scope instanceof ScopeState; $scope = $scope->parent) {
            foreach ($scope->resolved as $slot => $value) {
                $id = $ids[$slot] ?? null;
                if (!is_string($id) || isset($overridden[$id])) {
                    continue;
                }
                $repository->setResolvedScoped($scope->name, $id, $value);
                $repository->markResolved($id);
            }
        }
    }
}
