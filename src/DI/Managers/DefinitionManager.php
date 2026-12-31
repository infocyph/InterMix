<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Managers;

use ArrayAccess;
use Closure;
use Generator;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Internal\ContainerAccess;
use Infocyph\InterMix\DI\Internal\ServiceId;
use Infocyph\InterMix\DI\Invoker\CompiledCall;
use Infocyph\InterMix\DI\Invoker\GenericCall;
use Infocyph\InterMix\DI\Invoker\InjectedCall;
use Infocyph\InterMix\DI\Resolver\Repository;
use Infocyph\InterMix\DI\Support\DirectFactory;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\RuntimeFactoryDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;
use ReflectionException;
use Throwable;

/**
 * @implements ArrayAccess<string, mixed>
 * @internal
 */
final class DefinitionManager implements ArrayAccess
{
    use ManagerProxy;

    private const int WARMUP_BATCH_SIZE = 128;

    /**
     * Associate mutable definition management with its configuration host and repository.
     */
    public function __construct(
        protected Repository $repository,
        protected ConfigurationContainer $container,
    ) {}

    /**
     * Register each supplied entry through the same binding and lock checks as individual
     * definitions.
     *
     * @param array<int|string, mixed> $definitions
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    public function addDefinitions(array $definitions): self
    {
        foreach ($definitions as $id => $definition) {
            $this->bind((string) $id, $definition);
        }

        return $this;
    }

    /**
     * Store a definition, lifetime and tags using the legacy normalization rules.
     *
     * @param array<int, string> $tags
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    public function bind(
        string $id,
        mixed $definition,
        LifetimeEnum $lifetime = LifetimeEnum::Singleton,
        array $tags = [],
    ): self {
        $id = ServiceId::from($id);
        if (is_string($definition) && $id === $definition && !class_exists($definition)) {
            throw new ContainerException("Scalar/string alias cannot point to itself ($id).");
        }

        $this->repository->setDefinition($id, $definition, $lifetime, $tags);

        return $this;
    }

    /**
     * Configure persistent definition values with generation and fail-open behavior.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function enableDefinitionCache(
        CacheItemPoolInterface $pool,
        ?string $generation = null,
        bool $failOpen = true,
    ): self {
        $this->repository->setDefinitionCache($pool, $generation, $failOpen);

        return $this;
    }

    /**
     * Check definition or callable resource presence without executing either.
     */
    public function has(string $id): bool
    {
        return $this->repository->hasFunctionReference($id)
            || $this->repository->hasClosureResource($id);
    }

    /**
     * Access the host's shared invocation manager without creating independent runtime state.
     */
    public function invocation(): InvocationManager
    {
        return $this->container->invocation();
    }

    /**
     * Access the host's lazily initialized options manager.
     */
    public function options(): OptionsManager
    {
        return $this->container->options();
    }

    /**
     * Access the host's lazily initialized registration manager.
     */
    public function registration(): RegistrationManager
    {
        return $this->container->registration();
    }

    /**
     * Override selected lifetime or tag metadata for the specified environment.
     *
     * @param array<int, string>|null $tags
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function setMetaForEnv(
        string $env,
        string $id,
        ?LifetimeEnum $lifetime = null,
        ?array $tags = null,
    ): self {
        $this->container->options()->setDefinitionMetaForEnv($env, $id, $lifetime, $tags);

        return $this;
    }

    /**
     * Remove a declaration and invalidate its associated repository state.
     * @throws \InvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    public function unbind(string $id): self
    {
        $this->repository->removeDefinition(ServiceId::from($id));

        return $this;
    }

    /**
     * Persist eligible values without invoking resolution hooks during warmup.
     *
     * @return array{hits: int, written: int, skipped: int, failed: int}
     * @throws ContainerException|InvalidArgumentException|ReflectionException
     * @throws \Throwable
     */
    public function warmDefinitionCache(bool $rotateGeneration = false): array
    {
        $definitions = $this->repository->getFunctionReference();
        if ($definitions === []) {
            throw new ContainerException('No definitions added.');
        }
        $definitionCache = $this->repository->getDefinitionCache();
        if ($definitionCache === null) {
            throw new ContainerException('No definition cache set.');
        }
        if ($rotateGeneration) {
            $this->repository->rotateDefinitionCacheGeneration();
        }

        $resolver = ContainerAccess::resolver($this->container);
        if ($resolver instanceof GenericCall) {
            throw new ContainerException('Definition caching requires injection-enabled resolver.');
        }

        $report = ['hits' => 0, 'written' => 0, 'skipped' => 0, 'failed' => 0];
        foreach ($this->warmupBatches($definitions, $report) as $keys) {
            $this->warmupBatch($resolver, $definitionCache, $keys, $report);
        }

        return $report;
    }

    private function canResolveToPersistableValue(mixed $definition): bool
    {
        return !is_resource($definition)
            && (!is_object($definition)
                || $definition instanceof Closure
                || $definition instanceof DirectFactory
                || $definition instanceof FactoryDefinition
                || $definition instanceof RuntimeFactoryDefinition);
    }

    /**
     * @throws \Throwable
     */
    private function commitDefinitionCache(CacheItemPoolInterface $cache): bool
    {
        try {
            if (!$cache->commit()) {
                throw new ContainerException('Definition cache commit failed.');
            }

            return true;
        } catch (Throwable $failure) {
            $this->repository->handleDefinitionCacheFailure($failure);

            return false;
        }
    }

    /**
     * @phpstan-return 'hits'|'written'|'skipped'|'failed'
     * @throws \Throwable
     */
    private function warmDefinition(
        CompiledCall|InjectedCall $resolver,
        CacheItemPoolInterface $cache,
        string $id,
        CacheItemInterface $item,
    ): string {
        try {
            if ($item->isHit() && $this->repository->shouldPersistDefinitionValue($item->get())) {
                return 'hits';
            }
        } catch (Throwable $failure) {
            $this->repository->handleDefinitionCacheFailure($failure);
            $resolver->resolveDefinitionForWarmup($id);

            return 'failed';
        }

        $value = $resolver->resolveDefinitionForWarmup($id);
        if (!$this->repository->shouldPersistDefinitionValue($value)) {
            return 'skipped';
        }

        try {
            $item->set($value);
            if (!$cache->saveDeferred($item)) {
                throw new ContainerException('Definition cache deferred write failed.');
            }

            return 'written';
        } catch (Throwable $failure) {
            $this->repository->handleDefinitionCacheFailure($failure);

            return 'failed';
        }
    }

    /**
     * @param array<int|string, string> $keys
     * @param array{hits: int, written: int, skipped: int, failed: int} $report
     * @throws \Throwable
     */
    private function warmupBatch(
        CompiledCall|InjectedCall $resolver,
        CacheItemPoolInterface $cache,
        array $keys,
        array &$report,
    ): void {
        $items = $this->warmupItems($cache, array_values($keys));
        if ($items === null) {
            foreach (array_keys($keys) as $id) {
                $resolver->resolveDefinitionForWarmup((string) $id);
                ++$report['failed'];
            }

            return;
        }

        $deferred = 0;
        foreach ($keys as $id => $key) {
            $outcome = $this->warmDefinition($resolver, $cache, (string) $id, $items[$key]);
            ++$report[$outcome];
            if ($outcome === 'written') {
                ++$deferred;
            }
        }
        if ($deferred > 0 && !$this->commitDefinitionCache($cache)) {
            $report['written'] -= $deferred;
            $report['failed'] += $deferred;
        }
    }

    /**
     * @param array<int|string, mixed> $definitions
     * @param array{hits: int, written: int, skipped: int, failed: int} $report
     * @return Generator<int, array<int|string, string>>
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function warmupBatches(array $definitions, array &$report): Generator
    {
        $keys = [];
        foreach ($definitions as $rawId => $definition) {
            $id = (string) $rawId;
            if (!$this->repository->usesDefinitionCacheFor($id)
                || $this->repository->getDefinitionLifetime($id) !== LifetimeEnum::Singleton
                || !$this->canResolveToPersistableValue($definition)
            ) {
                ++$report['skipped'];

                continue;
            }
            $keys[$id] = $this->repository->makeDefinitionCacheKey($id);
            if (count($keys) === self::WARMUP_BATCH_SIZE) {
                yield $keys;
                $keys = [];
            }
        }

        if ($keys !== []) {
            yield $keys;
        }
    }

    /**
     * @param list<string> $keys
     * @return array<string, CacheItemInterface>|null
     * @throws \Throwable
     */
    private function warmupItems(CacheItemPoolInterface $cache, array $keys): ?array
    {
        try {
            $remaining = array_fill_keys($keys, true);
            $items = [];
            foreach ($cache->getItems($keys) as $item) {
                if (!$item instanceof CacheItemInterface || !isset($remaining[$key = $item->getKey()])) {
                    throw new ContainerException('Definition cache returned an unexpected bulk item.');
                }
                $items[$key] = $item;
                unset($remaining[$key]);
            }
            if ($remaining !== []) {
                throw new ContainerException('Definition cache omitted requested bulk items.');
            }

            return $items;
        } catch (Throwable $failure) {
            $this->repository->handleDefinitionCacheFailure($failure);

            return null;
        }
    }
}
