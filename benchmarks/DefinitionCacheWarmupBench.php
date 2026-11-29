<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use PhpBench\Attributes\Iterations;
use PhpBench\Attributes\Revs;
use PhpBench\Attributes\Warmup;
use Psr\Cache\CacheItemPoolInterface;

require_once __DIR__ . '/DefinitionCacheBench.php';

#[Revs(1)]
#[Iterations(3)]
#[Warmup(1)]
final class DefinitionCacheWarmupBench
{
    /**
     * @throws \Exception
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function benchBulkWarmup10(): void
    {
        $this->warm(10, true);
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function benchBulkWarmup100(): void
    {
        $this->warm(100, true);
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function benchBulkWarmup1000(): void
    {
        $this->warm(1000, true);
    }

    /**
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function benchGenerationRotation(): void
    {
        $pool = Cache::memory('intermix.rotation');
        $this->warmupBuilder(100, $pool, 'release-1')->warmDefinitionCache();
        $this->warmupBuilder(100, $pool, 'release-2')->warmDefinitionCache();
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    public function benchSequentialWarmup100(): void
    {
        $this->warm(100, false);
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    public function benchUncachedSingletonScalarResolve(): void
    {
        ContainerBuilder::create(uniqid('__definition_cache_uncached__', true))
            ->factory(
                'value',
                FactoryDefinition::staticFactory(DefinitionCacheBenchFactory::class, 'value'),
            )
            ->build()
            ->get('value');
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\CacheLayer\Exceptions\CacheInvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \LogicException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function warm(int $count, bool $bulk): void
    {
        $builder = $this->warmupBuilder(
            $count,
            Cache::memory('intermix.warm.' . $count),
            'release-1',
        );
        if ($bulk) {
            $builder->warmDefinitionCache();

            return;
        }

        $container = $builder->build();
        for ($index = 0; $index < $count; ++$index) {
            $container->get('value.' . $index);
        }
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     * @throws \ReflectionException
     */
    private function warmupBuilder(
        int $count,
        CacheItemPoolInterface $pool,
        string $generation,
    ): ContainerBuilder {
        $builder = ContainerBuilder::create(uniqid('__definition_cache_warm__', true))
            ->definitionCache($pool, 'benchmark', $generation);
        for ($index = 0; $index < $count; ++$index) {
            $id = 'value.' . $index;
            $builder
                ->factory(
                    $id,
                    FactoryDefinition::staticFactory(DefinitionCacheBenchFactory::class, 'value'),
                )
                ->cacheDefinition($id);
        }

        return $builder;
    }
}
