<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Infocyph\InterMix\DI\ScopeContext;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Exceptions\ScopeCleanupException;
use stdClass;

/**
 * Carrier-local activation and shared logical scope storage for compiled runtimes.
 *
 * @internal
 */
final class ProductionScopeStore
{
    private const string ROOT_CONTEXT = "\0intermix.production.root";

    private const string SEQUENTIAL_CONSTRUCTION_CONTEXT = "\0intermix.production.sequential";

    private ?object $owner = null;

    private bool $rootContextActive = false;

    /** @var array<string, ProductionExecutionScopeState> */
    private array $states = [];

    /**
     * Identify the current carrier, including the sequential carrier after scope propagation.
     */
    public function activeContext(): ?string
    {
        $context = ExecutionContext::id();
        if ($context !== null) {
            return $context;
        }

        return $this->rootContextActive ? self::ROOT_CONTEXT : null;
    }

    /**
     * Reject foreign or stale handles and iteration outside the handle's active carrier scope.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function assertCurrent(ScopeContext $scopeContext): void
    {
        [$scope] = $this->unwrap($scopeContext);
        $context = $this->activeContext();
        $state = $context === null ? null : ($this->states[$context] ?? null);
        if ($scope->closed
            || !$state instanceof ProductionExecutionScopeState
            || $state->current !== $scope
        ) {
            throw new ContainerException(
                'Tagged iterator scope is no longer active on the current execution carrier.',
            );
        }
    }

    /**
     * Borrow an active logical scope only when the receiving carrier has no active scope.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function attach(ScopeState $scope, ScopeState $sequentialScope): string
    {
        if ($scope->closed) {
            throw new ContainerException('Scope context is no longer active.');
        }
        if ($scope->draining) {
            throw new ContainerException('Scope context is draining and cannot accept new attachments.');
        }

        $context = ExecutionContext::id();
        if ($context === null) {
            if ($this->rootContextActive || $sequentialScope->name !== 'root') {
                throw new ContainerException(
                    'Cannot attach a scope context while this execution carrier already has an active scope.',
                );
            }
            $context = self::ROOT_CONTEXT;
            $this->rootContextActive = true;
        }

        $state = $this->states[$context] ??= new ProductionExecutionScopeState();
        if ($state->current instanceof ScopeState || $state->attachedScope instanceof ScopeState) {
            throw new ContainerException('Cannot attach a scope context while this execution carrier already has an active scope.');
        }

        ++$scope->attachments;
        $state->current = $scope;
        $state->attachedScope = $scope;

        return $context;
    }

    /**
     * Create an owner-bound scope handle and promote sequential state when sharing first becomes
     * necessary.
     *
     * @return array{ProductionCapturedScopeContext, ScopeState}
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function capture(ScopeState $sequentialScope, ?ScopeContext $fallbackContext): array
    {
        $context = ExecutionContext::id();
        if ($context === null && !$this->rootContextActive) {
            if ($sequentialScope->name === 'root') {
                throw new ContainerException('Cannot capture a scope context without an active scope.');
            }

            $state = new ProductionExecutionScopeState();
            $state->current = $sequentialScope;
            $this->states[self::ROOT_CONTEXT] = $state;
            $this->rootContextActive = true;
            $context = self::ROOT_CONTEXT;
            $sequentialScope = new ScopeState('root');
        } elseif ($context === null) {
            $context = self::ROOT_CONTEXT;
        }

        $scope = $this->states[$context]->current ?? null;
        if (!$scope instanceof ScopeState || $scope->name === 'root' || $scope->closed) {
            throw new ContainerException('Cannot capture a scope context without an active scope.');
        }

        $scope->retained = true;

        return [
            new ProductionCapturedScopeContext($this->owner(), $scope, $fallbackContext),
            $sequentialScope,
        ];
    }

    /**
     * Cache a slot's value while rejecting construction already claimed by another carrier.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function constructScoped(ScopeState $scope, int $slot, string $id, callable $resolver): mixed
    {
        $carrier = $this->activeContext() ?? self::SEQUENTIAL_CONSTRUCTION_CONTEXT;
        $constructingCarrier = $scope->constructing[$slot] ?? null;
        if ($constructingCarrier !== null) {
            if ($constructingCarrier === $carrier) {
                return $resolver();
            }

            throw new ContainerException(
                "Scoped service '{$id}' is already being constructed by another execution carrier in scope '{$scope->name}'.",
            );
        }

        $scope->constructing[$slot] = $carrier;

        try {
            return $scope->resolved[$slot] = $resolver();
        } finally {
            if ($scope->constructing[$slot] === $carrier) {
                unset($scope->constructing[$slot]);
            }
        }
    }

    /**
     * Select carrier-local scope state, using the supplied frame for unshared sequential execution.
     */
    public function current(ScopeState $sequentialScope): ScopeState
    {
        $context = $this->activeContext();
        if ($context === null) {
            return $sequentialScope;
        }

        $state = $this->states[$context] ??= new ProductionExecutionScopeState();

        return $state->current ??= new ScopeState('root');
    }

    /**
     * Close nested scopes before releasing the borrowed frame and its attachment count.
     *
     * @param callable(ScopeState): void $beforeClose
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function detach(string $context, ScopeState $scope, callable $beforeClose): void
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ProductionExecutionScopeState || $state->attachedScope !== $scope) {
            return;
        }

        while ($state->current instanceof ScopeState && $state->current !== $scope) {
            $this->closeContextScope($context, $beforeClose);
            $state = $this->states[$context] ?? null;
            if (!$state instanceof ProductionExecutionScopeState) {
                return;
            }
        }

        $scope->attachments = max(0, $scope->attachments - 1);
        unset($this->states[$context]);
        $this->finishContext($context);
    }

    /**
     * Push a carrier-local frame with slot and identifier seeds, rejecting duplicate active names.
     *
     * @param array<int, mixed> $seeds
     * @param array<int|string, mixed> $rawSeeds
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function enter(string $context, string $scope, array $seeds, array $rawSeeds): void
    {
        $state = $this->states[$context] ??= new ProductionExecutionScopeState();
        $current = $state->current ??= new ScopeState('root');
        if ($scope === 'root' || $current->contains($scope)) {
            throw new ContainerException("Scope \"{$scope}\" is already active.");
        }

        $state->current = new ScopeState($scope, $current, $seeds, $rawSeeds);
    }

    /**
     * Detect other carriers and scope attachments that make configuration mutation unsafe.
     */
    public function hasConcurrentActivity(?string $currentContext): bool
    {
        foreach ($this->states as $context => $state) {
            if ($context !== $currentContext || $state->attachedScope instanceof ScopeState) {
                return true;
            }

            for ($scope = $state->current; $scope instanceof ScopeState; $scope = $scope->parent) {
                if ($scope->attachments > 0) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Check whether any propagated carrier state remains after cleanup.
     */
    public function isEmpty(): bool
    {
        return $this->states === [];
    }

    /**
     * Run cleanup and close the current frame while enforcing scope ownership.
     *
     * @param callable(ScopeState): void $beforeClose
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function leaveCurrent(ScopeState $sequentialScope, callable $beforeClose): ScopeState
    {
        $context = $this->activeContext();
        if ($context === null) {
            return $this->closeSequentialScope($sequentialScope, $beforeClose);
        }

        $this->closeContextScope($context, $beforeClose);

        return $sequentialScope;
    }

    /**
     * Drain the current carrier and retain bounded cleanup errors without discarding their total
     * count.
     *
     * @param callable(ScopeState): void $beforeClose
     * @param list<\Throwable> $failures
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function resetCurrent(
        ScopeState $sequentialScope,
        callable $beforeClose,
        array &$failures,
        int &$failureCount,
    ): ScopeState {
        $context = $this->activeContext();
        if ($context === null) {
            return $this->resetSequential($sequentialScope, $beforeClose, $failures, $failureCount);
        }

        $state = $this->states[$context] ?? null;
        if (!$state instanceof ProductionExecutionScopeState || !$state->current instanceof ScopeState) {
            return $sequentialScope;
        }

        if ($state->attachedScope instanceof ScopeState) {
            $this->resetAttached($context, $state, $beforeClose, $failures, $failureCount);

            return $sequentialScope;
        }

        $this->resetOwnedContext($context, $beforeClose, $failures, $failureCount);

        return $sequentialScope;
    }

    /**
     * Validate container ownership before exposing the native scope and optional fallback handle.
     *
     * @return array{ScopeState, ScopeContext|null}
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function unwrap(ScopeContext $scopeContext): array
    {
        if (!$scopeContext instanceof ProductionCapturedScopeContext) {
            throw new ContainerException('Scope context belongs to a different container.');
        }

        return $scopeContext->unwrap($this->owner());
    }

    /**
     * @param list<\Throwable> $failures
     */
    private function appendCleanupFailure(
        ScopeCleanupException $failure,
        array &$failures,
        int &$failureCount,
    ): void {
        $failureCount += $failure->cleanupFailureCount;
        foreach ($failure->cleanupFailures as $cleanupFailure) {
            if (count($failures) >= 32) {
                break;
            }
            $failures[] = $cleanupFailure;
        }
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function assertNoAttachments(ScopeState $scope): void
    {
        if ($scope->attachments > 0) {
            $scope->draining = true;

            throw new ContainerException('Cannot leave a scope while child execution carriers are still attached.');
        }
    }

    private function close(ScopeState $scope): void
    {
        $scope->closed = true;
        $scope->constructing = [];
        if (!$scope->retained) {
            return;
        }

        $scope->draining = false;
        $scope->parent = null;
        $scope->rawSeeds = [];
        $scope->resolved = [];
        $scope->returned = [];
        $scope->seeds = [];
    }

    /**
     * @param callable(ScopeState): void $beforeClose
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function closeContextScope(string $context, callable $beforeClose): void
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ProductionExecutionScopeState) {
            return;
        }

        $current = $state->current;
        if (!$current instanceof ScopeState || $current->name === 'root') {
            return;
        }
        if ($state->attachedScope === $current) {
            throw new ContainerException('Cannot leave an attached scope context; detach it instead.');
        }

        $this->assertNoAttachments($current);

        $parent = $current->parent;

        try {
            $beforeClose($current);
        } finally {
            $this->close($current);
            if ($parent instanceof ScopeState && $parent->name !== 'root') {
                $state->current = $parent;
            } else {
                unset($this->states[$context]);
                $this->finishContext($context);
            }
        }
    }

    /**
     * @param callable(ScopeState): void $beforeClose
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function closeSequentialScope(ScopeState $scope, callable $beforeClose): ScopeState
    {
        if ($scope->name === 'root') {
            return $scope;
        }

        $this->assertNoAttachments($scope);

        $parent = $scope->parent ?? new ScopeState('root');

        try {
            $beforeClose($scope);
        } finally {
            $this->close($scope);
        }

        return $parent;
    }

    private function finishContext(string $context): void
    {
        if ($context === self::ROOT_CONTEXT && !isset($this->states[self::ROOT_CONTEXT])) {
            $this->rootContextActive = false;
        }
    }

    private function owner(): object
    {
        return $this->owner ??= new stdClass();
    }

    /**
     * @param callable(ScopeState): void $beforeClose
     * @param list<\Throwable> $failures
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function resetAttached(
        string $context,
        ProductionExecutionScopeState $state,
        callable $beforeClose,
        array &$failures,
        int &$failureCount,
    ): void {
        while ($state->current !== $state->attachedScope) {
            try {
                $this->closeContextScope($context, $beforeClose);
            } catch (ScopeCleanupException $failure) {
                $this->appendCleanupFailure($failure, $failures, $failureCount);
            }

            $state = $this->states[$context];
        }

        $attached = $state->attachedScope;
        if ($attached instanceof ScopeState) {
            $attached->attachments = max(0, $attached->attachments - 1);
        }
        unset($this->states[$context]);
        $this->finishContext($context);
    }

    /**
     * @param callable(ScopeState): void $beforeClose
     * @param list<\Throwable> $failures
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function resetOwnedContext(
        string $context,
        callable $beforeClose,
        array &$failures,
        int &$failureCount,
    ): void {
        while (true) {
            $current = $this->states[$context]->current ?? null;
            if (!$current instanceof ScopeState || $current->name === 'root') {
                break;
            }

            try {
                $this->closeContextScope($context, $beforeClose);
            } catch (ScopeCleanupException $failure) {
                $this->appendCleanupFailure($failure, $failures, $failureCount);
            }

            if (!isset($this->states[$context])) {
                return;
            }
        }

        unset($this->states[$context]);
        $this->finishContext($context);
    }

    /**
     * @param callable(ScopeState): void $beforeClose
     * @param list<\Throwable> $failures
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function resetSequential(
        ScopeState $scope,
        callable $beforeClose,
        array &$failures,
        int &$failureCount,
    ): ScopeState {
        while ($scope->name !== 'root') {
            $parent = $scope->parent ?? new ScopeState('root');

            try {
                $scope = $this->closeSequentialScope($scope, $beforeClose);
            } catch (ScopeCleanupException $failure) {
                $this->appendCleanupFailure($failure, $failures, $failureCount);
                $scope = $parent;
            }
        }

        return $scope;
    }
}
