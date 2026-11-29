<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Closure;
use Fiber;
use Throwable;
use WeakMap;
use WeakReference;

/**
 * Detects the current physical execution carrier only.
 *
 * Carrier identity isolates independent Fibers/coroutines; it is deliberately
 * separate from the logical DI scope identity represented by ScopeContext.
 *
 * @internal
 */
final class ExecutionContext
{
    private static ?Closure $coroutineContextResolver = null;

    private static ?Closure $coroutineIdResolver = null;

    private static ?string $coroutinePrefix = null;

    private static bool $coroutineResolverInitialized = false;

    /** @var WeakMap<object, string>|null Physical carrier identities, independent of Fiber value types. */
    private static ?WeakMap $fiberCarrierIds = null;

    private static ?string $lastObjectCarrierId = null;

    /** @var WeakReference<object>|null */
    private static ?WeakReference $lastObjectCarrierReference = null;

    private static int $nextFiberCarrierId = 0;

    private static int $nextObjectCarrierId = 0;

    /** @var WeakMap<object, string>|null */
    private static ?WeakMap $objectCarrierIds = null;

    /**
     * Return a stable live-carrier identity, or null for ordinary sequential execution; Fibers are
     * held weakly.
     */
    public static function id(): ?string
    {
        $fiber = Fiber::getCurrent();
        if ($fiber instanceof Fiber) {
            $ids = self::$fiberCarrierIds ??= new WeakMap();

            return $ids[$fiber] ??= 'fiber:' . ++self::$nextFiberCarrierId;
        }

        if (!self::$coroutineResolverInitialized) {
            self::initializeCoroutineResolver();
        }

        $getCid = self::$coroutineIdResolver;
        $prefix = self::$coroutinePrefix;
        if (!$getCid instanceof Closure || $prefix === null) {
            return null;
        }

        $id = $getCid();
        if (!is_int($id) || $id < 0) {
            return null;
        }

        $getContext = self::$coroutineContextResolver;
        if ($getContext instanceof Closure) {
            try {
                $context = $getContext($id);
            } catch (Throwable) {
                $context = null;
            }

            if (is_object($context)) {
                return self::objectCarrierId($context, $prefix . 'object:');
            }
        }

        return $prefix . $id;
    }

    /** Whether the process supports native coroutine identity resolution. */
    public static function nativeCoroutinesAvailable(): bool
    {
        if (!self::$coroutineResolverInitialized) {
            self::initializeCoroutineResolver();
        }

        return self::$coroutineIdResolver !== null;
    }

    private static function initializeCoroutineResolver(): void
    {
        self::$coroutineResolverInitialized = true;

        foreach ([
            ['Swoole' . '\\Coroutine', 'swoole:'],
            ['OpenSwoole' . '\\Coroutine', 'openswoole:'],
        ] as [$class, $prefix]) {
            if (!class_exists($class, false)) {
                continue;
            }

            /** @var callable(): mixed $getCid */
            $getCid = [$class, 'getCid'];
            self::$coroutineIdResolver = Closure::fromCallable($getCid);
            self::$coroutinePrefix = $prefix;

            /** @var array{class-string, string} $getContext */
            $getContext = [$class, 'getContext'];
            if (is_callable($getContext)) {
                self::$coroutineContextResolver = Closure::fromCallable($getContext);
            }

            return;
        }
    }

    private static function objectCarrierId(object $carrier, string $prefix): string
    {
        $lastCarrier = self::$lastObjectCarrierReference?->get();
        if ($lastCarrier === $carrier && self::$lastObjectCarrierId !== null) {
            return self::$lastObjectCarrierId;
        }

        $ids = self::$objectCarrierIds ??= new WeakMap();
        $id = $ids[$carrier] ?? null;
        if (!is_string($id)) {
            $id = $prefix . ++self::$nextObjectCarrierId;
            $ids[$carrier] = $id;
        }

        self::$lastObjectCarrierReference = WeakReference::create($carrier);
        self::$lastObjectCarrierId = $id;

        return $id;
    }
}
