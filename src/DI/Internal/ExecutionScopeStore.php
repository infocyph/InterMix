<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Infocyph\InterMix\DI\ScopeContext;
use Infocyph\InterMix\Exceptions\ContainerException;

/** @internal */
final class ExecutionScopeStore
{
    use ExecutionScopeMaintenance;

    /** @var array<string, ExecutionScopeState> */
    private array $states = [];

    /**
     * Reject leaving attached scopes or scopes with active children; mark the latter as draining.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function assertCanLeaveScope(string $context): void
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState || !$state->logicalCurrent instanceof LogicalScopeState) {
            return;
        }

        $scope = $state->logicalCurrent;
        if ($state->attachedScope === $scope) {
            throw new ContainerException('Cannot leave an attached scope context; detach it instead.');
        }
        if ($scope->attachments > 0) {
            $scope->draining = true;

            throw new ContainerException('Cannot leave a scope while child execution carriers are still attached.');
        }
    }

    /**
     * Reject stale, foreign or non-current handles before consuming a scoped iterator.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function assertCurrentScopeContext(
        string $context,
        ScopeContext $scopeContext,
        object $owner,
    ): void {
        $scope = $this->unwrapScopeContext($scopeContext, $owner);
        $state = $this->states[$context] ?? null;
        if ($scope->closed
            || !$state instanceof ExecutionScopeState
            || $state->logicalCurrent !== $scope
        ) {
            throw new ContainerException(
                'Tagged iterator scope is no longer active on the current execution carrier.',
            );
        }
    }

    /**
     * Reject configuration mutation while another carrier or scope attachment is active.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function assertMutationSafe(?string $currentContext): void
    {
        if ($this->hasConcurrentActivity($currentContext)) {
            throw new ContainerException(
                'Cannot mutate container configuration while concurrent scope execution is active.',
            );
        }
    }

    /**
     * Attach an active owner-matching scope only when this carrier has no active scope.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function attachScopeContext(string $context, ScopeContext $scopeContext, object $owner): void
    {
        $scope = $this->unwrapScopeContext($scopeContext, $owner);
        if ($scope->closed) {
            throw new ContainerException('Scope context is no longer active.');
        }
        if ($scope->draining) {
            throw new ContainerException('Scope context is draining and cannot accept new attachments.');
        }

        $state = $this->states[$context] ??= new ExecutionScopeState();
        if ($this->stateHasActiveScope($state)) {
            throw new ContainerException('Cannot attach a scope context while this execution carrier already has an active scope.');
        }

        ++$scope->attachments;
        $state->logicalCurrent = $scope;
        $state->attachedScope = $scope;
    }

    /**
     * Claim construction for this carrier; reject simultaneous construction by another carrier.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function beginScopedConstruction(string $context, string $scope, string $id): bool
    {
        $frame = $this->logicalScopeForName($context, $scope);
        if (!$frame instanceof LogicalScopeState) {
            return false;
        }

        $constructingCarrier = $frame->constructing[$id] ?? null;
        if ($constructingCarrier !== null) {
            if ($constructingCarrier === $context) {
                return false;
            }

            throw new ContainerException(
                "Scoped service '{$id}' is already being constructed by another execution carrier in scope '{$scope}'.",
            );
        }

        $frame->constructing[$id] = $context;

        return true;
    }

    /**
     * Promote active fast-path state into an owner-bound, process-local scope handle.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function captureScopeContext(string $context, object $owner): ScopeContext
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            throw new ContainerException('Cannot capture a scope context without an active scope.');
        }
        if (!$state->logicalCurrent instanceof LogicalScopeState) {
            $this->promoteFastState($state);
        }

        $scope = $state->logicalCurrent;
        if (!$scope instanceof LogicalScopeState || $scope->closed) {
            throw new ContainerException('Cannot capture a scope context without an active scope.');
        }

        $scope->retained = true;

        return new CapturedScopeContext($owner, $scope);
    }

    /**
     * Detach this carrier's shared scope only after all nested scopes have closed.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function detachCurrentScopeContext(string $context): void
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState || !$state->attachedScope instanceof LogicalScopeState) {
            return;
        }
        if ($state->logicalCurrent !== $state->attachedScope) {
            throw new ContainerException('Cannot detach a scope context while a nested scope is still active.');
        }

        $state->attachedScope->attachments = max(0, $state->attachedScope->attachments - 1);
        unset($this->states[$context]);
    }

    /**
     * Release the specified attachment, rejecting mismatched handles or still-active nested scopes.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function detachScopeContext(string $context, ScopeContext $scopeContext, object $owner): void
    {
        $scope = $this->unwrapScopeContext($scopeContext, $owner);
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState || $state->attachedScope !== $scope) {
            throw new ContainerException('Scope context is not attached to the current execution carrier.');
        }
        if ($state->logicalCurrent !== $scope) {
            throw new ContainerException('Cannot detach a scope context while a nested scope is still active.');
        }

        $state->logicalCurrent = null;
        $state->attachedScope = null;
        $scope->attachments = max(0, $scope->attachments - 1);
        unset($this->states[$context]);
    }

    /**
     * Release a construction claim only when it belongs to the specified carrier.
     */
    public function endScopedConstruction(string $context, string $scope, string $id): void
    {
        $frame = $this->logicalScopeForName($context, $scope);
        if ($frame instanceof LogicalScopeState && ($frame->constructing[$id] ?? null) === $context) {
            unset($frame->constructing[$id]);
        }
    }

    /**
     * Push carrier-local scope state with seeds, rejecting repeated active names.
     *
     * @param array<int|string, mixed> $instances
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function enterScope(string $context, string $scope, array $instances = []): void
    {
        $state = $this->states[$context] ??= new ExecutionScopeState();
        if ($state->logicalCurrent instanceof LogicalScopeState || $state->attachedScope instanceof LogicalScopeState) {
            $this->enterLogicalScope($state, $scope, $instances);

            return;
        }

        if ($scope === $state->currentScope || in_array($scope, $state->scopeStack, true)) {
            throw new ContainerException("Scope \"{$scope}\" is already active.");
        }

        $state->scopeStack[] = $state->currentScope;
        $state->currentScope = $scope;
        if ($instances !== []) {
            $state->scopeSeeds[$scope] = $instances;
        }
    }

    /**
     * Return presence separately from a possibly null value and expose the current scope name.
     */
    public function findCurrentResolvedScoped(string $context, string $id, string &$scope, mixed &$value): bool
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            $scope = 'root';

            return false;
        }

        $logical = $state->logicalCurrent;
        if (!$logical instanceof LogicalScopeState) {
            $scope = $state->currentScope;
            if (!array_key_exists($id, $state->resolvedScoped[$scope] ?? [])) {
                return false;
            }
            $value = $state->resolvedScoped[$scope][$id];

            return true;
        }

        $scope = $logical->name;
        if (!array_key_exists($id, $logical->resolvedScoped)) {
            return false;
        }
        $value = $logical->resolvedScoped[$id];

        return true;
    }

    /**
     * Look up seeds in the current frame only, preserving explicitly supplied null values.
     */
    public function findScopeSeed(string $context, string $id, mixed &$value): bool
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            return false;
        }
        if ($state->logicalCurrent instanceof LogicalScopeState) {
            if (!array_key_exists($id, $state->logicalCurrent->seeds)) {
                return false;
            }
            $value = $state->logicalCurrent->seeds[$id];

            return true;
        }
        if ($state->scopeSeeds === []) {
            return false;
        }

        $seeds = $state->scopeSeeds[$state->currentScope] ?? null;
        if (!is_array($seeds) || !array_key_exists($id, $seeds)) {
            return false;
        }

        $value = $seeds[$id];

        return true;
    }

    /**
     * Read a named scope's cached value; null also represents a missing entry.
     */
    public function getResolvedScopedEntry(string $context, string $scope, string $id): mixed
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            return null;
        }
        if (!$state->logicalCurrent instanceof LogicalScopeState) {
            return $state->resolvedScoped[$scope][$id] ?? null;
        }

        return $this->logicalScopeForName($context, $scope)?->resolvedScoped[$id] ?? null;
    }

    /**
     * Return the carrier's active scope name, defaulting to root when no state exists.
     */
    public function getScope(string $context): string
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            return 'root';
        }

        return $state->logicalCurrent instanceof LogicalScopeState
            ? $state->logicalCurrent->name
            : $state->currentScope;
    }

    /**
     * Check whether this carrier entered a child below its attached scope.
     */
    public function hasNestedScope(string $context): bool
    {
        $state = $this->states[$context] ?? null;

        return $state instanceof ExecutionScopeState
            && $state->attachedScope instanceof LogicalScopeState
            && $state->logicalCurrent instanceof LogicalScopeState
            && $state->logicalCurrent !== $state->attachedScope;
    }

    /**
     * Validate the attachment before checking whether its nested scopes remain open.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function hasNestedScopeOnAttachment(string $context, ScopeContext $scopeContext, object $owner): bool
    {
        $scope = $this->unwrapScopeContext($scopeContext, $owner);
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState || $state->attachedScope !== $scope) {
            throw new ContainerException('Scope context is not attached to the current execution carrier.');
        }

        return $state->logicalCurrent !== $state->attachedScope;
    }

    /**
     * Check named-scope cache presence without treating a stored null as missing.
     */
    public function hasResolvedScoped(string $context, string $scope, string $id): bool
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            return false;
        }
        if (!$state->logicalCurrent instanceof LogicalScopeState) {
            return array_key_exists($id, $state->resolvedScoped[$scope] ?? []);
        }

        $frame = $this->logicalScopeForName($context, $scope);

        return $frame instanceof LogicalScopeState && array_key_exists($id, $frame->resolvedScoped);
    }

    /**
     * Check whether this carrier retains seeded execution state.
     */
    public function hasScopeSeeds(string $context): bool
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            return false;
        }

        return $state->logicalCurrent instanceof LogicalScopeState
            ? $state->logicalCurrent->seeds !== []
            : $state->scopeSeeds !== [];
    }

    /**
     * Check whether this carrier has allocated execution state.
     */
    public function hasState(string $context): bool
    {
        return isset($this->states[$context]);
    }

    /**
     * Check whether the carrier is borrowing another execution's logical scope.
     */
    public function isAttached(string $context): bool
    {
        return ($this->states[$context]->attachedScope ?? null) instanceof LogicalScopeState;
    }

    /**
     * Check whether any carrier state remains after execution cleanup.
     */
    public function isEmpty(): bool
    {
        return $this->states === [];
    }

    /**
     * Close the current frame and restore its parent, rejecting unsafe shared-scope closure.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function leaveScope(string $context): void
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            return;
        }
        if (!$state->logicalCurrent instanceof LogicalScopeState) {
            $this->leaveFastScope($context, $state);

            return;
        }

        $this->assertCanLeaveScope($context);
        $scope = $state->logicalCurrent;
        $parent = $scope->parent;
        $scope->close();
        $state->logicalCurrent = $parent;
        if (!$state->logicalCurrent instanceof LogicalScopeState) {
            unset($this->states[$context]);
        }
    }

    /**
     * Promote the existing sequential fast-path state into logical frames only
     * when explicit cross-carrier propagation is first requested.
     *
     * @param array<int, string> $scopeStack
     * @param array<string, array<int|string, mixed>> $scopeSeeds
     * @param array<string, array<string, mixed>> $resolvedScoped
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function promoteScopeState(
        string $context,
        string $currentScope,
        array $scopeStack,
        array $scopeSeeds,
        array $resolvedScoped,
    ): void {
        if ($this->hasState($context)) {
            throw new ContainerException('Execution carrier scope state is already active.');
        }

        $state = new ExecutionScopeState();
        $state->currentScope = $currentScope;
        $state->scopeStack = $scopeStack;
        $state->scopeSeeds = $scopeSeeds;
        $state->resolvedScoped = $resolvedScoped;
        $this->promoteFastState($state);
        $this->states[$context] = $state;
    }

    /**
     * Reset every carrier through the same scope ownership checks used for individual resets.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function resetAll(): void
    {
        foreach (array_keys($this->states) as $context) {
            $this->resetScope($context);
        }
    }

    /**
     * Release carrier-local state while respecting propagated scope ownership.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function resetScope(string $context): void
    {
        $state = $this->states[$context] ?? null;
        if (!$state instanceof ExecutionScopeState) {
            return;
        }
        if (!$state->logicalCurrent instanceof LogicalScopeState) {
            unset($this->states[$context]);

            return;
        }

        $this->resetLogicalState($context, $state);
    }

    /**
     * Cache a result in the requested carrier-local scope, preserving null as a resolved value.
     */
    public function setResolvedScoped(string $context, string $scope, string $id, mixed $value): void
    {
        $state = $this->states[$context] ??= new ExecutionScopeState();
        if (!$state->logicalCurrent instanceof LogicalScopeState) {
            $state->resolvedScoped[$scope][$id] = $value;

            return;
        }

        $frame = $this->logicalScopeForName($context, $scope);
        if (!$frame instanceof LogicalScopeState) {
            $frame = new LogicalScopeState($scope, $state->logicalCurrent);
            $state->logicalCurrent = $frame;
        }
        $frame->resolvedScoped[$id] = $value;
    }

    /**
     * Replace fast-path scope identity; propagated logical scopes require leaving or resetting
     * instead.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function setScope(string $context, string $scope): void
    {
        $state = $this->states[$context] ??= new ExecutionScopeState();
        if ($state->logicalCurrent instanceof LogicalScopeState || $state->attachedScope instanceof LogicalScopeState) {
            throw new ContainerException(
                'Cannot replace a propagated logical scope; leave or reset the scope instead.',
            );
        }

        $state->currentScope = $scope;
        if ($scope === 'root'
            && $state->scopeStack === []
            && $state->scopeSeeds === []
            && $state->resolvedScoped === []
        ) {
            unset($this->states[$context]);
        }
    }

    /**
     * @param array<int|string, mixed> $instances
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function enterLogicalScope(ExecutionScopeState $state, string $scope, array $instances): void
    {
        $current = $state->logicalCurrent;
        if ($scope === 'root' || ($current instanceof LogicalScopeState && $current->contains($scope))) {
            throw new ContainerException("Scope \"{$scope}\" is already active.");
        }

        $state->logicalCurrent = new LogicalScopeState($scope, $current, $instances);
    }

    private function leaveFastScope(string $context, ExecutionScopeState $state): void
    {
        $scope = $state->currentScope;
        unset($state->resolvedScoped[$scope], $state->scopeSeeds[$scope]);
        $previous = array_pop($state->scopeStack);
        $state->currentScope = is_string($previous) ? $previous : 'root';

        if ($state->currentScope === 'root'
            && $state->scopeStack === []
            && $state->scopeSeeds === []
            && $state->resolvedScoped === []
        ) {
            unset($this->states[$context]);
        }
    }

    private function stateHasActiveScope(ExecutionScopeState $state): bool
    {
        return $state->logicalCurrent instanceof LogicalScopeState
            || $state->attachedScope instanceof LogicalScopeState
            || $state->currentScope !== 'root';
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function unwrapScopeContext(ScopeContext $scopeContext, object $owner): LogicalScopeState
    {
        if (!$scopeContext instanceof CapturedScopeContext) {
            throw new ContainerException('Scope context belongs to a different container.');
        }

        return $scopeContext->unwrap($owner);
    }
}
