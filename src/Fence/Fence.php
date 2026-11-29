<?php

// src/Fence/Fence.php
declare(strict_types=1);

namespace Infocyph\InterMix\Fence;

use Infocyph\InterMix\Exceptions\LimitExceededException;
use Infocyph\InterMix\Exceptions\RequirementException;
use InvalidArgumentException;
use ReflectionClass;

trait Fence
{
    private const int REQUIREMENT_CACHE_LIMIT = 256;

    private const string SINGLE_SLOT = '__single';

    /** @var array<string, bool> */
    private static array $classExistsCache = [];

    /** @var array<string, bool> */
    private static array $extensionExistsCache = [];

    /** @var array<class-string, array<int|string, object>> */
    private static array $instances = [];

    /** @var array<class-string, int> */
    private static array $limitOverrides = [];

    /** Clear created instances without changing the runtime limit override. */
    final public static function clearInstances(): void
    {
        unset(self::$instances[static::class]);
    }

    /**
     * Get the number of instances created.
     *
     * @return int The number of instances created.
     */
    final public static function countInstances(): int
    {
        return count(self::$instances[static::class] ?? []);
    }

    /**
     * Returns an array of all the instances created so far.
     *
     * The keys of the returned array are the keys used to store the instances,
     * and the values are the instances themselves.
     *
     * @return array<int|string, object>
     */
    final public static function getInstances(): array
    {
        return self::$instances[static::class] ?? [];
    }

    /**
     * Returns an array of the keys used to store the instances.
     *
     * If the class using this trait has `FENCE_KEYED = false`, this will be
     * an array with a single element `__single`.  Otherwise, this will be an
     * array of the strings used as the first argument to `instance()`.
     * @return array<int, string>
     */
    final public static function getKeys(): array
    {
        return array_map(strval(...), array_keys(self::$instances[static::class] ?? []));
    }

    /**
     * Checks if an instance already exists for the given key.
     *
     * If the class is keyed, the key is required and the check is done
     * against that key.  Otherwise, the check is done against the
     * special key '__single'.
     *
     * @return bool true if an instance exists for the given key
     */
    final public static function hasInstance(?string $key = 'default'): bool
    {
        return isset(self::$instances[static::class][self::slotFor($key)]);
    }

    /**
     * Get or create an instance.
     *
     * Consumer constants may select keyed instances and an instance limit;
     * otherwise keyed storage and an unlimited count are used. The concrete class must have
     * no required constructor arguments; native visibility rules still apply.
     *
     * @param array{extensions?: array<int, string>, classes?: array<int, string>}|null $constraints ['extensions'=>[], 'classes'=>[]]
     * @throws \Infocyph\InterMix\Exceptions\LimitExceededException
     * @throws \Infocyph\InterMix\Exceptions\RequirementException
     * @throws \InvalidArgumentException
     * @throws \ArgumentCountError
     * @throws \ReflectionException
     */
    final public static function instance(
        ?string $key = 'default',
        ?array $constraints = null,
    ): static {
        $class = static::class;
        $slot = self::slotFor($key);

        // Fast path – instance already exists
        if (isset(self::$instances[$class][$slot])) {
            /** @var static $instance */
            $instance = self::$instances[$class][$slot];

            return $instance;
        }

        self::checkRequirements($constraints);

        $limit = self::getLimit();
        if (count(self::$instances[$class] ?? []) >= $limit) {
            throw new LimitExceededException(
                'Instance limit of ' . $limit . ' exceeded for ' . static::class,
            );
        }

        $constructor = new ReflectionClass($class)->getConstructor();
        if ($constructor !== null && $constructor->getNumberOfRequiredParameters() > 0) {
            throw new \ArgumentCountError("Fence requires a zero-argument constructor for {$class}.");
        }
        $created = new $class();
        self::$instances[$class][$slot] = $created;

        return $created;
    }

    /** Reset created instances and restore the class-declared limit. */
    final public static function reset(): void
    {
        unset(self::$instances[static::class], self::$limitOverrides[static::class]);
    }

    /**
     * Override the limit for this class at runtime.
     *
     * @param int $n must be >= 1
     * @throws \InvalidArgumentException
     */
    final public static function setLimit(int $n): void
    {
        if ($n < 1) {
            throw new InvalidArgumentException('Limit must be at least 1');
        }
        self::$limitOverrides[static::class] = $n;
    }

    /**
     * Verifies that the class instance can be created given the requirements.
     *
     * Runtime validation intentionally accepts a broad shape here because callers
     * may bypass PHPDoc and provide malformed requirement arrays.
     *
     * @param array{extensions?: mixed, classes?: mixed}|null $c
     * @throws \Infocyph\InterMix\Exceptions\RequirementException
     * @throws \InvalidArgumentException
     */
    private static function checkRequirements(?array $c): void
    {
        if ($c === null) {
            return;
        }

        $extensions = self::normalizeRequirements($c['extensions'] ?? [], 'extensions');
        $classes = self::normalizeRequirements($c['classes'] ?? [], 'classes');
        if ($extensions === [] && $classes === []) {
            return;
        }

        $missingE = self::findMissingExtensions($extensions);
        $missingC = self::findMissingClasses($classes);

        if ($missingE === [] && $missingC === []) {
            return;
        }

        throw new RequirementException(
            'Requirements not met: ' . self::formatMissingRequirements($missingE, $missingC),
        );
    }

    /**
     * @param array<string, bool> $cache
     */
    private static function evictRequirementCacheEntryIfNeeded(array &$cache): void
    {
        if (count($cache) >= self::REQUIREMENT_CACHE_LIMIT) {
            unset($cache[array_key_first($cache)]);
        }
    }

    /**
     * @param array<int, string> $required
     * @return array<int, string>
     */
    private static function findMissingClasses(array $required): array
    {
        $missing = [];

        foreach ($required as $class) {
            if ($class === '') {
                continue;
            }

            if (!isset(self::$classExistsCache[$class]) && class_exists($class)) {
                self::evictRequirementCacheEntryIfNeeded(self::$classExistsCache);
                self::$classExistsCache[$class] = true;
            }
            if (!isset(self::$classExistsCache[$class])) {
                $missing[] = $class;
            }
        }

        return $missing;
    }

    /**
     * @param array<int, string> $required
     * @return array<int, string>
     */
    private static function findMissingExtensions(array $required): array
    {
        $missing = [];

        foreach ($required as $extension) {
            if ($extension === '') {
                continue;
            }

            $cacheKey = strtolower($extension);
            if (!isset(self::$extensionExistsCache[$cacheKey]) && extension_loaded($extension)) {
                self::evictRequirementCacheEntryIfNeeded(self::$extensionExistsCache);
                self::$extensionExistsCache[$cacheKey] = true;
            }
            if (!isset(self::$extensionExistsCache[$cacheKey])) {
                $missing[] = $extension;
            }
        }

        return $missing;
    }

    /**
     * @param array<int, string> $missingE
     * @param array<int, string> $missingC
     */
    private static function formatMissingRequirements(array $missingE, array $missingC): string
    {
        $parts = [];
        if ($missingE !== []) {
            $parts[] = 'Extensions not loaded: ' . implode(', ', $missingE);
        }
        if ($missingC !== []) {
            $parts[] = 'Classes not found: ' . implode(', ', $missingC);
        }

        return implode('; ', $parts);
    }

    /**
     * Returns the instance limit for the current class.
     * @throws \InvalidArgumentException
     */
    private static function getLimit(): int
    {
        $className = static::class;
        if (isset(self::$limitOverrides[$className])) {
            return self::$limitOverrides[$className];
        }
        if (!defined("$className::FENCE_LIMIT")) {
            return PHP_INT_MAX;
        }

        $declaredLimit = constant("$className::FENCE_LIMIT");
        if (!is_int($declaredLimit)) {
            throw new InvalidArgumentException('Declared FENCE_LIMIT must be an integer.');
        }
        if ($declaredLimit < 1) {
            throw new InvalidArgumentException('Declared FENCE_LIMIT must be at least 1.');
        }

        return $declaredLimit;
    }

    private static function isKeyed(): bool
    {
        $className = static::class;
        if (defined("$className::FENCE_KEYED")) {
            return (bool) constant("$className::FENCE_KEYED");
        }

        return true;
    }

    /**
     * @return array<int, string>
     * @throws \InvalidArgumentException
     */
    private static function normalizeRequirements(mixed $requirements, string $key): array
    {
        if (!is_array($requirements)) {
            throw new InvalidArgumentException("Fence requirement '{$key}' must be an array of strings.");
        }

        $normalized = [];
        foreach ($requirements as $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException("Fence requirement '{$key}' must be an array of strings.");
            }
            $normalized[] = $value;
        }

        return $normalized;
    }

    private static function slotFor(?string $key): string
    {
        return self::isKeyed()
            ? ($key ?? 'default')
            : self::SINGLE_SLOT;
    }
}
