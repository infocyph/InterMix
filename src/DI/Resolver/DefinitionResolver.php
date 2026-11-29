<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Resolver;

use Closure;
use Infocyph\InterMix\DI\Support\AliasDefinition;
use Infocyph\InterMix\DI\Support\AutowireDefinition;
use Infocyph\InterMix\DI\Support\DirectFactory;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\InputDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\RuntimeFactoryDefinition;
use Infocyph\InterMix\DI\Support\ValueDefinition;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Cache\InvalidArgumentException;
use ReflectionException;
use Throwable;

class DefinitionResolver
{
    use TracksResolutionAncestry;

    private ?ClassResolver $classResolver = null;

    /** @var array<int|string, array<int, string>> */
    private array $definitionStacks = [];

    private ?ParameterResolver $parameterResolver = null;

    /** @var (Closure(): array{ClassResolver, ParameterResolver})|null */
    private ?Closure $resolverFactory = null;

    /**
     * Associate definition recipe execution with the owning repository's lifetime and cache state.
     */
    public function __construct(protected readonly Repository $repository) {}

    /**
     * Resolve a recipe with ancestry tracking and normal resolution-hook dispatch.
     *
     * @throws ContainerException|InvalidArgumentException|ReflectionException
     * @throws \Throwable
     */
    public function resolve(string $name): mixed
    {
        return $this->resolveTracked($name, false);
    }

    /**
     * Resolve an eligible value without dispatching runtime resolution hooks.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function resolveForDefinitionCacheWarmup(string $name): mixed
    {
        return $this->resolveTracked($name, true);
    }

    /**
     * Defer reflection resolver initialization until a dynamic recipe requires it.
     *
     * @param Closure(): array{ClassResolver, ParameterResolver} $resolverFactory
     */
    public function setResolverFactory(Closure $resolverFactory): void
    {
        $this->resolverFactory = $resolverFactory;
    }

    /**
     * Install shared class and parameter resolvers for dynamic definition recipes.
     */
    public function setResolverInstance(
        ClassResolver $classResolver,
        ParameterResolver $parameterResolver,
    ): void {
        $this->classResolver = $classResolver;
        $this->parameterResolver = $parameterResolver;
    }

    /**
     * Dispatch explicit and legacy recipe forms, rejecting missing declared scoped inputs.
     *
     * @throws ContainerException|ReflectionException|InvalidArgumentException
     */
    protected function resolveDefinition(string $name): mixed
    {
        $definition = $this->repository->getFunctionDefinition($name);

        return match (true) {
            $definition instanceof ValueDefinition => $definition->value,
            $definition instanceof InputDefinition => throw new ContainerException(
                "Required scoped input '{$name}' was not supplied.",
            ),
            $definition instanceof AutowireDefinition => $this->resolveAutowireDefinition($name, $definition),
            $definition instanceof RuntimeFactoryDefinition => $definition->resolve($this->repository->container()),
            $definition instanceof AliasDefinition => $this->resolveAliasDefinition($name, $definition),
            $definition instanceof DirectFactory => $definition->resolve(),
            $definition instanceof Closure => $this->resolveClosure($definition),
            $definition instanceof FactoryDefinition => $definition->resolve($this->repository->container()),
            is_array($definition)
                && isset($definition[0])
                && is_string($definition[0])
                && class_exists($definition[0]) => $this->resolveArrayDefinitionTracked($name, $definition),
            is_string($definition) && class_exists($definition) => $this->resolveClassDefinition($name, $definition),
            default => $definition,
        };
    }

    /**
     * Runtime lifetime ownership lives in InvocationManager::get(). This layer
     * only decides whether a safe singleton value may use the optional external
     * definition cache; it no longer maintains a second in-process singleton map.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function getFromCacheOrResolve(string $name, bool $skipExternalCache = false): mixed
    {
        if ($this->repository->getDefinitionLifetime($name) !== LifetimeEnum::Singleton
            || $skipExternalCache
            || !$this->repository->usesDefinitionCacheFor($name)
        ) {
            return $this->resolveDefinition($name);
        }

        return $this->resolveSingletonDefinition($name);
    }

    /**
     * @throws \Throwable
     */
    private function ignoreDefinitionCacheFailure(Throwable $failure): void
    {
        if (!$this->repository->isDefinitionCacheFailOpen()) {
            throw $failure;
        }
    }

    /**
     * @throws \Throwable
     */
    private function persistDefinition(
        CacheItemPoolInterface $cache,
        CacheItemInterface $item,
        mixed $value,
    ): void {
        try {
            $item->set($value);
            if (!$cache->save($item)) {
                throw new ContainerException('Definition cache write failed.');
            }
        } catch (Throwable $failure) {
            $this->ignoreDefinitionCacheFailure($failure);
        }
    }

    /**
     * @return array{CacheItemInterface, bool, mixed}
     * @throws \Psr\Cache\InvalidArgumentException
     */
    private function readCachedDefinition(CacheItemPoolInterface $cache, string $key): array
    {
        $item = $cache->getItem($key);
        $hit = $item->isHit();
        $value = $hit ? $item->get() : null;
        $hit = $hit && $this->repository->shouldPersistDefinitionValue($value);

        return [$item, $hit, $value];
    }

    /**
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function resolveAliasDefinition(string $name, AliasDefinition $definition): mixed
    {
        if ($this->repository->isTracingEnabled()) {
            $this->repository->tracer()->recordDependency($name, $definition->target, 'alias');
        }

        return $this->repository->container()->get($definition->target);
    }

    /**
     * @param array<int, mixed> $definition
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveArrayDefinition(array $definition): mixed
    {
        [$classResolver] = $this->resolvers();
        $class = $definition[0] ?? null;
        if (!is_string($class)) {
            return $definition;
        }
        $method = isset($definition[1]) && is_string($definition[1]) ? $definition[1] : null;
        $resolved = $classResolver->resolve(
            ReflectionResource::getClassReflection($class),
            null,
            $method,
            true,
        );

        return $method !== null ? $resolved->returned : $resolved->instance;
    }

    /**
     * @param array<int|string, mixed> $definition
     * @throws \ReflectionException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveArrayDefinitionTracked(string $name, array $definition): mixed
    {
        $class = $definition[0] ?? null;
        if ($this->repository->isTracingEnabled() && is_string($class)) {
            $this->repository->tracer()->recordDependency($name, $class, 'definition-class');
        }

        return $this->resolveArrayDefinition(array_values($definition));
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveAutowireDefinition(
        string $name,
        AutowireDefinition $definition,
    ): mixed {
        [$classResolver] = $this->resolvers();
        $class = $this->repository->getEnvConcrete($name) ?? $definition->class;
        if ($this->repository->isTracingEnabled()) {
            $this->repository->tracer()->recordDependency($name, $class, 'definition-class');
        }

        return $classResolver->resolve(
            ReflectionResource::getClassReflection($class),
            make: true,
            constructorParameters: $definition->arguments,
            propertyParameters: $definition->properties,
        )->instance;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveClassDefinition(string $name, string $definition): mixed
    {
        [$classResolver] = $this->resolvers();
        if ($this->repository->isTracingEnabled()) {
            $this->repository->tracer()->recordDependency($name, $definition, 'definition-class');
        }

        return $classResolver->resolve(
            ReflectionResource::getClassReflection($definition),
            make: true,
        )->instance;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveClosure(Closure $definition): mixed
    {
        [, $parameterResolver] = $this->resolvers();
        $reflectionFn = ReflectionResource::getFunctionReflection($definition);

        return $definition(...$parameterResolver->resolve($reflectionFn, [], 'constructor'));
    }

    /** @return array{ClassResolver, ParameterResolver} */
    private function resolvers(): array
    {
        $classResolver = $this->classResolver;
        $parameterResolver = $this->parameterResolver;
        if (!$classResolver instanceof ClassResolver || !$parameterResolver instanceof ParameterResolver) {
            $factory = $this->resolverFactory
                ?? throw new ContainerException('Reflection resolver factory is unavailable.');
            [$classResolver, $parameterResolver] = $factory();
            $this->setResolverInstance($classResolver, $parameterResolver);
        }

        return [$classResolver, $parameterResolver];
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function resolveSingletonDefinition(string $name): mixed
    {
        $definitionCache = $this->repository->getDefinitionCache();
        if ($definitionCache === null) {
            return $this->resolveDefinition($name);
        }

        $cacheKey = $this->repository->makeDefinitionCacheKey($name);

        try {
            [$item, $hit, $cachedValue] = $this->readCachedDefinition($definitionCache, $cacheKey);
            if ($hit) {
                return $cachedValue;
            }
        } catch (Throwable $failure) {
            $this->ignoreDefinitionCacheFailure($failure);

            return $this->resolveDefinition($name);
        }

        $value = $this->resolveDefinition($name);
        if ($this->repository->shouldPersistDefinitionValue($value)) {
            $this->persistDefinition($definitionCache, $item, $value);
        }

        return $value;
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function resolveTracked(string $name, bool $skipExternalCache): mixed
    {
        $context = $this->beginResolutionEntry(
            $name,
            "Circular dependency for definition '$name'.",
        );
        $tracing = $this->repository->isTracingEnabled();
        if ($tracing) {
            $stack = $this->definitionStacks[$context] ?? [];
            $parent = end($stack);
            if (is_string($parent) && $parent !== $name) {
                $this->repository->tracer()->recordDependency($parent, $name, 'definition');
            }
            $stack[] = $name;
            $this->definitionStacks[$context] = $stack;
            $this->repository->tracer()->push("def:$name");
        }

        try {
            $resolved = $this->getFromCacheOrResolve($name, $skipExternalCache);
            $this->repository->markResolved($name);

            return $resolved;
        } finally {
            $this->endResolutionEntry($name, $context);
            if ($tracing) {
                array_pop($this->definitionStacks[$context]);
                if ($this->definitionStacks[$context] === []) {
                    unset($this->definitionStacks[$context]);
                }
            }
        }
    }
}
