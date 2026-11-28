<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Infocyph\InterMix\DI\ScopeContext;
use Infocyph\InterMix\Exceptions\ContainerException;

/** @internal */
final readonly class CapturedScopeContext implements ScopeContext
{
    /**
     * Retain an owner-bound handle to an active shared logical scope.
     */
    public function __construct(
        private object $owner,
        private LogicalScopeState $scope,
    ) {}

    private function __clone(): void {}

    /**
     * Reject serialization because scope ownership and values are process-local.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function __serialize(): array
    {
        throw new ContainerException('Scope contexts are process-local and cannot be serialized.');
    }

    /**
     * Reject deserialization because scope handles cannot be reconstructed across processes.
     *
     * @param array<array-key, mixed> $data
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function __unserialize(array $data): void
    {
        throw new ContainerException('Scope contexts are process-local and cannot be unserialized.');
    }

    /**
     * Reject a different owner before exposing the captured logical frame.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function unwrap(object $owner): LogicalScopeState
    {
        if ($this->owner !== $owner) {
            throw new ContainerException('Scope context belongs to a different container.');
        }

        return $this->scope;
    }
}
