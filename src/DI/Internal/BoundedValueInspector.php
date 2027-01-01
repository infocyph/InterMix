<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Infocyph\InterMix\Exceptions\ContainerException;
use ReflectionReference;

/** @internal */
final class BoundedValueInspector
{
    public const int DEFAULT_MAX_DEPTH = 64;

    public const int DEFAULT_MAX_VALUES = 100_000;

    public const int LITERAL_MAX_DEPTH = 1024;

    /**
     * Accept only scalar, null and bounded nested arrays suitable for persistent value caching.
     */
    public static function isScalarNullArray(
        mixed $value,
        int $maxDepth = self::DEFAULT_MAX_DEPTH,
        int $maxValues = self::DEFAULT_MAX_VALUES,
        ?int $maxStringBytes = null,
        bool $allowReferences = true,
    ): bool {
        if ($maxDepth < 0 || $maxValues < 1 || ($maxStringBytes !== null && $maxStringBytes < 0)) {
            return false;
        }

        $visited = 0;
        $activeReferences = [];

        $budget = ['depth' => $maxDepth, 'values' => $maxValues, 'bytes' => $maxStringBytes, 'references' => $allowReferences];

        return self::inspect($value, 0, $visited, $activeReferences, $budget);
    }

    /**
     * @template TKey of array-key
     * @param array<TKey, mixed> $values
     * @return array<TKey, mixed>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public static function snapshot(array $values, string $label, int $maxDepth = self::DEFAULT_MAX_DEPTH): array
    {
        $activeReferences = [];
        $visited = 0;

        return self::snapshotLevel($values, $label, 0, $maxDepth, $activeReferences, $visited);
    }

    /**
     * @param array<string, bool> $activeReferences
     * @param array{depth: int, values: int, bytes: int|null, references: bool} $budget
     */
    private static function inspect(
        mixed $value,
        int $depth,
        int &$visited,
        array &$activeReferences,
        array &$budget,
    ): bool {
        if (++$visited > $budget['values']) {
            return false;
        }
        if ($value === null || is_scalar($value)) {
            return !is_string($value) || $budget['bytes'] === null || ($budget['bytes'] -= strlen($value)) >= 0;
        }
        if (!is_array($value) || $depth > $budget['depth']) {
            return false;
        }

        return array_all(
            $value,
            static function (mixed $item, int|string $key) use (
                $value,
                $depth,
                &$visited,
                &$activeReferences,
                &$budget,
            ): bool {
                return self::inspectElement($value, $key, $item, $depth + 1, $visited, $activeReferences, $budget);
            },
        );
    }

    /**
     * @param array<array-key, mixed> $container
     * @param array<string, bool> $activeReferences
     * @param array{depth: int, values: int, bytes: int|null, references: bool} $budget
     */
    private static function inspectElement(
        array $container,
        int|string $key,
        mixed $item,
        int $depth,
        int &$visited,
        array &$activeReferences,
        array &$budget,
    ): bool {
        if (is_string($key) && $budget['bytes'] !== null && ($budget['bytes'] -= strlen($key)) < 0) {
            return false;
        }
        $referenceId = is_array($item) || !$budget['references']
            ? ReflectionReference::fromArrayElement($container, $key)?->getId()
            : null;
        if ($referenceId === null) {
            return self::inspect($item, $depth, $visited, $activeReferences, $budget);
        }
        if (!$budget['references'] || isset($activeReferences[$referenceId])) {
            return false;
        }

        $activeReferences[$referenceId] = true;
        $safe = self::inspect($item, $depth, $visited, $activeReferences, $budget);
        unset($activeReferences[$referenceId]);

        return $safe;
    }

    /**
     * @template TKey of array-key
     * @param array<TKey, mixed> $values
     * @param array<string, true> $activeReferences
     * @return array<TKey, mixed>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private static function snapshotLevel(
        array $values,
        string $label,
        int $depth,
        int $maxDepth,
        array &$activeReferences,
        int &$visited,
    ): array {
        if ($depth > $maxDepth) {
            throw new ContainerException("{$label} exceed the maximum nesting depth.");
        }

        $snapshot = [];
        foreach ($values as $key => $value) {
            if (++$visited > self::DEFAULT_MAX_VALUES) {
                throw new ContainerException("{$label} exceed the maximum value budget.");
            }
            if (!is_array($value)) {
                $snapshot[$key] = $value;

                continue;
            }

            $reference = ReflectionReference::fromArrayElement($values, $key);
            $referenceId = $reference?->getId();
            if ($referenceId !== null && isset($activeReferences[$referenceId])) {
                throw new ContainerException("{$label} contain a cyclic array reference.");
            }
            if ($referenceId !== null) {
                $activeReferences[$referenceId] = true;
            }

            $snapshot[$key] = self::snapshotLevel(
                $value,
                $label,
                $depth + 1,
                $maxDepth,
                $activeReferences,
                $visited,
            );

            unset($activeReferences[$referenceId ?? '']);
        }

        return $snapshot;
    }
}
