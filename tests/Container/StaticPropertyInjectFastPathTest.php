<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\ContainerBuilder;

final class StaticPrivateInjectDependency {}

final class StaticPrivateInjectConsumer
{
    #[Inject]
    private ?StaticPrivateInjectDependency $dependency;

    public readonly ?StaticPrivateInjectDependency $initial;

    public function __construct(bool $preinitialize = false)
    {
        $this->initial = $preinitialize ? new StaticPrivateInjectDependency() : null;
        $this->dependency = $this->initial;
    }

    /** @throws \RuntimeException */
    public function dependency(): StaticPrivateInjectDependency
    {
        return $this->dependency ?? throw new RuntimeException('Private property has not been injected.');
    }
}

final class StaticReadonlyInjectConsumer
{
    #[Inject]
    private readonly StaticPrivateInjectDependency $dependency;

    public function __construct(StaticPrivateInjectDependency $dependency)
    {
        $this->dependency = $dependency;
    }

    public function dependency(): StaticPrivateInjectDependency
    {
        return $this->dependency;
    }
}

function staticPropertyInjectArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-property-inject-' . bin2hex(random_bytes(8)) . '.php';
}

function removeStaticPropertyInjectArtifact(string $path): void
{
    foreach ([$path, $path . '.meta.json'] as $artifact) {
        if (is_file($artifact)) {
            unlink($artifact);
        }
    }
}

it('keeps compile-known private Inject dependencies out of attribute resolution islands', function () {
    $unbound = new StaticPrivateInjectConsumer();
    $manual = new StaticPrivateInjectConsumer(true);
    $uninitialized = new ReflectionClass(StaticReadonlyInjectConsumer::class)->newInstanceWithoutConstructor();
    $readonlyProperty = new ReflectionProperty(StaticReadonlyInjectConsumer::class, 'dependency');
    expect($unbound->dependency(...))->toThrow(RuntimeException::class, 'has not been injected')
        ->and($manual->dependency())->toBe($manual->initial)
        ->and($readonlyProperty->isInitialized($uninitialized))->toBeFalse();

    $builder = ContainerBuilder::create(uniqid('private_property_inject_'));
    $builder->enablePropertyAttributes();
    $builder->autowire(StaticPrivateInjectDependency::class, StaticPrivateInjectDependency::class)
        ->autowire(StaticPrivateInjectConsumer::class, StaticPrivateInjectConsumer::class)
        ->autowire('preinitialized', StaticPrivateInjectConsumer::class, arguments: ['preinitialize' => true])
        ->autowire(StaticReadonlyInjectConsumer::class, StaticReadonlyInjectConsumer::class);
    $path = staticPropertyInjectArtifactPath();

    try {
        $report = $builder->compile($path);
        $source = file_get_contents($path);
        $runtime = $builder->productionPrevalidated($path, $report['digest']);
        $dependency = $runtime->get(StaticPrivateInjectDependency::class);
        $private = testRequireInstance($runtime->get(StaticPrivateInjectConsumer::class), StaticPrivateInjectConsumer::class);
        $preinitialized = testRequireInstance($runtime->get('preinitialized'), StaticPrivateInjectConsumer::class);

        expect($report['compiled'])->toContain(
            StaticPrivateInjectDependency::class,
            StaticPrivateInjectConsumer::class,
            StaticReadonlyInjectConsumer::class,
        )
            ->and($source)->toBeString()
            ->toContain('assignCompiledRuntimeProperty(')
            ->toContain("assignCompiledRuntimeProperty(\$instance, 'StaticReadonlyInjectConsumer', 'dependency', ")
            ->not->toContain('applyCompiledRuntimePropertyAttribute(')
            ->and($private->dependency())->toBe($dependency)
            ->and($private->initial)->toBeNull()
            ->and($preinitialized->initial)->toBeInstanceOf(StaticPrivateInjectDependency::class)
            ->and($preinitialized->initial)->not->toBe($dependency)
            ->and($preinitialized->dependency())->toBe($dependency)
            ->and(fn(): mixed => $runtime->get(StaticReadonlyInjectConsumer::class))
            ->toThrow(Error::class, 'Cannot modify readonly property');

        // Exercise the emitted ABI on an explicitly constructor-bypassed instance.
        $assign = new ReflectionMethod($runtime, 'assignCompiledRuntimeProperty');
        $assign->invoke($runtime, $uninitialized, StaticReadonlyInjectConsumer::class, 'dependency', $dependency);
        expect($readonlyProperty->isInitialized($uninitialized))->toBeTrue()
            ->and($uninitialized->dependency())->toBe($dependency)
            ->and(fn(): mixed => $assign->invoke(
                $runtime,
                $uninitialized,
                StaticReadonlyInjectConsumer::class,
                'dependency',
                new StaticPrivateInjectDependency(),
            ))->toThrow(Error::class, 'Cannot modify readonly property')
            ->and($uninitialized->dependency())->toBe($dependency);
    } finally {
        removeStaticPropertyInjectArtifact($path);
    }
});
