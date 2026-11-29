<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Internal;

use Closure;
use InvalidArgumentException;
use ReflectionClass;
use ReflectionEnum;
use ReflectionException;
use ReflectionFunction;
use ReflectionMethod;
use Throwable;
use UnitEnum;

/** Utility class for managing reflection operations with bounded caches. */
final class ReflectionResource
{
    private const int DEFAULT_CACHE_LIMIT = 2048;

    private static int $cacheLimit = self::DEFAULT_CACHE_LIMIT;

    /**
     * @phpstan-var array{
     *   classes: array<string, ReflectionClass<object>>,
     *   enums: array<string, ReflectionEnum<UnitEnum>>,
     *   functions: array<string, ReflectionFunction>,
     *   methods: array<string, ReflectionMethod>
     * }
     * @psalm-var array{classes: array<string, ReflectionClass<object>>, enums: array<string, ReflectionEnum>, functions: array<string, ReflectionFunction>, methods: array<string, ReflectionMethod>}
     */
    private static array $reflectionCache = [
        'classes' => [],
        'enums' => [],
        'functions' => [],
        'methods' => [],
    ];

    /**
     * Expose the configured bound and per-category counts of retained reflection metadata.
     *
     * @return array{limit:int,classes:int,enums:int,functions:int,methods:int,total:int}
     * @internal
     */
    public static function cacheStats(): array
    {
        $classes = count(self::$reflectionCache['classes']);
        $enums = count(self::$reflectionCache['enums']);
        $functions = count(self::$reflectionCache['functions']);
        $methods = count(self::$reflectionCache['methods']);

        return [
            'limit' => self::$cacheLimit,
            'classes' => $classes,
            'enums' => $enums,
            'functions' => $functions,
            'methods' => $methods,
            'total' => $classes + $enums + $functions + $methods,
        ];
    }

    /**
     * Release all cached reflection metadata.
     *
     * @internal
     */
    public static function clearCache(): void
    {
        self::$reflectionCache = [
            'classes' => [],
            'enums' => [],
            'functions' => [],
            'methods' => [],
        ];
    }

    /**
     * Normalize supported callable forms into cached function or method reflection metadata.
     *
     * @param callable|array<array-key, mixed>|string|object $callable
     * @throws InvalidArgumentException|ReflectionException
     */
    public static function getCallableReflection(
        callable|array|string|object $callable,
    ): ReflectionMethod|ReflectionFunction {
        if ($callable instanceof Closure) {
            return self::getFunctionReflection($callable);
        }
        if (is_string($callable)) {
            return self::resolveStringCallable($callable);
        }
        if (is_array($callable)) {
            if (count($callable) !== 2
                || !array_is_list($callable)
                || (!is_string($callable[0]) && !is_object($callable[0]))
                || !is_string($callable[1])
            ) {
                throw new InvalidArgumentException('Invalid callable provided.');
            }

            return self::resolveArrayCallable($callable[0], $callable[1]);
        }

        if (is_object($callable)) {
            return self::resolveObjectCallable($callable);
        }

        throw new InvalidArgumentException('Invalid callable provided.');
    }

    /**
     * Reuse bounded reflection metadata for a named class.
     *
     * @return ReflectionClass<object>
     * @throws \ReflectionException
     */
    public static function getClassReflection(string|object $class): ReflectionClass
    {
        $className = is_object($class) ? $class::class : $class;
        if (isset(self::$reflectionCache['classes'][$className])) {
            return self::$reflectionCache['classes'][$className];
        }
        if (!class_exists($className) && !interface_exists($className)) {
            throw new ReflectionException("Class '$className' not found.");
        }

        self::rememberCachedEntry(
            self::$reflectionCache['classes'],
            $className,
            new ReflectionClass($className),
        );

        return self::$reflectionCache['classes'][$className];
    }

    /**
     * Reuse bounded reflection metadata for a named enum.
     *
     * @phpstan-return ReflectionEnum<UnitEnum>
     * @psalm-return ReflectionEnum
     * @throws \ReflectionException
     */
    public static function getEnumReflection(string $enumName): ReflectionEnum
    {
        if (isset(self::$reflectionCache['enums'][$enumName])) {
            return self::$reflectionCache['enums'][$enumName];
        }
        if (!enum_exists($enumName)) {
            throw new ReflectionException("Enum '$enumName' not found.");
        }

        self::rememberCachedEntry(
            self::$reflectionCache['enums'],
            $enumName,
            new ReflectionEnum($enumName),
        );

        return self::$reflectionCache['enums'][$enumName];
    }

    /**
     * Reuse reflection metadata for named functions without retaining closure instances.
     * @throws \ReflectionException
     */
    public static function getFunctionReflection(string|Closure $function): ReflectionFunction
    {
        if ($function instanceof Closure) {
            // ReflectionFunction can retain the closure; a weak key does not make its value weak.
            return new ReflectionFunction($function);
        }

        if (!isset(self::$reflectionCache['functions'][$function])) {
            if (!function_exists($function)) {
                throw new ReflectionException("Function {$function}() does not exist");
            }
            self::rememberCachedEntry(
                self::$reflectionCache['functions'],
                $function,
                new ReflectionFunction($function),
            );
        }

        return self::$reflectionCache['functions'][$function];
    }

    /**
     * Dispatch class, enum, function or method reflection requests through bounded metadata caches.
     *
     * @param string|object|callable|array{0: object|string, 1: string} $subject
     * @phpstan-return ReflectionClass<object>|ReflectionEnum<UnitEnum>|ReflectionFunction|ReflectionMethod
     * @psalm-return ReflectionClass<object>|ReflectionEnum|ReflectionFunction|ReflectionMethod
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    public static function getReflection(
        string|object|array|callable $subject,
    ): ReflectionClass|ReflectionEnum|ReflectionFunction|ReflectionMethod {
        if ($subject instanceof Closure) {
            return self::getFunctionReflection($subject);
        }
        if (is_callable($subject) || is_array($subject)) {
            return self::getCallableReflection($subject);
        }

        $className = is_object($subject) ? $subject::class : $subject;
        if (enum_exists($className)) {
            return self::getEnumReflection($className);
        }
        if (class_exists($className) || interface_exists($className)) {
            return self::getClassReflection($subject);
        }
        if (is_string($subject) && function_exists($subject)) {
            return self::getFunctionReflection($subject);
        }

        throw new InvalidArgumentException('Invalid reflection subject.');
    }

    /**
     * Set the per-category metadata bound; non-positive values disable eviction.
     *
     * @internal
     */
    public static function setCacheLimit(int $limit): void
    {
        self::$cacheLimit = max(0, $limit);
        self::trimAllCachesIfNeeded();
    }

    /**
     * @template T
     * @param array<string, T> $cache
     */
    private static function evictOldestIfNeeded(array &$cache): void
    {
        if (self::$cacheLimit <= 0 || count($cache) < self::$cacheLimit) {
            return;
        }

        /** @var string $key */
        $key = array_key_first($cache);
        unset($cache[$key]);
    }

    /**
     * @template T
     * @param array<string, T> $cache
     * @param T $value
     */
    private static function rememberCachedEntry(array &$cache, string $key, mixed $value): void
    {
        if (!isset($cache[$key])) {
            self::evictOldestIfNeeded($cache);
        }
        $cache[$key] = $value;
    }

    /**
     * @param class-string|object $class
     * @throws \InvalidArgumentException
     */
    private static function rememberMethod(
        string $key,
        object|string $class,
        string $method,
    ): ReflectionMethod {
        if (!isset(self::$reflectionCache['methods'][$key])) {
            try {
                self::rememberCachedEntry(
                    self::$reflectionCache['methods'],
                    $key,
                    new ReflectionMethod($class, $method),
                );
            } catch (Throwable $exception) {
                throw new InvalidArgumentException($exception->getMessage(), 0, $exception);
            }
        }

        return self::$reflectionCache['methods'][$key];
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function resolveArrayCallable(object|string $class, string $method): ReflectionMethod
    {
        $className = is_object($class) ? $class::class : $class;
        $key = "$className::$method";
        if (isset(self::$reflectionCache['methods'][$key])) {
            return self::$reflectionCache['methods'][$key];
        }
        if (is_string($class) && !class_exists($class) && !interface_exists($class, false) && !trait_exists($class, false)) {
            throw new InvalidArgumentException("Method '$method' does not exist in class '$className'.");
        }
        if (!method_exists($class, $method)) {
            throw new InvalidArgumentException("Method '$method' does not exist in class '$className'.");
        }

        return self::rememberMethod($key, $class, $method);
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function resolveObjectCallable(object $callable): ReflectionMethod
    {
        $className = $callable::class;
        $key = "$className::__invoke";
        if (isset(self::$reflectionCache['methods'][$key])) {
            return self::$reflectionCache['methods'][$key];
        }
        if (!method_exists($callable, '__invoke')) {
            throw new InvalidArgumentException('Object does not have an __invoke method.');
        }

        return self::rememberMethod($key, $callable, '__invoke');
    }

    /**
     * @throws \InvalidArgumentException
     */
    private static function resolveStaticMethodCallable(string $callable): ReflectionMethod
    {
        $parts = explode('::', $callable, 2);
        if (count($parts) !== 2) {
            throw new InvalidArgumentException('Invalid callable provided.');
        }

        return self::resolveArrayCallable($parts[0], $parts[1]);
    }

    /**
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private static function resolveStringCallable(string $callable): ReflectionMethod|ReflectionFunction
    {
        if (function_exists($callable)) {
            return self::getFunctionReflection($callable);
        }
        if (str_contains($callable, '::')) {
            return self::resolveStaticMethodCallable($callable);
        }

        throw new InvalidArgumentException("Function or method '$callable' does not exist.");
    }

    private static function trimAllCachesIfNeeded(): void
    {
        self::trimBucket(self::$reflectionCache['classes']);
        self::trimBucket(self::$reflectionCache['enums']);
        self::trimBucket(self::$reflectionCache['functions']);
        self::trimBucket(self::$reflectionCache['methods']);
    }

    /**
     * @template T
     * @param array<string, T> $bucket
     */
    private static function trimBucket(array &$bucket): void
    {
        while (self::$cacheLimit > 0 && count($bucket) > self::$cacheLimit) {
            /** @var string $key */
            $key = array_key_first($bucket);
            unset($bucket[$key]);
        }
    }
}
