<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Remix;

/**
 * Proxy class for method chaining with the tap pattern.
 *
 * This class implements the "tap" pattern, allowing method calls to be
 * made on a target object while always returning the original target.
 * This enables fluent method chaining where intermediate operations
 * can be performed without breaking the chain.
 *
 * Commonly used in the tap() method of conditionable objects.
 * @api
 */
class TapProxy
{
    /**
     * Create a new TapProxy instance.
     *
     * @param mixed $target The target object to proxy method calls to.
     */
    public function __construct(public mixed $target) {}

    /**
     * Proxy a method call to the target, then return the target.
     */
    /**
     * Invoke the target for its side effect and return the target to preserve fluent chaining.
     *
     * @param array<int, mixed> $parameters
     */
    public function __call(string $method, array $parameters): mixed
    {
        $this->target->{$method}(...$parameters);

        return $this->target;
    }
}
