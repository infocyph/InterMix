<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Regression;

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Invoker\CompiledCall;
use Infocyph\InterMix\DI\Invoker\InjectedCall;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use stdClass;

uses()->group('di', 'performance-regression');

final class DiHotPathCompiledDependency {}

final readonly class DiHotPathCompiledService
{
    public function __construct(public DiHotPathCompiledDependency $dependency) {}
}

interface DiHotPathActivatedContract {}

final class DiHotPathActivatedService implements DiHotPathActivatedContract {}

it('activates compiled resolution after the dynamic resolver was already materialized', function () {
    $path = sys_get_temp_dir() . '/intermix-hot-path-' . uniqid('', true) . '.php';
    $container = new ConfigurationContainer(uniqid('hot_path_compiled_', true));
    $container->bind('service', DiHotPathCompiledService::class, LifetimeEnum::Transient);

    expect($container->getCurrentResolver())->toBeInstanceOf(InjectedCall::class);
    $container->get('service');
    $container->compileTo($path, load: true);

    try {
        expect($container->getCurrentResolver())->toBeInstanceOf(CompiledCall::class)
            ->and($container->get('service'))->toBeInstanceOf(DiHotPathCompiledService::class);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
});

it('preserves lifetimes registered by missing-service activation', function () {
    $scoped = new ConfigurationContainer(uniqid('hot_path_scoped_', true));
    $scoped->onMissing(function (string $id, Container $container): void {
        if ($id === DiHotPathActivatedContract::class) {
            testRequireInstance($container, ConfigurationContainer::class)->scoped($id, DiHotPathActivatedService::class);
        }
    });
    testEnterScope($scoped, 'one');
    $first = $scoped->get(DiHotPathActivatedContract::class);
    $firstAgain = $scoped->get(DiHotPathActivatedContract::class);
    testLeaveScope($scoped);
    testEnterScope($scoped, 'two');
    $second = $scoped->get(DiHotPathActivatedContract::class);
    testLeaveScope($scoped);

    $transient = new ConfigurationContainer(uniqid('hot_path_transient_', true));
    $transient->onMissing(function (string $id, Container $container): void {
        if ($id === DiHotPathActivatedContract::class) {
            testRequireInstance($container, ConfigurationContainer::class)->transient($id, DiHotPathActivatedService::class);
        }
    });

    expect($first)->toBe($firstAgain)
        ->and($second)->not->toBe($first)
        ->and($transient->get(DiHotPathActivatedContract::class))
        ->not->toBe($transient->get(DiHotPathActivatedContract::class));
});

it('keeps null singleton values on the cached hot path', function () {
    $container = new ConfigurationContainer(uniqid('hot_path_null_', true));
    $calls = 0;
    $container->singleton('nullable', function () use (&$calls): null {
        ++$calls;

        return null;
    });

    expect($container->get('nullable'))->toBeNull()
        ->and($container->get('nullable'))->toBeNull()
        ->and($calls)->toBe(1);
});

it('registers definition metadata and tags atomically', function () {
    $container = new ConfigurationContainer(uniqid('hot_path_atomic_', true));
    $container->bind(
        'tagged',
        static fn(): stdClass => new stdClass(),
        LifetimeEnum::Scoped,
        ['hot', 'request'],
    );

    $meta = $container->getRepository()->getDefinitionMeta('tagged');

    expect($meta['lifetime'])->toBe(LifetimeEnum::Scoped)
        ->and($meta['tags'])->toBe(['hot', 'request'])
        ->and($container->getRepository()->getIdsByTag('hot'))->toContain('tagged');
});
