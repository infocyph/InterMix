<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI;

use Closure;
use Infocyph\InterMix\DI\Attribute\AttributeRegistry;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Invoker\CompiledCall;
use Infocyph\InterMix\DI\Invoker\GenericCall;
use Infocyph\InterMix\DI\Invoker\InjectedCall;
use Infocyph\InterMix\DI\Managers\DefinitionManager;
use Infocyph\InterMix\DI\Managers\InvocationManager;
use Infocyph\InterMix\DI\Managers\OptionsManager;
use Infocyph\InterMix\DI\Managers\RegistrationManager;
use Infocyph\InterMix\DI\Resolver\ConcurrentRepository;
use Infocyph\InterMix\DI\Resolver\Repository;
use Infocyph\InterMix\DI\Support\CompiledResolverGenerator;
use Infocyph\InterMix\DI\Support\ContextualBindingBuilder;
use Infocyph\InterMix\DI\Support\DebugTracer;
use Infocyph\InterMix\DI\Support\DirectFactory;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\PendingFactoryBinding;
use Infocyph\InterMix\DI\Support\TaggedPipeline;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Exceptions\NotFoundException;
use Infocyph\InterMix\Exceptions\ScopeCleanupException;
use ReflectionException;
use Throwable;

class Container implements RuntimeContainerInterface
{
    protected ?DefinitionManager $definitionManager = null;

    protected InvocationManager $invocationManager;

    protected ?OptionsManager $optionsManager = null;

    protected ?RegistrationManager $registrationManager = null;

    protected Repository $repository;

    protected Closure|CompiledCall|InjectedCall|GenericCall $resolver;

    /** @var null|array{path: string, fingerprint: string, compiled: array<int, string>, skipped: array<int|string, string>} */
    private ?array $compilationReport = null;

    /** @var class-string<InjectedCall|GenericCall> */
    private string $resolverClass = InjectedCall::class;

    /** @var array<string, true> */
    private array $validatedScopeSeedIds = [];

    /**
     * Create container-owned repository and invocation state with deferred invoker initialization.
     */
    public function __construct(protected readonly string $instanceAlias = 'intermix.default')
    {
        $this->repository = new ConcurrentRepository($this, $this->instanceAlias);
        $this->invocationManager = new InvocationManager($this->repository, $this);
        $this->resolver = $this->resolverFactory();
    }

    /**
     * Capture an active, container-owned scope for propagation between in-process carriers.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[\Override]
    public function captureScopeContext(): ScopeContext
    {
        return $this->scopeContextRepository()->captureScopeContext();
    }

    /**
     * Capture a verbose resolution trace and restore the prior tracing settings after errors.
     *
     * @return array<int, array{ts: string, level: string, msg: string, ctx: array<int|string, mixed>, file: ?string, line: int, Δus: int}>
     */
    public function debug(string $id): array
    {
        $tracer = $this->repository->tracer();
        $previousLevel = $tracer->level();
        $previousCaptureLocation = $tracer->isCaptureLocationEnabled();

        try {
            $tracer->setCaptureLocation(true);
            $tracer->setLevel(TraceLevelEnum::Verbose);
            $this->get($id);
        } catch (Throwable) {
        } finally {
            $tracer->setCaptureLocation($previousCaptureLocation);
            $tracer->setLevel($previousLevel);
        }

        return $tracer->toArray();
    }

    /**
     * Resolve a declared entry, preserving missing-entry and construction-failure distinctions.
     *
     * @throws \Exception|\Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    #[\Override]
    public function get(string $id): mixed
    {
        try {
            return $this->invocationManager->get($id);
        } catch (NotFoundException $exception) {
            if (!$this->has($id)) {
                throw $exception;
            }

            throw new ContainerException(
                "Declared entry '$id' could not be resolved: {$exception->getMessage()}",
                previous: $exception,
            );
        } catch (ContainerException $exception) {
            throw $exception;
        } catch (Throwable $throwable) {
            if ($this->repository->isOnMissingFailure($throwable)) {
                throw $throwable;
            }

            throw new ContainerException(
                "Error retrieving entry '$id': {$throwable->getMessage()}",
                previous: $throwable,
            );
        }
    }

    /**
     * Check declaration presence without constructing the service.
     *
     * @phpstan-impure
     */
    #[\Override]
    public function has(string $id): bool
    {
        return $this->invocationManager->has($id);
    }

    /**
     * Resolve missing callable arguments through the container while honoring explicit arguments.
     *
     * @param array<int|string, mixed> $arguments
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    #[\Override]
    public function invoke(callable $callable, array $arguments = []): mixed
    {
        return $this->getCurrentResolver()->closureSettler($callable, $arguments);
    }

    /**
     * Construct a fresh instance without reusing the service lifetime cache.
     *
     * @template T of object
     * @param class-string<T> $class
     * @param array<int|string, mixed> $arguments
     * @return T
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    #[\Override]
    public function make(string $class, array $arguments = []): object
    {
        return $this->invocationManager->make($class, $arguments);
    }

    /**
     * Create a tagged middleware pipeline that resolves stages when executed.
     */
    public function pipeline(string $tag): TaggedPipeline
    {
        return new TaggedPipeline($this, $tag);
    }

    /**
     * Release the current carrier's scope state and run its cleanup hooks.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[\Override]
    public function resetCurrentExecutionScope(): void
    {
        $this->scopeContextRepository()->resetCurrentExecutionScope();
    }

    /**
     * Resolve tagged entries lazily; an iterator captured in a scope must remain in that scope.
     *
     * @return iterable<string, mixed>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    #[\Override]
    public function tagged(string $tag): iterable
    {
        $repository = $this->scopeContextRepository();
        $scopeContext = $repository->getScope() === 'root'
            ? null
            : $repository->captureScopeContext();
        $ids = $this->repository->getIdsByTag($tag);

        return (function () use ($ids, $repository, $scopeContext): iterable {
            foreach ($ids as $id) {
                if ($scopeContext instanceof ScopeContext) {
                    $repository->assertCurrentScopeContext($scopeContext);
                }

                yield $id => $this->get($id);
            }
        })();
    }

    /**
     * Reuse the container-owned tracer; tracing remains disabled until configured.
     */
    public function tracer(): DebugTracer
    {
        return $this->repository->tracer();
    }

    /**
     * Run work with validated scoped seeds and release the scope even when work fails.
     *
     * @param array<int|string, mixed> $instances
     * @throws \Throwable
     * @template TResult
     * @param callable(static): TResult $callback
     * @return TResult
     */
    #[\Override]
    public function withinScope(string $scope, callable $callback, array $instances = []): mixed
    {
        if ($instances !== []) {
            $this->validateScopeSeeds($instances);
        }
        $this->enterScope($scope, $instances);

        try {
            $result = $callback($this);
        } catch (Throwable $throwable) {
            $this->leaveScopeAfter($throwable);

            throw $throwable;
        }

        $this->leaveScope();

        return $result;
    }

    /**
     * Attach an active scope handle for the callback and detach it afterward.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @template TResult
     * @param callable(static): TResult $callback
     * @return TResult
     */
    #[\Override]
    public function withinScopeContext(ScopeContext $scopeContext, callable $callback): mixed
    {
        $repository = $this->scopeContextRepository();
        $repository->attachScopeContext($scopeContext);

        try {
            return $callback($this);
        } finally {
            $repository->detachScopeContextIfAttached($scopeContext);
        }
    }

    /**
     * Bind an identifier to another entry using the requested lifetime.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    protected function alias(string $id, string $target, LifetimeEnum $lifetime = LifetimeEnum::Singleton): self
    {
        $this->definitions()->bind($id, $target, $lifetime);

        return $this;
    }

    /**
     * Access container-owned attribute registrations used during dependency injection.
     */
    protected function attributeRegistry(): AttributeRegistry
    {
        return $this->repository->attributeRegistry();
    }

    /**
     * Register a definition with lifetime and tags; locked configuration rejects mutations.
     *
     * @param array<int, string> $tags
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    protected function bind(
        string $id,
        mixed $definition,
        LifetimeEnum $lifetime = LifetimeEnum::Singleton,
        array $tags = [],
    ): self {
        $this->definitions()->bind($id, $definition, $lifetime, $tags);

        return $this;
    }

    /**
     * Wrap a runtime closure for direct invocation with this configuration container.
     *
     * @param array<int, string> $tags
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    protected function bindFactory(
        string $id,
        Closure $factory,
        LifetimeEnum $lifetime = LifetimeEnum::Singleton,
        array $tags = [],
    ): self {
        return $this->bind($id, new DirectFactory($factory, $this), $lifetime, $tags);
    }

    /**
     * Expose the most recent compilation result, or null before compilation.
     *
     * @return null|array{path: string, fingerprint: string, compiled: array<int, string>, skipped: array<int|string, string>}
     */
    protected function compilationReport(): ?array
    {
        return $this->compilationReport;
    }

    /**
     * Write the legacy compiled resolver and optionally activate it on this configuration.
     *
     * @throws ContainerException|ReflectionException
     * @throws \RuntimeException
     */
    protected function compileTo(string $path, bool $load = false): self
    {
        $compiled = new CompiledResolverGenerator()->generate($this, $path);
        $this->compilationReport = $compiled['report'];
        if ($load) {
            $this->repository->setCompiledResolver($compiled['resolver'], $compiled['ids']);
            $this->activateCompiledResolver();
        }

        return $this;
    }

    /**
     * Copy configuration into another runtime without sharing resolved execution state.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function copyConfigurationInto(self $runtime, bool $locked): void
    {
        $this->repository->copyConfigurationTo($runtime->repository);
        $runtime->resolverClass = $this->resolverClass;
        $runtime->resolver = $runtime->resolverFactory();

        if ($locked) {
            $runtime->repository->lock();
        }
    }

    /**
     * Reuse the definition manager; validate the configuration host only on first use.
     */
    protected function definitions(): DefinitionManager
    {
        return $this->definitionManager ??= new DefinitionManager($this->repository, $this->configurationHost());
    }

    /**
     * Control how future class bindings are stored without eagerly resolving existing entries.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function enableLazyLoading(bool $lazy = true): self
    {
        $this->repository->enableLazyLoading($lazy);

        return $this;
    }

    /**
     * Push an execution scope with supplied seeds; scope names cannot repeat in its ancestry.
     *
     * @param array<int|string, mixed> $instances
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function enterScope(string $scope, array $instances = []): self
    {
        $this->repository->enterScope($scope, $instances);

        return $this;
    }

    /**
     * Return the traced dependency graph, optionally resolving an entry before exporting.
     *
     * @return array{nodes: array<int, string>, edges: array<int, array{from: string, to: string, type: string, count: int}>}
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    protected function exportGraph(?string $warmFromId = null, bool $clear = false): array
    {
        if ($warmFromId !== null) {
            $this->get($warmFromId);
        }

        return $this->repository->tracer()->dependencyGraph($clear);
    }

    /**
     * Start a closure binding whose lifetime is selected before registration.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function factory(string $id, Closure $factory): PendingFactoryBinding
    {
        return new PendingFactoryBinding($this->configurationHost(), $id, $factory);
    }

    /**
     * Resolve all entries currently associated with the tag.
     *
     * @return array<int|string, mixed>
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    protected function findByTag(string $tag): array
    {
        $matches = [];
        foreach ($this->repository->getIdsByTag($tag) as $id) {
            $matches[$id] = $this->get($id);
        }

        return $matches;
    }

    /**
     * Yield deferred resolvers so each tagged entry is constructed only when requested.
     *
     * @return iterable<string, callable(): mixed>
     */
    protected function findByTagLazy(string $tag): iterable
    {
        foreach ($this->repository->getIdsByTag($tag) as $id) {
            yield $id => fn(): mixed => $this->get($id);
        }
    }

    /**
     * Create an isolated runtime from this container's finalized configuration.
     *
     * @internal
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function forkRuntime(bool $locked = true): self
    {
        $runtime = new self($this->instanceAlias);
        $this->copyConfigurationInto($runtime, $locked);

        return $runtime;
    }

    /**
     * Materialize the deferred invoker once and reject invalid resolver implementations.
     *
     * @internal
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function getCurrentResolver(): CompiledCall|InjectedCall|GenericCall
    {
        if ($this->resolver instanceof Closure) {
            $resolved = ($this->resolver)();
            if (!$resolved instanceof CompiledCall
                && !$resolved instanceof InjectedCall
                && !$resolved instanceof GenericCall
            ) {
                throw new ContainerException(
                    sprintf(
                        'Invalid resolver instance. Expected %s, %s, or %s.',
                        CompiledCall::class,
                        InjectedCall::class,
                        GenericCall::class,
                    ),
                );
            }
            $this->resolver = $resolved;
        }

        return $this->resolver;
    }

    /**
     * Expose internal configuration and resolution state to trusted library collaborators.
     *
     * @internal
     */
    protected function getRepository(): Repository
    {
        return $this->repository;
    }

    /**
     * Reuse the container-owned invocation manager and its lifetime guards.
     */
    protected function invocation(): InvocationManager
    {
        return $this->invocationManager;
    }

    /**
     * Check whether an identifier has completed resolution, without resolving it.
     */
    protected function isResolved(string $id): bool
    {
        return $this->repository->isResolved($id);
    }

    /**
     * Run cleanup for the current scope and restore its parent.
     */
    protected function leaveScope(): self
    {
        $this->repository->leaveScope();

        return $this;
    }

    /**
     * Prevent subsequent mutations of this container's configuration.
     */
    protected function lock(): self
    {
        $this->repository->lock();

        return $this;
    }

    /**
     * Register a callback that may supply definitions when legacy resolution misses.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function onMissing(callable $callback): self
    {
        $this->repository->onMissing($callback);

        return $this;
    }

    /**
     * Register a callback invoked after a service finishes construction.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function onResolved(string $id, callable $callback): self
    {
        $this->repository->onResolved($id, $callback);

        return $this;
    }

    /**
     * Register a callback invoked before a service begins construction.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function onResolving(string $id, callable $callback): self
    {
        $this->repository->onResolving($id, $callback);

        return $this;
    }

    /**
     * Register cleanup work for the named scope.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function onScopeLeave(string $scope, callable $callback): self
    {
        $this->repository->onScopeLeave($scope, $callback);

        return $this;
    }

    /**
     * Reuse the options manager; validate the configuration host only on first use.
     */
    protected function options(): OptionsManager
    {
        return $this->optionsManager ??= new OptionsManager($this->repository, $this->configurationHost());
    }

    /**
     * Reuse the registration manager; validate the configuration host only on first use.
     */
    protected function registration(): RegistrationManager
    {
        return $this->registrationManager ??= new RegistrationManager($this->repository, $this->configurationHost());
    }

    /**
     * Register a service reused within each scope; omitted definitions use the identifier.
     *
     * @param array<int, string> $tags
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    protected function scoped(string $id, mixed $definition = null, array $tags = []): self
    {
        $this->definitions()->bind($id, $definition ?? $id, LifetimeEnum::Scoped, $tags);

        return $this;
    }

    /**
     * Select environment overrides and invalidate resolution state affected by the change.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function setEnvironment(string $env): self
    {
        $this->repository->setEnvironment($env);

        return $this;
    }

    /**
     * Switch the injection strategy and invalidate cached resolution configuration.
     *
     * @param class-string<InjectedCall|GenericCall> $resolverClass
     * @internal
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function setResolverClass(string $resolverClass): void
    {
        $this->repository->assertMutable();
        if ($this->resolverClass === $resolverClass) {
            return;
        }
        $this->repository->invalidateResolutionConfiguration();
        $this->resolverClass = $resolverClass;
        $this->resolver = $this->resolverFactory();
    }

    /**
     * Register a service reused by the container; omitted definitions use the identifier.
     *
     * @param array<int, string> $tags
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    protected function singleton(string $id, mixed $definition = null, array $tags = []): self
    {
        $this->definitions()->bind($id, $definition ?? $id, LifetimeEnum::Singleton, $tags);

        return $this;
    }

    /**
     * Register a service rebuilt for each resolution; omitted definitions use the identifier.
     *
     * @param array<int, string> $tags
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    protected function transient(string $id, mixed $definition = null, array $tags = []): self
    {
        $this->definitions()->bind($id, $definition ?? $id, LifetimeEnum::Transient, $tags);

        return $this;
    }

    /**
     * Remove a definition and invalidate the resolution state associated with it.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function unbind(string $id): self
    {
        $this->definitions()->unbind($id);

        return $this;
    }

    /**
     * Validate a legacy resolver against this configuration before activating it.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    protected function useCompiled(string $path): self
    {
        $compiled = new CompiledResolverGenerator()->load($this, $path);
        $this->repository->setCompiledResolver($compiled['resolver'], $compiled['ids']);
        $this->activateCompiledResolver();

        return $this;
    }

    /**
     * Activate a legacy resolver using the caller's expected artifact fingerprint.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function usePrevalidated(string $path, string $fingerprint): self
    {
        $compiled = new CompiledResolverGenerator()->loadPrevalidated($path, $fingerprint);
        $this->repository->setCompiledResolver($compiled['resolver'], $compiled['ids']);
        $this->activateCompiledResolver();

        return $this;
    }

    /**
     * Report invalid targets, optionally resolve factories, and throw when strict validation fails.
     *
     * @return array<int, string>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function validate(bool $strict = false, bool $resolveFactories = false): array
    {
        $issues = $this->validateDefinitionTargets();
        if ($resolveFactories) {
            $issues = array_merge($issues, $this->validateResolvableDefinitions());
        }
        if ($strict && $issues !== []) {
            throw new ContainerException("Container validation failed:\n- " . implode("\n- ", $issues));
        }

        return $issues;
    }

    /**
     * Reject seeds for undeclared, aliased or non-scoped entries before entering a scope.
     *
     * @param array<int|string, mixed> $instances
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    protected function validateScopeSeeds(array $instances): void
    {
        foreach ($instances as $id => $_instance) {
            $id = (string) $id;
            if (isset($this->validatedScopeSeedIds[$id])) {
                continue;
            }
            if (!$this->repository->isScopeSeedAllowed($id)) {
                throw new ContainerException(
                    "Scope seed '$id' must identify a declared scoped entry or input.",
                );
            }

            $this->validatedScopeSeedIds[$id] = true;
        }
    }

    /**
     * Store a singleton binding using the legacy definition interpretation rules.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    protected function value(string $id, mixed $value): self
    {
        $this->definitions()->bind($id, $value, LifetimeEnum::Singleton);

        return $this;
    }

    /**
     * Begin a dependency override restricted to the specified consuming class.
     */
    protected function when(string $consumer): ContextualBindingBuilder
    {
        return new ContextualBindingBuilder($this, $this->repository, $consumer);
    }

    private function activateCompiledResolver(): void
    {
        if ($this->resolverClass !== GenericCall::class) {
            $this->resolver = new CompiledCall($this->repository);
        }
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function configurationHost(): ConfigurationContainer
    {
        if (!$this instanceof ConfigurationContainer) {
            throw new ContainerException(
                'Runtime containers do not expose mutable configuration managers.',
            );
        }

        return $this;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ScopeCleanupException
     */
    private function leaveScopeAfter(?Throwable $workFailure): void
    {
        try {
            $this->leaveScope();
        } catch (ScopeCleanupException $cleanupFailure) {
            if ($workFailure === null) {
                throw $cleanupFailure;
            }

            throw new ScopeCleanupException(
                $cleanupFailure->cleanupFailures,
                $cleanupFailure->cleanupFailureCount,
                $workFailure,
            );
        }
    }

    private function resolverFactory(): Closure
    {
        return function (): CompiledCall|InjectedCall|GenericCall {
            if ($this->resolverClass === GenericCall::class) {
                return new GenericCall($this->repository);
            }
            if ($this->repository->hasCompiledResolvers()) {
                return new CompiledCall($this->repository);
            }

            return new InjectedCall($this->repository);
        };
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function scopeContextRepository(): ConcurrentRepository
    {
        if (!$this->repository instanceof ConcurrentRepository) {
            throw new ContainerException(
                'Scope-context propagation requires a concurrent InterMix repository.',
            );
        }

        return $this->repository;
    }

    /** @return array<int, string> */
    private function validateDefinitionTargets(): array
    {
        $issues = [];
        foreach ($this->repository->getFunctionReference() as $id => $definition) {
            if ($id === '') {
                $issues[] = 'Invalid definition id detected.';

                continue;
            }
            if (is_string($definition)
                && !class_exists($definition)
                && !function_exists($definition)
                && !$this->repository->hasFunctionReference($definition)
            ) {
                $issues[] = "Definition '{$id}' points to unknown string target '{$definition}'.";
            }
            if (is_array($definition)
                && isset($definition[0])
                && is_string($definition[0])
                && !class_exists($definition[0])
            ) {
                $issues[] = "Definition '{$id}' references missing class '{$definition[0]}'.";
            }
        }

        return $issues;
    }

    /** @return array<int, string> */
    private function validateResolvableDefinitions(): array
    {
        $issues = [];
        foreach ($this->repository->getFunctionReference() as $id => $_) {
            try {
                $this->get((string) $id);
            } catch (Throwable $e) {
                $issues[] = "Resolution failure for '{$id}': {$e->getMessage()}";
            }
        }

        return $issues;
    }
}
