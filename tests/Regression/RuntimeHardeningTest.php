<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Regression;

use Fiber;
use Infocyph\CacheLayer\Cache\Cache;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\BoundedValueInspector;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Internal\ExecutionContext;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Exceptions\ContainerException;
use InvalidArgumentException;
use RuntimeException;
use stdClass;
use WeakReference;

final class RuntimeHardeningSuspendingDependency
{
    public function __construct()
    {
        expect(Fiber::suspend('dependency'))->toBeNull();
    }
}

it('isolates definition and class construction ancestry between independent fibers', function (): void {
    $container = new ConfigurationContainer('p1.concurrent');
    $container->bind(
        'service',
        static fn(RuntimeHardeningSuspendingDependency $dependency): RuntimeHardeningSuspendingDependency
            => $dependency,
        LifetimeEnum::Transient,
    );

    $resolve = static fn(): RuntimeHardeningSuspendingDependency => testRequireInstance($container->get('service'), RuntimeHardeningSuspendingDependency::class);
    $first = new Fiber($resolve);
    $second = new Fiber($resolve);

    expect($first->start())->toBe('dependency')
        ->and($second->start())->toBe('dependency');

    $first->resume();
    $second->resume();

    expect($first->getReturn())->toBeInstanceOf(RuntimeHardeningSuspendingDependency::class)
        ->and($second->getReturn())->toBeInstanceOf(RuntimeHardeningSuspendingDependency::class)
        ->and($first->getReturn())->not->toBe($second->getReturn());
});

it('still rejects a real same-carrier definition cycle', function (): void {
    $container = new ConfigurationContainer('p1.cycle');
    $container->bind(
        'cycle',
        static fn(): mixed => $container->get('cycle'),
        LifetimeEnum::Transient,
    );

    expect(fn(): mixed => $container->get('cycle'))
        ->toThrow(ContainerException::class, "Circular dependency for definition 'cycle'.");
});

it('fails fast when another carrier is constructing the same singleton', function (): void {
    $container = new ConfigurationContainer('p1.singleton');
    $container->bindFactory(
        'singleton',
        static function (): object {
            expect(Fiber::suspend('singleton'))->toBeNull();

            return new stdClass();
        },
    );

    $first = new Fiber(static fn(): object => testRequireInstance($container->get('singleton'), stdClass::class));
    $second = new Fiber(static fn(): object => testRequireInstance($container->get('singleton'), stdClass::class));

    expect($first->start())->toBe('singleton')
        ->and(fn(): mixed => $second->start())->toThrow(
            ContainerException::class,
            "Singleton service 'singleton' is already being constructed by another execution carrier.",
        );

    $first->resume();

    expect($first->getReturn())->toBeInstanceOf(stdClass::class);
});

it('does not retain the final completed fiber through the carrier fast path', function (): void {
    $payloadReference = null;
    $fiber = new Fiber(static function () use (&$payloadReference): object {
        ExecutionContext::id();
        $payload = new stdClass();
        $payloadReference = WeakReference::create($payload);

        return $payload;
    });

    $fiber->start();
    expect($fiber->isTerminated())->toBeTrue();

    $fiberReference = WeakReference::create($fiber);
    unset($fiber);
    gc_collect_cycles();
    ExecutionContext::id();
    gc_collect_cycles();

    $payloadReference = testRequireInstance($payloadReference, WeakReference::class);
    expect($fiberReference->get())->toBeNull()
        ->and($payloadReference->get())->toBeNull();
});

it('rejects cyclic cache values without changing the in-process result', function (): void {
    $cache = Cache::memory('p1.cyclic.' . bin2hex(random_bytes(4)));
    $container = new ConfigurationContainer('p1.cyclic');
    $container->definitions()->enableDefinitionCache($cache, 'p1-cyclic');
    $container->bind('value', static function (): array {
        $value = [];
        $value['self'] = &$value;

        return $value;
    });

    $resolved = $container->get('value');
    $key = $container->getRepository()->makeDefinitionCacheKey('value');

    if (!is_array($resolved)) {
        throw new RuntimeException('Expected the cyclic in-process cache result.');
    }
    expect(array_key_exists('self', $resolved))->toBeTrue()
        ->and($cache->hasItem($key))->toBeFalse();
});

it('bounds cache and exportability traversal by depth and work', function (): void {
    $deep = 'leaf';
    for ($i = 0; $i < 66; ++$i) {
        $deep = [$deep];
    }

    expect(BoundedValueInspector::isScalarNullArray(['safe' => [1, null, false, 'value']]))->toBeTrue()
        ->and(BoundedValueInspector::isScalarNullArray($deep))->toBeFalse()
        ->and(BoundedValueInspector::isScalarNullArray(range(1, 101), maxValues: 100))->toBeFalse();
});

it('rejects cyclic declarative factory arguments with a controlled exception', function (): void {
    $cyclic = [];
    $cyclic['self'] = &$cyclic;

    expect(fn() => FactoryDefinition::construct(stdClass::class, [$cyclic]))
        ->toThrow(
            InvalidArgumentException::class,
            'Declarative factory arguments must be service references or exportable values.',
        );
});
