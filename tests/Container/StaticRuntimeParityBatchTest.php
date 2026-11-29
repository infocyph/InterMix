<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Build\StaticRuntimeGenerator;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\Exceptions\ContainerException;

final class StaticBatchStableService {}

final class StaticBatchDynamicService {}

final readonly class StaticBatchDynamicConsumer
{
    public function __construct(public StaticBatchStableService $stable) {}
}

final class StaticBatchCallableService
{
    public function ping(): string
    {
        return 'pong';
    }
}

final class StaticBatchAttributedPropertyService
{
    #[Inject]
    public ?StaticBatchStableService $stable = null;
}

function staticBatchArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-static-batch-' . bin2hex(random_bytes(8)) . '.php';
}

function removeStaticBatchArtifact(string $path): void
{
    foreach ([$path, $path . '.meta.json'] as $artifact) {
        if (is_file($artifact)) {
            unlink($artifact);
        }
    }
}

it('keeps lifecycle-hooked services compiled without affecting unhooked neighbors', function () {
    $builder = ContainerBuilder::create(uniqid('static_batch_hooks_'))
        ->releaseIdentity('intermix-test');
    $resolved = 0;
    $builder->autowire('stable', StaticBatchStableService::class)
        ->autowire('hooked', StaticBatchDynamicService::class)
        ->onResolved('hooked', function () use (&$resolved): void {
            ++$resolved;
        });

    $path = staticBatchArtifactPath();
    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);
        $stable = $runtime->get('stable');
        $hooked = $runtime->get('hooked');

        expect($report['compiled'])->toContain('stable', 'hooked')
            ->and($report['skipped'])->not->toHaveKey('hooked')
            ->and($hooked)->toBeInstanceOf(StaticBatchDynamicService::class)
            ->and($runtime->get('hooked'))->toBe($hooked)
            ->and($resolved)->toBe(1)
            ->and($runtime->get('stable'))->toBe($stable);
    } finally {
        removeStaticBatchArtifact($path);
    }
});

it('compiles deterministic property attributes when property attributes are enabled', function () {
    $builder = ContainerBuilder::create(uniqid('static_batch_property_'))
        ->releaseIdentity('intermix-test');
    $builder->autowire(StaticBatchStableService::class, StaticBatchStableService::class)
        ->autowire('attributed', StaticBatchAttributedPropertyService::class);
    $builder->enablePropertyAttributes();

    $path = staticBatchArtifactPath();
    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);
        $stable = $runtime->get(StaticBatchStableService::class);
        $attributed = testRequireInstance($runtime->get('attributed'), StaticBatchAttributedPropertyService::class);

        expect($report['compiled'])->toContain(StaticBatchStableService::class, 'attributed')
            ->and($attributed->stable)->toBe($stable);
    } finally {
        removeStaticBatchArtifact($path);
    }
});

it('uses the compiled service for calls to known definition ids', function () {
    $builder = ContainerBuilder::create(uniqid('static_batch_call_'))
        ->releaseIdentity('intermix-test');
    $builder->autowire('callable', StaticBatchCallableService::class);

    $path = staticBatchArtifactPath();
    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $service = testRequireInstance($runtime->get('callable'), StaticBatchCallableService::class);

        expect($runtime->get('callable'))->toBe($service)
            ->and($runtime->invoke([$service, 'ping']))->toBe('pong');
    } finally {
        removeStaticBatchArtifact($path);
    }
});

it('keeps explicit runtime factories as isolated dynamic services', function () {
    $builder = ContainerBuilder::create(uniqid('static_batch_dynamic_defs_'))
        ->releaseIdentity('intermix-test');
    $builder->autowire(StaticBatchStableService::class, StaticBatchStableService::class)
        ->factory(
            'factory',
            static fn(Container $runtime): object => new StaticBatchDynamicConsumer(
                testRequireInstance($runtime->get(StaticBatchStableService::class), StaticBatchStableService::class),
            ),
        )
        ->factory(
            'closure',
            static fn(Container $runtime): object => new StaticBatchDynamicConsumer(
                testRequireInstance($runtime->get(StaticBatchStableService::class), StaticBatchStableService::class),
            ),
        );

    $path = staticBatchArtifactPath();
    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);
        $stable = $runtime->get(StaticBatchStableService::class);
        $factory = testRequireInstance($runtime->get('factory'), StaticBatchDynamicConsumer::class);
        $closure = testRequireInstance($runtime->get('closure'), StaticBatchDynamicConsumer::class);

        expect($report['compiled'])->toContain(StaticBatchStableService::class)
            ->and($report['compiled'])->not->toContain('factory', 'closure')
            ->and($factory->stable)->toBe($stable)
            ->and($closure->stable)->toBe($stable)
            ->and($runtime->get(StaticBatchStableService::class))->toBe($stable);
    } finally {
        removeStaticBatchArtifact($path);
    }
});

it('falls back for arbitrary autowireable classes without replacing compiled state', function () {
    $builder = ContainerBuilder::create(uniqid('static_batch_arbitrary_'))
        ->releaseIdentity('intermix-test');
    $builder->autowire(StaticBatchStableService::class, StaticBatchStableService::class);

    $path = staticBatchArtifactPath();
    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $stable = $runtime->get(StaticBatchStableService::class);
        $dynamic = testRequireInstance($runtime->make(StaticBatchDynamicConsumer::class), StaticBatchDynamicConsumer::class);

        expect($dynamic->stable)->toBe($stable)
            ->and($runtime->get(StaticBatchStableService::class))->toBe($stable);
    } finally {
        removeStaticBatchArtifact($path);
    }
});

it('validates the generated runtime against its metadata sidecar before loading', function () {
    $builder = ContainerBuilder::create(uniqid('static_batch_manifest_'))
        ->releaseIdentity('intermix-test')
        ->autowire('stable', StaticBatchStableService::class);

    $path = staticBatchArtifactPath();
    try {
        $generator = new StaticRuntimeGenerator();
        $generator->generate($builder->definitionGraph(), $path);
        file_put_contents($path, "\n", FILE_APPEND);

        expect(fn() => $generator->load($path))->toThrow(
            ContainerException::class,
            'Static runtime artifact hash does not match its manifest.',
        );
    } finally {
        removeStaticBatchArtifact($path);
    }
});
