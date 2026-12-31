<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Regression;

use ArrayAccess;
use BadMethodCallException;
use DateInterval;
use DateTimeImmutable;
use DateTimeInterface;
use Error;
use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Invoker;
use Infocyph\InterMix\DI\Invoker\GenericCall;
use Infocyph\InterMix\DI\Support\DebugTracer;
use Infocyph\InterMix\DI\Support\ServiceProviderInterface;
use Infocyph\InterMix\DI\Support\TraceLevelEnum;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Exceptions\NotFoundException;
use Infocyph\InterMix\Fence\Fence;
use Infocyph\InterMix\Internal\AtomicFileWriter;
use Infocyph\InterMix\Remix\MacroMix;
use Infocyph\InterMix\Serializer\ClosureSerializer;
use InvalidArgumentException;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;
use ReflectionMethod;
use RuntimeException;
use stdClass;
use TypeError;

final class ReleaseMethodTarget
{
    public function nullable(): null
    {
        return null;
    }

    public function value(): string
    {
        return 'method-value';
    }
}

final class ReleaseCtorTarget
{
    public function __construct(public mixed $value) {}
}

interface ReleaseA {}
interface ReleaseB {}
interface ReleaseC {}
final class ReleaseAB implements ReleaseA, ReleaseB {}
final class ReleaseOnlyC implements ReleaseC {}

final class ReleaseIntersectionConsumer
{
    public function __construct(public ReleaseA&ReleaseB $dependency) {}
}

final class ReleaseDnfConsumer
{
    public function __construct(public (ReleaseA&ReleaseB)|ReleaseC $dependency) {}
}

final class ReleaseNullableConsumer
{
    public function __construct(public ?ReleaseA $dependency) {}
}

interface ReleasePropertyContract {}
final class ReleasePropertyImplementation implements ReleasePropertyContract {}

final class ReleaseStaticProperty
{
    #[Inject]
    public static ReleasePropertyContract $dependency;
}

final class ReleaseGlobalProperty
{
    #[Inject]
    public ?ReleasePropertyContract $dependency = null;
}

class ReleaseGrandparent
{
    #[Inject('grandparent.value')]
    private string $grandparentValue = '';

    public function grandparentValue(): string
    {
        return $this->grandparentValue;
    }
}

class ReleaseParent extends ReleaseGrandparent {}
final class ReleaseChild extends ReleaseParent {}

final class ReleaseNullProperty
{
    public ?string $value = 'original';
}

final class ReleaseMethodAttribute
{
    /**
     * @param array<int|string, mixed> $options
     * @return array{retries: int, enabled: bool, nothing: mixed, options: array<int|string, mixed>}
     */
    #[Inject(retries: 2, enabled: true, nothing: null, options: ['safe' => true])]
    public function values(int $retries, bool $enabled, mixed $nothing, array $options): array
    {
        return [
            'retries' => $retries,
            'enabled' => $enabled,
            'nothing' => $nothing,
            'options' => $options,
        ];
    }
}

final class ReleaseProviderSideEffectMixin
{
    public static int $constructed = 0;

    public function __construct()
    {
        ++self::$constructed;
    }

    public static function ping(): string
    {
        return 'pong';
    }
}

final class ReleaseRequiredConstructorProvider implements ServiceProviderInterface
{
    public function __construct(public readonly string $required) {}

    #[\Override]
    public function register(ContainerBuilder $builder): void {}
}

/**
 * @method static string ping()
 * @method string unboundInternal(string $format)
 */
final class ReleaseMacroHost
{
    use MacroMix;

    public const ENABLE_LOCK = true;
}

final class ReleaseFence
{
    use Fence;

    public const int FENCE_LIMIT = 1;
}

final class ReleaseCacheItem implements CacheItemInterface
{
    public function __construct(
        private readonly string $key,
        private mixed $value = null,
        private bool $hit = false,
    ) {}

    #[\Override]
    public function expiresAfter(DateInterval|int|null $time): static
    {
        return $this;
    }

    #[\Override]
    public function expiresAt(?DateTimeInterface $expiration): static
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

final class ReleaseCachePool implements CacheItemPoolInterface
{
    public int $clearCalls = 0;

    /** @var array<string, ReleaseCacheItem> */
    public array $items = [];

    #[\Override]
    public function clear(): bool
    {
        ++$this->clearCalls;
        $this->items = [];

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
        return $this->items[$key] ??= new ReleaseCacheItem($key);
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
        return ($this->items[$key] ?? null)?->isHit() ?? false;
    }

    #[\Override]
    public function save(CacheItemInterface $item): bool
    {
        $this->items[$item->getKey()] = new ReleaseCacheItem($item->getKey(), $item->get(), true);

        return true;
    }

    #[\Override]
    public function saveDeferred(CacheItemInterface $item): bool
    {
        return $this->save($item);
    }
}

function releaseContainer(string $suffix): ConfigurationContainer
{
    return new ConfigurationContainer('release-' . $suffix . '-' . uniqid());
}

it('never confuses user arrays with class resolution state', function () {
    $container = releaseContainer('arrays');
    $container->value('instance-array', ['instance' => 'production']);
    $container->value('returned-array', ['returned' => false]);

    expect($container->get('instance-array'))->toBe(['instance' => 'production'])
        ->and($container->get('returned-array'))->toBe(['returned' => false]);
});

it('returns exact explicit method results and rejects missing methods', function () {
    $container = releaseContainer('methods');

    $target = testRequireInstance($container->make(ReleaseMethodTarget::class), ReleaseMethodTarget::class);
    expect($container->invoke([$target, 'value']))->toBe('method-value')
        ->and($container->invoke([$target, 'nullable']))->toBeNull()
        ->and(fn(): mixed => new ReflectionMethod($container, 'invoke')->invoke($container, [$target, 'missing']))->toThrow(TypeError::class);
});

it('keeps PSR has and get semantics consistent', function () {
    $container = releaseContainer('psr');

    expect($container->has(ReleaseMethodTarget::class))->toBeTrue()
        ->and($container->get(ReleaseMethodTarget::class))->toBeInstanceOf(ReleaseMethodTarget::class)
        ->and($container->has('release.missing'))->toBeFalse()
        ->and(fn(): mixed => $container->get('release.missing'))->toThrow(NotFoundException::class);
});

it('invalidates singleton scoped and class registration state', function () {
    $container = releaseContainer('invalidate');
    $container->value('value', 1);
    expect($container->get('value'))->toBe(1);
    $container->value('value', 2);
    expect($container->get('value'))->toBe(2);

    $container->scoped('scoped', static fn() => (object) ['version' => 1]);
    testEnterScope($container, 'request');
    $first = $container->get('scoped');
    $container->scoped('scoped', static fn() => (object) ['version' => 2]);
    expect($container->get('scoped'))->not->toBe($first)->version->toBe(2);
    testLeaveScope($container);

    $container->registration()->registerClass(ReleaseCtorTarget::class, ['value' => 1]);
    expect(testRequireInstance($container->get(ReleaseCtorTarget::class), ReleaseCtorTarget::class)->value)->toBe(1);
    $container->registration()->registerClass(ReleaseCtorTarget::class, ['value' => 2]);
    expect(testRequireInstance($container->get(ReleaseCtorTarget::class), ReleaseCtorTarget::class)->value)->toBe(2);
});

it('namespaces persistent cache and never clears or stores runtime objects', function () {
    $pool = new ReleaseCachePool();
    $pool->save(new ReleaseCacheItem('unrelated', 'keep', true));
    $container = releaseContainer('cache');
    $container->definitions()->enableDefinitionCache($pool, 'deployment-a');
    $container->bind('safe', static fn() => 'one');
    expect($container->get('safe'))->toBe('one');
    $firstKeys = array_keys($pool->items);

    $container->bind('safe', static fn() => 'two');
    expect($container->get('safe'))->toBe('two');
    $container->bind('object', static fn() => new stdClass());
    $container->get('object');
    $container->definitions()->warmDefinitionCache(true);

    expect(array_keys($pool->items))->not->toBe($firstKeys)
        ->and($pool->clearCalls)->toBe(0)
        ->and($pool->hasItem('unrelated'))->toBeTrue();
    foreach ($pool->items as $item) {
        expect($item->get())->not->toBeInstanceOf(stdClass::class);
    }
});

it('supports contextual null, intersections, and DNF alternatives', function () {
    $null = releaseContainer('context-null');
    $null->when(ReleaseNullableConsumer::class)->needs(ReleaseA::class)->give(null);
    expect(testRequireInstance($null->get(ReleaseNullableConsumer::class), ReleaseNullableConsumer::class)->dependency)->toBeNull();

    $intersection = releaseContainer('intersection');
    $intersection->bind(ReleaseA::class, ReleaseAB::class);
    expect(testRequireInstance($intersection->get(ReleaseIntersectionConsumer::class), ReleaseIntersectionConsumer::class)->dependency)->toBeInstanceOf(ReleaseAB::class);

    $dnf = releaseContainer('dnf');
    $dnf->bind(ReleaseC::class, ReleaseOnlyC::class);
    expect(testRequireInstance($dnf->get(ReleaseDnfConsumer::class), ReleaseDnfConsumer::class)->dependency)->toBeInstanceOf(ReleaseOnlyC::class);
});

it('gives explicit named and positional arguments first precedence', function () {
    $container = releaseContainer('precedence');
    $container->value('value', 'definition');
    expect(testRequireInstance($container->make(ReleaseCtorTarget::class, ['value' => 'named']), ReleaseCtorTarget::class)->value)->toBe('named')
        ->and(testRequireInstance($container->make(ReleaseCtorTarget::class, ['positional']), ReleaseCtorTarget::class)->value)->toBe('positional');
});

it('keeps same-line closure plans distinct', function () {
    $container = releaseContainer('closures');
    $container->bind(ReleaseA::class, ReleaseAB::class);
    $container->bind(ReleaseC::class, ReleaseOnlyC::class);
    $closures = [fn(ReleaseA $value): ReleaseA => $value, fn(ReleaseC $value): ReleaseC => $value];

    expect($container->invoke($closures[0]))->toBeInstanceOf(ReleaseAB::class)
        ->and($container->invoke($closures[1]))->toBeInstanceOf(ReleaseOnlyC::class);
});

it('uses structural scope keys and rejects duplicate active names', function () {
    $container = releaseContainer('scope-keys');
    $repository = $container->getRepository();
    $repository->setResolvedScoped('c', 'a@b', 'first');
    $repository->setResolvedScoped('b@c', 'a', 'second');

    expect($repository->getResolvedScopedEntry('c', 'a@b'))->toBe('first')
        ->and($repository->getResolvedScopedEntry('b@c', 'a'))->toBe('second');

    testEnterScope($container, 'request');
    expect(fn() => testEnterScope($container, 'request'))->toThrow(ContainerException::class);
    testLeaveScope($container);
});

it('does not expose process-global container ownership', function () {
    expect(method_exists(Container::class, 'instance'))->toBeFalse()
        ->and(method_exists(Container::class, 'unset'))->toBeFalse();
});
it('keeps make arguments ephemeral', function () {
    $container = releaseContainer('ephemeral');
    $container->registration()->registerClass(ReleaseCtorTarget::class, ['value' => 'permanent']);
    $before = $container->getRepository()->getClassResourceFor(ReleaseCtorTarget::class);

    expect(testRequireInstance($container->make(ReleaseCtorTarget::class, ['value' => 'one-off']), ReleaseCtorTarget::class)->value)->toBe('one-off')
        ->and(testRequireInstance($container->make(ReleaseCtorTarget::class, ['value' => 'now']), ReleaseCtorTarget::class)->value)->toBe('now')
        ->and($container->getRepository()->getClassResourceFor(ReleaseCtorTarget::class))->toBe($before)
        ->and(testRequireInstance($container->make(ReleaseCtorTarget::class), ReleaseCtorTarget::class)->value)->toBe('permanent');
});

it('invokes explicit methods on definition IDs', function () {
    $container = releaseContainer('definition-method');
    $container->bind('service', ReleaseMethodTarget::class);

    $service = testRequireInstance($container->get('service'), ReleaseMethodTarget::class);
    expect($container->invoke([$service, 'value']))->toBe('method-value');
});

it('rejects runtime provider reconfiguration without constructing provider classes', function () {
    ReleaseProviderSideEffectMixin::$constructed = 0;
    $container = releaseContainer('providers');

    expect(fn() => $container->registration()->import(ReleaseProviderSideEffectMixin::class))
        ->toThrow(
            ContainerException::class,
            'Service providers must be imported through ContainerBuilder before runtime finalization.',
        )
        ->and(ReleaseProviderSideEffectMixin::$constructed)->toBe(0)
        ->and(fn() => $container->registration()->import(ReleaseRequiredConstructorProvider::class))
        ->toThrow(
            ContainerException::class,
            'Service providers must be imported through ContainerBuilder before runtime finalization.',
        );
});

it('does not expose ArrayAccess registration on built runtimes', function () {
    $runtime = ContainerBuilder::create(uniqid('release-service-ids-'))
        ->value('7', 'integer')
        ->build();

    expect($runtime)->not->toBeInstanceOf(ArrayAccess::class)
        ->and($runtime->get('7'))->toBe('integer');
});

it('resolves all property injection forms across inheritance', function () {
    $container = releaseContainer('properties');
    $container->options()->setOptions(propertyAttributes: true);
    $container->bind(ReleasePropertyContract::class, ReleasePropertyImplementation::class);
    $container->value('grandparent.value', 'ancestor');
    $container->registration()->registerProperty(ReleaseNullProperty::class, ['value' => null]);

    $container->get(ReleaseStaticProperty::class);
    expect(ReleaseStaticProperty::$dependency)->toBeInstanceOf(ReleasePropertyImplementation::class)
        ->and(testRequireInstance($container->get(ReleaseGlobalProperty::class), ReleaseGlobalProperty::class)->dependency)->toBeInstanceOf(ReleasePropertyImplementation::class)
        ->and(testRequireInstance($container->get(ReleaseChild::class), ReleaseChild::class)->grandparentValue())->toBe('ancestor')
        ->and(testRequireInstance($container->get(ReleaseNullProperty::class), ReleaseNullProperty::class)->value)->toBeNull();
});

it('preserves mixed method-level Inject values', function () {
    $container = releaseContainer('mixed-attribute');
    $container->options()->setOptions(methodAttributes: true);

    $target = testRequireInstance($container->make(ReleaseMethodAttribute::class), ReleaseMethodAttribute::class);
    expect($container->invoke([$target, 'values'], [
        'retries' => 2,
        'enabled' => true,
        'nothing' => null,
        'options' => ['safe' => true],
    ]))->toBe([
        'retries' => 2,
        'enabled' => true,
        'nothing' => null,
        'options' => ['safe' => true],
    ]);
});

it('locks attribute resolver resolver hook and option mutation', function () {
    $container = releaseContainer('lock');
    $container->lock();

    expect(fn() => $container->setResolverClass(GenericCall::class))->toThrow(ContainerException::class)
        ->and(fn() => $container->onResolved('x', static fn() => null))->toThrow(ContainerException::class)
        ->and(fn() => $container->enableLazyLoading(false))->toThrow(ContainerException::class)
        ->and(fn() => $container->attributeRegistry()->register(Inject::class, stdClass::class))
        ->toThrow(ContainerException::class);
});

it('does not expose private or missing Container methods through magic calls', function (string $method) {
    $container = releaseContainer('proxy');

    expect(is_callable([$container, $method]))->toBeFalse()
        ->and(fn(): mixed => $container->{$method}('strlen', '::'))->toThrow(Error::class);
})->with(['parseClassMethodParts', 'missingMethod']);

it('enforces explicit and bounded Closure deserialization', function () {
    $payload = ClosureSerializer::serialize(static fn() => 'safe');
    $runtime = releaseContainer('serializer');
    $key = random_bytes(32);

    expect(fn(): mixed => new ReflectionMethod($runtime, 'invoke')->invoke($runtime, $payload))->toThrow(TypeError::class)
        ->and(fn() => ClosureSerializer::unserialize($payload, 4))->toThrow(InvalidArgumentException::class)
        ->and(fn() => ClosureSerializer::signed($key, 10)->unserialize(str_repeat('x', 11)))
        ->toThrow(InvalidArgumentException::class);

    $serializer = ClosureSerializer::signed($key);
    $signed = $serializer->serialize(static fn() => 'signed');
    $parts = explode('.', $signed, 3);
    if (count($parts) !== 3) {
        throw new RuntimeException('Expected a signed Closure envelope.');
    }
    $badLength = $parts[0] . '.' . base64_encode('short') . '.' . $parts[2];
    expect(fn() => $serializer->unserialize($badLength))
        ->toThrow(InvalidArgumentException::class)
        ->and(fn() => ClosureSerializer::signed(random_bytes(32))->unserialize($signed))
        ->toThrow(InvalidArgumentException::class);
});

it('keeps MacroMix construction and mutation boundaries explicit', function () {
    ReleaseProviderSideEffectMixin::$constructed = 0;
    ReleaseMacroHost::mix(ReleaseProviderSideEffectMixin::class);
    expect(ReleaseProviderSideEffectMixin::$constructed)->toBe(0)
        ->and(ReleaseMacroHost::ping())->toBe('pong')
        ->and(fn(): mixed => new ReflectionMethod(ReleaseMacroHost::class, 'macro')->invoke(null, 'bad', new stdClass()))->toThrow(TypeError::class);

    ReleaseMacroHost::macro('instanceOnly', function (): string {
        return 'bound';
    });
    expect(fn(): mixed => ReleaseMacroHost::__callStatic('instanceOnly', []))->toThrow(BadMethodCallException::class, 'Cannot call non-static macro');

    $date = new DateTimeImmutable();
    ReleaseMacroHost::macro('unboundInternal', $date->format(...));
    expect(fn(): mixed => (new ReleaseMacroHost())->unboundInternal('c'))
        ->toThrow(BadMethodCallException::class, 'Unable to bind');

    $mutate = new ReflectionMethod(ReleaseMacroHost::class, 'mutate');
    expect(fn(): mixed => $mutate->invoke(null, static fn() => throw new RuntimeException('failed')))
        ->toThrow(RuntimeException::class, 'failed');
});

it('validates Fence requirements and captures real trace diagnostics', function () {
    ReleaseFence::reset();
    expect(fn(): mixed => new ReflectionMethod(ReleaseFence::class, 'instance')->invoke(null, 'default', ['classes' => 'stdClass']))
        ->toThrow(InvalidArgumentException::class);

    $tracer = new DebugTracer(TraceLevelEnum::Node);
    $close = $tracer->beginSpan('active');
    $entries = $tracer->getEntries();
    expect($entries)->toHaveCount(2)
        ->and($entries[0]->memory)->toBeGreaterThan(0)
        ->and($entries[0]->hrtime)->toBeGreaterThan(0)
        ->and($entries[1]->message)->toContain('end: active');
    $close();
});

it('throws for invalid tagged pipeline services', function () {
    $container = releaseContainer('pipeline');
    $container->bind('invalid.pipe', new stdClass(), tags: ['pipeline']);

    expect(fn(): mixed => $container->pipeline('pipeline')->send('value')->thenReturn())
        ->toThrow(ContainerException::class, "Tagged service 'invalid.pipe'");
});

it('activates generated files with explicit readable permissions', function () {
    $path = sys_get_temp_dir() . '/intermix-atomic-' . uniqid() . '.php';

    try {
        AtomicFileWriter::write($path, '<?php return true;');
        $permissions = fileperms($path);
        if ($permissions === false) {
            throw new RuntimeException('Unable to read generated file permissions.');
        }
        expect($permissions & 0777)->toBe(0644);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});
