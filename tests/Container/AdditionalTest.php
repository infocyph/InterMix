<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Closure;
use DateTimeImmutable;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Internal\ClassResolution;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Support\DebugTracer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\PreloadGenerator;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use Infocyph\InterMix\Tests\Fixture\DemoProvider;
use Infocyph\InterMix\Tests\Fixture\DummyLogger;
use Infocyph\InterMix\Tests\Fixture\FooService;
use Infocyph\InterMix\Tests\Fixture\PaymentGateway;
use Infocyph\InterMix\Tests\Fixture\PaypalGateway;
use Infocyph\InterMix\Tests\Fixture\StripeGateway;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use RuntimeException;
use stdClass;

final class FailingMakeTarget
{
    public function required(string $value): string
    {
        return $value;
    }
}

interface ContextLogger
{
    public function channel(): string;
}

final class OrderLogger implements ContextLogger
{
    #[\Override]
    public function channel(): string
    {
        return 'order';
    }
}

final class BillingLogger implements ContextLogger
{
    #[\Override]
    public function channel(): string
    {
        return 'billing';
    }
}

final class OrderService
{
    public function __construct(public ContextLogger $logger) {}
}

final class BillingService
{
    public function __construct(public ContextLogger $logger) {}
}

final class LazyTaggedProbe
{
    public function __construct(public int $id) {}
}

final class TagEvent {}

final class TaggedListener
{
    public function __construct(public string $name) {}

    public function handle(object $event): string
    {
        return $this->name . ':' . $event::class;
    }
}

final class CompiledDep {}

final class CompiledSvc
{
    public function __construct(public CompiledDep $dep) {}
}

final class ScopeSeedDependency {}

final class SpyCacheItem implements CacheItemInterface
{
    public function __construct(
        private readonly string $key,
        private mixed $value = null,
        private bool $hit = false,
    ) {}

    #[\Override]
    public function expiresAfter(int|\DateInterval|null $time): static
    {
        return $this;
    }

    #[\Override]
    public function expiresAt(?\DateTimeInterface $expiration): static
    {
        return $this;
    }

    #[\Override]
    public function get(): mixed
    {
        return $this->value;
    }

    #[\Override]
    public function getKey(): string
    {
        return $this->key;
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

        return $this;
    }
}

final class SpyCachePool implements CacheItemPoolInterface
{
    /** @var array<string, SpyCacheItem> */
    public array $items = [];

    /** @var array<int, mixed> */
    public array $savedValues = [];

    #[\Override]
    public function clear(): bool
    {
        $this->items = [];
        $this->savedValues = [];

        return true;
    }

    #[\Override]
    public function commit(): bool
    {
        return true;
    }

    #[\Override]
    public function deleteItem(string $key): bool
    {
        unset($this->items[$key]);

        return true;
    }

    #[\Override]
    public function deleteItems(array $keys): bool
    {
        foreach ($keys as $key) {
            unset($this->items[$key]);
        }

        return true;
    }

    #[\Override]
    public function getItem(string $key): CacheItemInterface
    {
        if (!isset($this->items[$key])) {
            $this->items[$key] = new SpyCacheItem($key, null, false);
        }

        return $this->items[$key];
    }

    /** @return iterable<string, CacheItemInterface> */
    #[\Override]
    public function getItems(array $keys = []): iterable
    {
        $items = [];
        foreach ($keys as $key) {
            $items[$key] = $this->getItem($key);
        }

        return $items;
    }

    #[\Override]
    public function hasItem(string $key): bool
    {
        return isset($this->items[$key]) && $this->items[$key]->isHit();
    }

    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        $stored = new SpyCacheItem($item->getKey(), $item->get(), true);
        $this->items[$item->getKey()] = $stored;
        $this->savedValues[] = $item->get();

        return true;
    }

    #[\Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }
}

it('collects a readable trace', function () {
    $c = new ConfigurationContainer('intermix')->options()->enableDebugTracing();
    $c->definitions()->bind(FooService::class, fn() => new FooService());

    $trace = $c->end()->debug(FooService::class);

    expect(implode(' ', array_column($trace, 'msg')))->toContain(FooService::class);
});

it('switches concrete by environment', function () {
    $c = new ConfigurationContainer('intermix')
        ->options()->setEnvironment('prod')
        ->registration()->end();

    $c->options()->bindInterfaceForEnv('prod', PaymentGateway::class, StripeGateway::class);
    $c->options()->bindInterfaceForEnv('test', PaymentGateway::class, PaypalGateway::class);

    $gw = $c->make(PaymentGateway::class);

    expect($gw)->toBeInstanceOf(StripeGateway::class);
    $gateway = testRequireInstance($gw, StripeGateway::class);
    expect($gateway->pay(10))->toBe('stripe:10');
});

it('defers initialisation when lazy-loading is enabled', function () {
    $flag = false;
    $c = new ConfigurationContainer('intermix')->options()->enableLazyLoading();

    $c->definitions()->bind('heavy', function () use (&$flag) {
        $flag = true;

        return 123;
    });

    expect($flag)->toBeFalse();          // nothing executed yet
    $val = $c->end()->get('heavy');
    expect($flag)->toBeTrue()->and($val)->toBe(123);
});

it('honours singleton vs transient vs scoped lifetimes', function () {
    $c = new ConfigurationContainer('intermix');

    // singleton
    $c->definitions()->bind('uniq', fn() => new stdClass(), LifetimeEnum::Singleton);
    expect($c->get('uniq'))->toBe($c->get('uniq'));

    // transient
    $c->definitions()->bind('trans', fn() => new stdClass(), LifetimeEnum::Transient);
    expect($c->get('trans'))->not->toBe($c->get('trans'));

    // scoped
    $c->definitions()->bind('scoped', fn() => new stdClass(), LifetimeEnum::Scoped);
    $first = $c->get('scoped');

    $c->getRepository()->setScope('next-request');
    $second = $c->get('scoped');

    expect($first)->not->toBe($second);
});

it('stores resolved entries only through lifetime-aware keys', function () {
    $c = new ConfigurationContainer(uniqid('lifetime_keys_'));
    $repo = $c->getRepository();

    $c->definitions()->bind('svc.singleton', fn() => new stdClass(), LifetimeEnum::Singleton);
    $c->definitions()->bind('svc.scoped', fn() => new stdClass(), LifetimeEnum::Scoped);
    $c->definitions()->bind('svc.transient', fn() => new stdClass(), LifetimeEnum::Transient);

    testEnterScope($c, 'request-a');
    $c->get('svc.singleton');
    $c->get('svc.scoped');
    $c->get('svc.transient');

    expect($repo->hasResolved('svc.singleton'))->toBeTrue()
        ->and($repo->hasResolved('svc.scoped'))->toBeFalse()
        ->and($repo->hasResolvedScoped('request-a', 'svc.scoped'))->toBeTrue()
        ->and($repo->hasResolved('svc.transient'))->toBeFalse()
        ->and($repo->hasResolvedScoped('request-a', 'svc.transient'))->toBeFalse();

    testLeaveScope($c);
});

it('honours transient and scoped lifetimes for class-string definitions', function () {
    $c = new ConfigurationContainer(uniqid('class_string_lifetimes_'));
    $c->definitions()->bind('class.transient', stdClass::class, LifetimeEnum::Transient);
    $c->definitions()->bind('class.scoped', stdClass::class, LifetimeEnum::Scoped);

    expect($c->get('class.transient'))->not->toBe($c->get('class.transient'));

    testEnterScope($c, 'request-a');
    $firstScoped = $c->get('class.scoped');
    expect($firstScoped)->toBe($c->get('class.scoped'));
    testLeaveScope($c);

    testEnterScope($c, 'request-b');
    expect($c->get('class.scoped'))->not->toBe($firstScoped);
    testLeaveScope($c);
});

it('reads scoped getReturn values from the current scope key', function () {
    $c = new ConfigurationContainer(uniqid('scope_return_'));
    $repo = $c->getRepository();
    $c->definitions()->bind('scope.return', fn() => new stdClass(), LifetimeEnum::Scoped);
    $repo->setResolved('scope.return', ['instance' => new stdClass(), 'returned' => 'stale-base']);

    $repo->setScope('request-1');
    $repo->setResolvedScoped('request-1', 'scope.return', new ClassResolution(new stdClass(), 'scope-1', true));
    $first = $c->getReturn('scope.return');

    $repo->setScope('request-2');
    $repo->setResolvedScoped('request-2', 'scope.return', new ClassResolution(new stdClass(), 'scope-2', true));
    $second = $c->getReturn('scope.return');

    expect($first)->toBe('scope-1')
        ->and($second)->toBe('scope-2');
});

it('routes call() definition IDs through lifetime-aware get()', function () {
    $c = new ConfigurationContainer(uniqid('call_lifetime_'));
    $c->definitions()->bind('svc.scoped', fn() => new stdClass(), LifetimeEnum::Scoped);
    $c->definitions()->bind('svc.transient', fn() => new stdClass(), LifetimeEnum::Transient);

    testEnterScope($c, 'request-a');
    $firstScoped = $c->call('svc.scoped');
    $secondScoped = $c->call('svc.scoped');
    $firstTransient = $c->call('svc.transient');
    $secondTransient = $c->call('svc.transient');

    expect($firstScoped)->toBe($secondScoped)
        ->and($firstTransient)->not->toBe($secondTransient)
        ->and($c->getRepository()->hasResolvedScoped('request-a', 'svc.scoped'))->toBeTrue()
        ->and($c->getRepository()->hasResolvedScoped('request-a', 'svc.transient'))->toBeFalse();
});

it('factory binding is deferred until lifetime selection', function () {
    $c = new ConfigurationContainer(uniqid('factory_deferred_'));
    $repo = $c->getRepository();

    $pending = $c->factory(
        'factory.db',
        static fn(Container $container): stdClass => testRequireInstance($container->get(stdClass::class), stdClass::class),
    );

    expect($repo->hasFunctionReference('factory.db'))->toBeFalse();

    $pending->scoped();

    expect($repo->hasFunctionReference('factory.db'))->toBeTrue()
        ->and($repo->getDefinitionLifetime('factory.db'))->toBe(LifetimeEnum::Scoped);
});

it('offers the same sugar directly on DefinitionManager', function (string $objectId, string $valueId) {
    $c = new ConfigurationContainer(uniqid('mp_'));
    $def = $c->definitions();

    // (1) property assignment on the manager
    $def->{$objectId} = fn(): stdClass => new stdClass();

    // (2) array assignment
    $def[$valueId] = fn(): string => 'BAR';

    // ------------- resolve through *container* -------------
    expect($c->get($objectId))
        ->toBeInstanceOf(stdClass::class)
        ->and($c->get($valueId))->toBe('BAR')
        ->and($def($objectId))->toBe($c->get($objectId))
        ->and($def->{$valueId})->toBe('BAR')
        ->and($def[$objectId])->toBeInstanceOf(stdClass::class);

    // ------------- resolve directly through manager -------------
    // ArrayAccess on manager

    // (3) fluent chain keeps working and ends back on Container
    $result = $def
        ->bind('answer', fn() => 42)
        ->options()
        ->enableLazyLoading()
        ->end();

    expect($result)->toBe($c)
        ->and($c->get('answer'))->toBe(42);
})->with([['fooSvc', 'barSvc'], ['service.object', 'service.value']]);

it('generates a preload list', function () {
    $c = new ConfigurationContainer('intermix');
    $file = sys_get_temp_dir() . '/_preload.php';
    (new PreloadGenerator())->generate($c, $file);

    expect(is_file($file))->toBeTrue()
        ->and(file_get_contents($file))
        ->toContain('declare(strict_types=1);')
        ->not->toContain('opcache_compile_file');
});

it('fails safely when a generated file directory does not exist', function () {
    $c = new ConfigurationContainer(uniqid('missing_generated_directory_'));
    $directory = sys_get_temp_dir() . '/intermix-missing-' . uniqid();

    expect(fn() => $c->compileTo($directory . '/compiled.php'))
        ->toThrow(RuntimeException::class)
        ->and(fn() => (new PreloadGenerator())->generate($c, $directory . '/preload.php'))
        ->toThrow(RuntimeException::class);
});

it('isolates resolved instances per scope', function () {
    $c = new ConfigurationContainer('intermix');
    $c->definitions()->bind('obj', fn() => new stdClass(), lifetime: LifetimeEnum::Scoped);

    $a = $c->get('obj');
    $c->getRepository()->setScope('child');
    $b = $c->get('obj');

    expect($a)->not->toBe($b);
});

it('imports a supplied service provider through the builder', function () {
    $runtime = ContainerBuilder::create(uniqid('provider_'))
        ->import(new DemoProvider())
        ->build();

    expect($runtime->get(FooService::class))->toBeInstanceOf(FooService::class);
});

it('uses explicit PSR-11 reads for internally registered definitions', function () {
    $c = new ConfigurationContainer(uniqid('explicit_reads_'));
    $c->definitions()->bind('logger', fn() => new DummyLogger());
    $c->definitions()->bind('cfg', fn() => ['debug' => true, 'dsn' => 'mysql://dummy']);

    expect($c->get('logger'))->toBeInstanceOf(DummyLogger::class)
        ->and($c->get('logger'))->toBe($c->get('logger'))
        ->and($c->get('cfg'))->toHaveKey('debug', true);
});
it('resolves findByTag() eagerly and tagged() lazily', function () {
    $c = new ConfigurationContainer(uniqid('tag_modes_'));
    $eagerBuilt = 0;
    $lazyBuilt = 0;
    $event = new TagEvent();

    $c->definitions()->bind('event.eager', function () use (&$eagerBuilt) {
        $eagerBuilt++;

        return new TaggedListener('eager');
    }, tags: ['event.eager']);
    $c->definitions()->bind('event.lazy', function () use (&$lazyBuilt) {
        $lazyBuilt++;

        return new TaggedListener('lazy');
    }, tags: ['event.lazy']);

    $resolved = $c->findByTag('event.eager');
    expect($eagerBuilt)->toBe(1)
        ->and($resolved['event.eager'])->toBeInstanceOf(TaggedListener::class)
        ->and(testRequireInstance($resolved['event.eager'], TaggedListener::class)->handle($event))->toBe('eager:' . TagEvent::class);

    $lazyResolvers = $c->tagged('event.lazy');
    expect($lazyBuilt)->toBe(0);

    foreach ($lazyResolvers as $listener) {
        expect($listener)->toBeInstanceOf(TaggedListener::class)
            ->and(testRequireInstance($listener, TaggedListener::class)->handle($event))->toBe('lazy:' . TagEvent::class);
    }

    expect($lazyBuilt)->toBe(1);
});

it('lets me wire and use services in one-liners', function () {
    $c = new ConfigurationContainer(uniqid('e2e_'));

    $c->definitions()->bind('logger', fn() => new DummyLogger());
    $c->definitions()->bind('now', fn() => new DateTimeImmutable());

    // the manager can re-use them transparently
    $def = $c->definitions();
    $def->bind('greeter', function () use ($c) {
        testRequireInstance($c->get('logger'), DummyLogger::class)->log('greeted');

        return 'Hello @ ' . testRequireInstance($c->get('now'), DateTimeImmutable::class)->format('c');
    });

    $msg = $c->get('greeter');

    expect($msg)
        ->toStartWith('Hello @ ')
        ->and(testRequireInstance($c->get('logger'), DummyLogger::class)->records)->toHaveCount(1);
});

it('applies environment-scoped lifetime/tag overrides', function () {
    $c = new ConfigurationContainer(uniqid('env_meta_'));

    $c->definitions()->bind('svc', fn() => new stdClass(), LifetimeEnum::Singleton, ['base']);
    $c->definitions()->bind('123', static fn(): stdClass => new stdClass(), tags: ['base']);
    $c->options()
        ->setDefinitionMetaForEnv('test', 'svc', LifetimeEnum::Transient, ['env-only'])
        ->setDefinitionMetaForEnv('test', '123', tags: ['env-only'])
        ->setEnvironment('test')
        ->end();

    $a = $c->get('svc');
    $b = $c->get('svc');

    expect($a)->not->toBe($b)
        ->and($c->findByTag('env-only'))->toHaveKey('svc')
        ->and($c->findByTag('base'))->not->toHaveKey('svc')
        ->and($c->findByTag('env-only')[123])->toBeInstanceOf(stdClass::class)
        ->and($c->findByTag('base'))->not->toHaveKey('123');
});

it('supports first-class scope lifecycle API', function () {
    $c = new ConfigurationContainer(uniqid('scope_api_'));
    $c->definitions()->bind('scoped_obj', fn() => new stdClass(), LifetimeEnum::Scoped);

    $first = testEnterScope($c, 'req-1')->get('scoped_obj');
    $same = $c->get('scoped_obj');

    testLeaveScope($c);
    $second = testEnterScope($c, 'req-2')->get('scoped_obj');

    expect($first)->toBe($same)
        ->and($first)->not->toBe($second);
});

it('restores parent scope after nested withinScope', function () {
    $c = new ConfigurationContainer(uniqid('nested_scope_'));
    $c->definitions()->bind('scoped_obj', fn() => new stdClass(), LifetimeEnum::Scoped);

    $outerFirst = testEnterScope($c, 'outer')->get('scoped_obj');
    $inner = $c->withinScope('inner', fn(Container $scoped): mixed => $scoped->get('scoped_obj'));
    $outerAgain = $c->get('scoped_obj');

    expect($inner)->not->toBe($outerFirst)
        ->and($outerAgain)->toBe($outerFirst);
});

it('exposes seeded instances only inside their scope', function () {
    $c = new ConfigurationContainer(uniqid('seeded_scope_'));
    $global = new stdClass();
    $scoped = new stdClass();
    $c->definitions()->bind('runtime.value', $global);

    $inside = $c->withinScope(
        'request',
        static fn(Container $container): mixed => $container->get('runtime.value'),
        ['runtime.value' => $scoped],
    );

    expect($inside)->toBe($scoped)
        ->and($c->get('runtime.value'))->toBe($global);
});

it('injects seeded instances by type without registering definitions', function () {
    $c = new ConfigurationContainer(uniqid('seeded_injection_'));
    $seeded = new ScopeSeedDependency();

    $resolved = $c->withinScope(
        'request',
        static fn(ConfigurationContainer $container): mixed => $container->call(
            static fn(ScopeSeedDependency $dependency): ScopeSeedDependency => $dependency,
        ),
        [ScopeSeedDependency::class => $seeded],
    );
    $outside = $c->call(
        static fn(ScopeSeedDependency $dependency): ScopeSeedDependency => $dependency,
    );

    expect($resolved)->toBe($seeded)
        ->and($outside)->not->toBe($seeded);
});

it('supports null scope seeds and restores outer seeds after nesting', function () {
    $c = new ConfigurationContainer(uniqid('nested_seeded_scope_'));
    $outer = new stdClass();
    $inner = new stdClass();

    testEnterScope($c, 'outer', ['value' => $outer, 'nullable' => null]);
    $innerResolved = $c->withinScope(
        'inner',
        static fn(Container $container): mixed => $container->get('value'),
        ['value' => $inner],
    );

    expect($innerResolved)->toBe($inner)
        ->and($c->get('value'))->toBe($outer)
        ->and($c->get('nullable'))->toBeNull();

    testLeaveScope($c);
});

it('isolates singleton definition resolution cache per environment', function () {
    $c = new ConfigurationContainer(uniqid('env_isolation_'));

    $c->options()
        ->bindInterfaceForEnv('prod', PaymentGateway::class, StripeGateway::class)
        ->bindInterfaceForEnv('test', PaymentGateway::class, PaypalGateway::class)
        ->setEnvironment('prod')
        ->end();
    $c->definitions()->bind('gateway', fn() => $c->make(PaymentGateway::class), LifetimeEnum::Singleton);

    $prodA = $c->get('gateway');
    $prodB = $c->get('gateway');

    $c->setEnvironment('test');
    $testA = $c->get('gateway');
    $testB = $c->get('gateway');

    $c->setEnvironment('prod');
    $prodC = $c->get('gateway');

    expect($prodA)->toBeInstanceOf(StripeGateway::class)
        ->and($prodA)->toBe($prodB)
        ->and($testA)->toBeInstanceOf(PaypalGateway::class)
        ->and($testA)->toBe($testB)
        ->and($testA)->not->toBe($prodA)
        ->and($prodC)->toBeInstanceOf(StripeGateway::class)
        ->and($prodC)->not->toBe($prodA);
});

it('exports a dependency graph from tracer instrumentation', function () {
    $c = new ConfigurationContainer(uniqid('graph_'));
    $c->options()->enableDebugTracing(true, TraceLevelEnum::Verbose)->end();

    $c->definitions()->bind('dep', fn() => new stdClass());
    $c->definitions()->bind('root', fn(): mixed => $c->get('dep'));

    $c->get('root');
    $graph = $c->exportGraph(clear: true);

    $hasEdge = false;
    foreach ($graph['edges'] as $edge) {
        if ($edge['from'] === 'root' && $edge['to'] === 'dep') {
            $hasEdge = true;

            break;
        }
    }

    expect($graph['nodes'])->toContain('root', 'dep')
        ->and($hasEdge)->toBeTrue();
});

it('preserves numeric service identifiers as strings in exported graph nodes', function (): void {
    $tracer = newTracer();
    $tracer->recordDependency('0', '123');
    expect($tracer->dependencyGraph()['nodes'])->toBe(['0', '123']);
});

it('accumulates dependency edge counts and clears graph state', function () {
    $c = new ConfigurationContainer(uniqid('graph_counts_'));
    $c->options()->enableDebugTracing(true, TraceLevelEnum::Verbose)->end();

    $c->definitions()->bind('dep', fn() => new stdClass(), LifetimeEnum::Transient);
    $c->definitions()->bind('root', fn(): mixed => $c->get('dep'), LifetimeEnum::Transient);

    $c->get('root');
    $c->get('root');

    $graph = $c->exportGraph();
    $edgeCount = null;
    foreach ($graph['edges'] as $edge) {
        if ($edge['from'] === 'root' && $edge['to'] === 'dep') {
            $edgeCount = $edge['count'];

            break;
        }
    }

    $c->exportGraph(clear: true);
    $empty = $c->exportGraph();

    expect($edgeCount)->toBe(2)
        ->and($empty['nodes'])->toBe([])
        ->and($empty['edges'])->toBe([]);
});

it('restores tracer configuration after debug inspection', function () {
    $c = new ConfigurationContainer(uniqid('debug_restore_'));
    $tracer = $c->tracer();
    $tracer->setLevel(TraceLevelEnum::Off);
    $tracer->setCaptureLocation(false);

    $c->debug('missing.service');

    expect($tracer->level())->toBe(TraceLevelEnum::Off)
        ->and($tracer->isCaptureLocationEnabled())->toBeFalse();
});

it('keeps the repository tracing gate synchronized with direct tracer changes', function () {
    $c = new ConfigurationContainer(uniqid('tracing_gate_'));
    $repository = $c->getRepository();
    $tracer = $c->tracer();

    expect($repository->isTracingEnabled())->toBeFalse();

    $tracer->setLevel(TraceLevelEnum::Node);
    expect($repository->isTracingEnabled())->toBeTrue();

    $tracer->setLevel(TraceLevelEnum::Off);
    expect($repository->isTracingEnabled())->toBeFalse();
});

it('does not leak resolved-resource state when make() fails', function () {
    $c = new ConfigurationContainer(uniqid('make_leak_'));

    $target = testRequireInstance($c->make(FailingMakeTarget::class), FailingMakeTarget::class);
    expect(fn(): mixed => $c->invoke([$target, 'required']))
        ->toThrow(ContainerException::class);

    $resolved = $c->getRepository()->getResolvedResource();

    expect(array_key_exists(FailingMakeTarget::class, $resolved))->toBeFalse()
        ->and($c->getRepository()->getResolvedResourceFor(FailingMakeTarget::class))->toBeNull();
});

it('allows class-string self binding and rejects scalar self aliases', function () {
    $c = new ConfigurationContainer(uniqid('self_bind_'));
    $c->definitions()->bind(CompiledDep::class, CompiledDep::class);

    expect($c->get(CompiledDep::class))->toBeInstanceOf(CompiledDep::class);

    expect(fn() => $c->definitions()->bind('foo', 'foo'))
        ->toThrow(ContainerException::class);
});

it('does not persist runtime objects to PSR-6 definition cache by default', function () {
    $pool = new SpyCachePool();
    $c = new ConfigurationContainer(uniqid('cache_safe_'));
    $c->definitions()->enableDefinitionCache($pool);
    $c->definitions()->bind('unsafe.obj', fn() => new stdClass());
    $c->definitions()->bind('safe.cfg', ['a' => 1, 'b' => ['c' => 2]]);

    $c->get('unsafe.obj');
    $c->get('safe.cfg');

    expect($pool->savedValues)->toHaveCount(1)
        ->and($pool->savedValues[0])->toBe(['a' => 1, 'b' => ['c' => 2]]);
});

it('accepts native PHP callables and removes string callable parsing', function () {
    $c = new ConfigurationContainer(uniqid('native_callable_'));
    expect(new \ReflectionClass($c)->hasMethod('parseCallable'))->toBeFalse()
        ->and($c->invoke(static fn(): string => 'ok'))->toBe('ok');
});
it('supports contextual binding per consumer', function () {
    $c = new ConfigurationContainer(uniqid('contextual_'));
    $c->when(OrderService::class)->needs(ContextLogger::class)->give(OrderLogger::class);
    $c->when(BillingService::class)->needs(ContextLogger::class)->give(BillingLogger::class);

    $order = testRequireInstance($c->make(OrderService::class), OrderService::class);
    $billing = testRequireInstance($c->make(BillingService::class), BillingService::class);

    expect($order->logger->channel())->toBe('order')
        ->and($billing->logger->channel())->toBe('billing');
});

it('runs lifecycle hooks for resolving and resolved services', function () {
    $c = new ConfigurationContainer(uniqid('hooks_'));
    $events = [];

    $c->onResolving('hook.svc', function (string $id) use (&$events): void {
        $events[] = "resolving:$id";
    });
    $c->onResolved('hook.svc', function (string $id) use (&$events): void {
        $events[] = "resolved:$id";
    });
    $c->definitions()->bind('hook.svc', fn() => new stdClass(), LifetimeEnum::Transient);

    $c->get('hook.svc');

    expect($events)->toBe(['resolving:hook.svc', 'resolved:hook.svc']);
});

it('runs scope-leave lifecycle hooks', function () {
    $c = new ConfigurationContainer(uniqid('hook_scope_'));
    $events = [];

    $c->onScopeLeave('request', function (string $scope) use (&$events): void {
        $events[] = "left:$scope";
    });

    testEnterScope($c, 'request');
    testLeaveScope($c);

    expect($events)->toBe(['left:request']);
});

it('returns lazy tagged resolvers without eager instantiation', function () {
    $c = new ConfigurationContainer(uniqid('tag_lazy_'));
    $built = 0;
    $c->definitions()->bind('lazy.a', function () use (&$built) {
        $built++;

        return new LazyTaggedProbe(1);
    }, tags: ['lazy.tag']);

    $lazy = $c->tagged('lazy.tag');
    expect($built)->toBe(0);

    foreach ($lazy as $svc) {
        expect($svc)->toBeInstanceOf(LazyTaggedProbe::class);
    }

    expect($built)->toBe(1);
});

it('can generate and load compiled resolver maps', function () {
    $path = sys_get_temp_dir() . '/intermix_compiled_' . uniqid() . '.php';

    $source = new ConfigurationContainer(uniqid('compiled_src_'));
    $source->definitions()->bind('compiled.dep', CompiledDep::class);
    $source->definitions()->bind('compiled.svc', CompiledSvc::class);
    $source->compileTo($path);
    expect($source->getRepository()->getCompiledResolver('compiled.svc'))->toBeNull();

    $source->compileTo($path, load: true);
    expect($source->getRepository()->getCompiledResolver('compiled.svc'))->toBeCallable();

    $target = new ConfigurationContainer(uniqid('compiled_tgt_'));
    $target->definitions()->bind('compiled.dep', CompiledDep::class);
    $target->definitions()->bind('compiled.svc', CompiledSvc::class);
    $target->useCompiled($path);

    expect($target->get('compiled.svc'))->toBeInstanceOf(CompiledSvc::class);
});

it('supports bounded reflection cache controls', function () {
    ReflectionResource::clearCache();
    ReflectionResource::setCacheLimit(1);

    ReflectionResource::getClassReflection(stdClass::class);
    ReflectionResource::getClassReflection(DateTimeImmutable::class);
    $stats = ReflectionResource::cacheStats();

    expect($stats['classes'])->toBeLessThanOrEqual(1)
        ->and($stats['limit'])->toBe(1);

    ReflectionResource::setCacheLimit(0);
    ReflectionResource::clearCache();
});

it('provides explicit container validation output', function () {
    $c = new ConfigurationContainer(uniqid('validate_'));
    $c->definitions()->bind('broken.target', 'Missing\\NotFoundClass');

    $issues = $c->validate();

    expect($issues)->not()->toBeEmpty();
    expect(fn() => $c->validate(strict: true))->toThrow(ContainerException::class);
});

function newTracer(
    TraceLevelEnum $level = TraceLevelEnum::Node,
    bool $captureLocation = false,
): DebugTracer {
    return new DebugTracer($level, $captureLocation);
}

it('does not record when level is Off', function () {
    $t = newTracer(TraceLevelEnum::Off);

    $t->push('should be ignored');
    expect($t->getEntries())->toHaveCount(0);
});

it('records a push() at Node level', function () {
    $t = newTracer();

    $t->push('hello world');
    $entries = $t->getEntries();

    expect($entries)->toHaveCount(1)
        ->and($entries[0]->message)->toBe('hello world')
        ->and($entries[0]->level)->toBe(TraceLevelEnum::Node);
});

it('filters out Verbose below current threshold', function () {
    $t = newTracer(TraceLevelEnum::Node);   // default threshold

    $t->push('verbose', TraceLevelEnum::Verbose);
    expect($t->getEntries())->toBeEmpty();
});

it('begins and ends a span with a returned closure', function () {
    $t = newTracer(TraceLevelEnum::Node);

    $close = $t->beginSpan('compile-container');   // returns Closure
    testRequireInstance($close, Closure::class);
    expect($t->getEntries())->toHaveCount(2)
        ->and($t->getEntries()[0]->message)
        ->toContain('start: compile-container');

    // Exporting entries auto-closes active spans; the closer is idempotent.
    $close();

    $entries = $t->getEntries();
    expect($entries)->toHaveCount(2)
        // second entry is the “end” record
        ->and($entries[1]->message)->toContain('end: compile-container');
});

it('toArray() adds Δus between subsequent events', function () {
    $t = newTracer(TraceLevelEnum::Node);

    $t->push('first');
    usleep(500);          // 0.5 ms
    $t->push('second');

    $arr = $t->toArray();

    expect($arr)
        ->toHaveCount(2)
        ->and($arr[0]['Δus'])->toBe(0)
        ->and($arr[1]['Δus'])->toBeGreaterThan(0)
        ->and($t->getEntries())->toBeEmpty();
});

it('dispatches explicit legacy manager call forms with their original precedence', function (): void {
    $container = new ConfigurationContainer(uniqid('manager_call_'));
    $manager = $container->invocation();
    $container->bind('named', static fn(): string => 'definition');
    $container->registration()->registerClosure('registered', static fn(string $value): string => $value, ['value' => 'resource']);
    $container->options()->bindInterfaceForEnv('prod', PaymentGateway::class, StripeGateway::class);
    $container->setEnvironment('prod');

    expect($manager->call('named'))->toBe('definition')
        ->and($manager->call(static fn(): string => 'callable'))->toBe('callable')
        ->and($manager->call('registered'))->toBe('resource')
        ->and($manager->call(PaymentGateway::class, false))->toBeInstanceOf(StripeGateway::class);
    expect(fn(): mixed => $manager->call(static fn(): string => 'callable', 'invalid'))
        ->toThrow(ContainerException::class);
});
