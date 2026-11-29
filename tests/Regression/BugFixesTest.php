<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Regression;

use DateTimeInterface;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\PreloadGenerator;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;
use Infocyph\InterMix\Internal\ReflectionResource;
use Infocyph\InterMix\Tests\Fixture\NamespacedClosureFactory;
use InvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionClass;
use ReflectionFunction;
use ReflectionMethod;
use stdClass;

interface RegressionTokenSource
{
    public function token(): string;
}

final class RegressionTransientTokenSource implements RegressionTokenSource
{
    private readonly string $value;

    public function __construct(?string $value = null)
    {
        $this->value = $value ?? bin2hex(random_bytes(8));
    }

    #[\Override]
    public function token(): string
    {
        return $this->value;
    }
}

final class RegressionMethodConsumer
{
    public function current(RegressionTokenSource $tokenSource): string
    {
        return $tokenSource->token();
    }
}

it('disables debug tracing without throwing', function () {
    $c = new ConfigurationContainer(uniqid('trace_'));

    $out = $c->options()->enableDebugTracing(false)->end();

    expect($out)->toBe($c)
        ->and($c->tracer()->level())->toBe(TraceLevelEnum::Off);
});

it('generates a syntactically valid preload file', function () {
    $c = new ConfigurationContainer(uniqid('preload_'));
    $file = sys_get_temp_dir() . '/intermix_preload_' . uniqid() . '.php';

    (new PreloadGenerator())->generate($c, $file);

    $cmd = '"' . PHP_BINARY . '" -l "' . $file . '"';
    exec($cmd, $output, $code);

    expect($code)->toBe(0);
});

it('supports pure PSR-6 pools when resolving definitions', function () {
    $pool = new class () implements CacheItemPoolInterface {
        /** @var array<string, CacheItemInterface> */
        private array $deferred = [];

        /** @var array<string, mixed> */
        private array $store = [];

        #[\Override]
        public function getItem(string $key): CacheItemInterface
        {
            $hit = array_key_exists($key, $this->store);
            $value = $hit ? $this->store[$key] : null;

            return new class ($key, $value, $hit) implements CacheItemInterface {
                public function __construct(
                    private string $key,
                    private mixed $value,
                    private bool $hit,
                ) {
                }

                #[\Override]
                public function getKey(): string
                {
                    return $this->key;
                }

                #[\Override]
                public function get(): mixed
                {
                    return $this->value;
                }

                #[\Override]
                public function isHit(): bool
                {
                    return $this->hit;
                }

                #[\Override]
                public function set(mixed $value): static
                {
                    $this->value = $value;
                    $this->hit = true;
                    return $this;
                }

            #[\Override]
            public function expiresAt(?DateTimeInterface $expiration): static
            {
                $this->value = [$this->value, $expiration];

                return $this;
            }

            #[\Override]
            public function expiresAfter(int|\DateInterval|null $time): static
            {
                $this->hit = $this->hit && $time !== -1;

                return $this;
            }
        };
        }

        /** @return iterable<string, CacheItemInterface> */
        #[\Override]
        public function getItems(array $keys = []): iterable
        {
            foreach ($keys as $key) {
                yield $key => $this->getItem($key);
            }
        }

        #[\Override]
        public function hasItem(string $key): bool
        {
            return array_key_exists($key, $this->store);
        }

        #[\Override]
        public function clear(): bool
        {
            $this->store = [];
            $this->deferred = [];
            return true;
        }

        #[\Override]
        public function deleteItem(string $key): bool
        {
            unset($this->store[$key], $this->deferred[$key]);
            return true;
        }

        #[\Override]
        public function deleteItems(array $keys): bool
        {
            foreach ($keys as $key) {
                $this->deleteItem($key);
            }
            return true;
        }

        #[\Override]
        public function save(CacheItemInterface $item): bool
        {
            $this->store[$item->getKey()] = $item->get();
            return true;
        }

        #[\Override]
        public function saveDeferred(CacheItemInterface $item): bool
        {
            $this->deferred[$item->getKey()] = $item;
            return true;
        }

        #[\Override]
        public function commit(): bool
        {
            foreach ($this->deferred as $key => $item) {
                $this->save($item);
                unset($this->deferred[$key]);
            }
            return true;
        }
    };

    $c = new ConfigurationContainer(uniqid('psr6_'));
    $c->definitions()
        ->enableDefinitionCache($pool)
        ->bind('answer', fn () => 42);

    expect($c->get('answer'))->toBe(42)
        ->and($c->get('answer'))->toBe(42);
});

it('does not reuse non-constructor method parameter resolution values across calls', function () {
    $c = new ConfigurationContainer(uniqid('method_args_'));
    $c->definitions()->bind(
        RegressionTokenSource::class,
        fn () => new RegressionTransientTokenSource(),
        LifetimeEnum::Transient,
    );

    $first = $c->call(RegressionMethodConsumer::class, 'current');
    $second = $c->call(RegressionMethodConsumer::class, 'current');

    expect($first)->not->toBe($second);
});

it('does not reuse closure parameter resolution across different closures', function () {
    $c = new ConfigurationContainer(uniqid('closure_args_'));
    $c->definitions()->bind(
        RegressionTokenSource::class,
        fn () => new RegressionTransientTokenSource(),
        LifetimeEnum::Transient,
    );

    $noArgResult = $c->call(static fn (): string => 'ok');
    $token = $c->call(static fn (RegressionTokenSource $tokenSource): string => $tokenSource->token());

    if (!is_string($token)) {
        throw new \RuntimeException('Expected a string token.');
    }
    expect($noArgResult)->toBe('ok')
        ->and(strlen($token))->toBeGreaterThan(0);
});

it('distinguishes namespaced method closures on PHP 8.4', function () {
    $container = new ConfigurationContainer(uniqid('namespaced_closure_args_'));

    [$withoutArguments, $withArgument] = NamespacedClosureFactory::invoke($container);

    testRequireInstance($withArgument, stdClass::class);
    expect($withoutArguments)->toBe('ok');
});

it('dispatches interface reflection and rejects malformed callable arrays', function () {
    $reflection = ReflectionResource::getReflection(RegressionTokenSource::class);
    expect($reflection)->toBeInstanceOf(ReflectionClass::class)
        ->and($reflection->getName())->toBe(RegressionTokenSource::class);

    expect(static fn(): ReflectionMethod|ReflectionFunction => ReflectionResource::getCallableReflection([RegressionTokenSource::class, 'token', 'extra']))
        ->toThrow(InvalidArgumentException::class);
});
