<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\DI\Support\ServiceReference;
use Infocyph\InterMix\Exceptions\ContainerException;

final class AdvancedCompiledDependency {}

final class AdvancedRegisteredProperty
{
    public string $name = 'unset';
}

final class AdvancedInjectedProperty
{
    #[Inject]
    public ?AdvancedCompiledDependency $dependency = null;
}

final readonly class AdvancedConstructorAttribute
{
    public function __construct(
        #[Inject('advanced.dep')]
        public AdvancedCompiledDependency $dependency,
    ) {}
}

final readonly class AdvancedFactoryProduct
{
    public function __construct(
        public AdvancedCompiledDependency $dependency,
        public string $label,
    ) {}
}

final class AdvancedFactoryMaker
{
    public static function make(
        AdvancedCompiledDependency $dependency,
        string $label,
    ): AdvancedFactoryProduct {
        return new AdvancedFactoryProduct($dependency, $label);
    }
}

final class AdvancedProtectedProperty
{
    protected string $name = 'unset';

    public function name(): string
    {
        return $this->name;
    }
}

final readonly class AdvancedDeoptRoot
{
    public function __construct(public AdvancedCompiledDependency $dependency) {}
}

final class AdvancedDeoptScoped {}

function advancedCompilationArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-advanced-' . bin2hex(random_bytes(8)) . '.php';
}

function removeAdvancedCompilationArtifact(string $path): void
{
    foreach ([$path, $path . '.meta.json'] as $artifact) {
        if (is_file($artifact)) {
            unlink($artifact);
        }
    }
}

it('compiles registered public property injection directly', function () {
    $builder = ContainerBuilder::create(uniqid('advanced_property_'));
    $builder->autowire(
        AdvancedRegisteredProperty::class,
        AdvancedRegisteredProperty::class,
        properties: ['name' => 'compiled'],
    );

    expect(testRequireInstance($builder->build()->get(AdvancedRegisteredProperty::class), AdvancedRegisteredProperty::class)->name)->toBe('compiled');

    $path = advancedCompilationArtifactPath();
    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);

        expect($report['compiled'])->toContain(AdvancedRegisteredProperty::class)
            ->and(testRequireInstance($runtime->get(AdvancedRegisteredProperty::class), AdvancedRegisteredProperty::class)->name)->toBe('compiled');
    } finally {
        removeAdvancedCompilationArtifact($path);
    }
});

it('compiles deterministic property Inject attributes', function () {
    $builder = ContainerBuilder::create(uniqid('advanced_inject_'));
    $builder->autowire(AdvancedCompiledDependency::class, AdvancedCompiledDependency::class)
        ->autowire(AdvancedInjectedProperty::class, AdvancedInjectedProperty::class);
    $builder->enablePropertyAttributes();

    $path = advancedCompilationArtifactPath();
    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);
        $property = testRequireInstance($runtime->get(AdvancedInjectedProperty::class), AdvancedInjectedProperty::class);

        expect($report['compiled'])->toContain(AdvancedInjectedProperty::class)
            ->and($property->dependency)->toBe($runtime->get(AdvancedCompiledDependency::class));
    } finally {
        removeAdvancedCompilationArtifact($path);
    }
});

it('compiles constructor parameter attributes with the current development semantics', function () {
    $builder = ContainerBuilder::create(uniqid('advanced_constructor_attr_'));
    $builder->autowire(AdvancedCompiledDependency::class, AdvancedCompiledDependency::class)
        ->autowire('advanced.dep', AdvancedCompiledDependency::class)
        ->autowire(AdvancedConstructorAttribute::class, AdvancedConstructorAttribute::class);

    $path = advancedCompilationArtifactPath();
    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);
        $constructor = testRequireInstance($runtime->get(AdvancedConstructorAttribute::class), AdvancedConstructorAttribute::class);
        $typed = $runtime->get(AdvancedCompiledDependency::class);
        $explicit = $runtime->get('advanced.dep');

        expect($report['compiled'])->toContain(AdvancedConstructorAttribute::class)
            ->and($constructor->dependency)->toBe($typed)
            ->and($constructor->dependency)->not->toBe($explicit);
    } finally {
        removeAdvancedCompilationArtifact($path);
    }
});

it('compiles declarative constructor and static factories with service references', function () {
    $builder = ContainerBuilder::create(uniqid('advanced_factory_'));
    $builder->autowire(AdvancedCompiledDependency::class, AdvancedCompiledDependency::class)
        ->factory(
            'factory.construct',
            FactoryDefinition::construct(
                AdvancedFactoryProduct::class,
                [new ServiceReference(AdvancedCompiledDependency::class), 'construct'],
            ),
            LifetimeEnum::Singleton,
        )
        ->factory(
            'factory.static',
            FactoryDefinition::staticFactory(
                AdvancedFactoryMaker::class,
                'make',
                [new ServiceReference(AdvancedCompiledDependency::class), 'static'],
            ),
            LifetimeEnum::Transient,
        );

    $path = advancedCompilationArtifactPath();
    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);
        $construct = testRequireInstance($runtime->get('factory.construct'), AdvancedFactoryProduct::class);
        $static = testRequireInstance($runtime->get('factory.static'), AdvancedFactoryProduct::class);

        expect($report['compiled'])->toContain('factory.construct', 'factory.static')
            ->and($construct->label)->toBe('construct')
            ->and($construct->dependency)->toBe($runtime->get(AdvancedCompiledDependency::class))
            ->and($runtime->get('factory.construct'))->toBe($construct)
            ->and($static->label)->toBe('static')
            ->and($runtime->get('factory.static'))->not->toBe($static);
    } finally {
        removeAdvancedCompilationArtifact($path);
    }
});

it('keeps reflection-only property writes as targeted compiled property islands', function () {
    $builder = ContainerBuilder::create(uniqid('advanced_protected_'));
    $builder->autowire(
        AdvancedProtectedProperty::class,
        AdvancedProtectedProperty::class,
        properties: ['name' => 'compiled-reflection'],
    );

    $path = advancedCompilationArtifactPath();
    try {
        $report = $builder->compile($path);
        $source = file_get_contents($path);
        $runtime = $builder->production($path);

        expect($report['compiled'])->toContain(AdvancedProtectedProperty::class)
            ->and($source)->toContain('assignCompiledRuntimeProperty')
            ->and(testRequireInstance($runtime->get(AdvancedProtectedProperty::class), AdvancedProtectedProperty::class)->name())->toBe('compiled-reflection');
    } finally {
        removeAdvancedCompilationArtifact($path);
    }
});

it('keeps compiled singleton and scope identity after builder finalization', function () {
    $builder = ContainerBuilder::create(uniqid('advanced_frozen_'));
    $builder->autowire(AdvancedCompiledDependency::class, AdvancedCompiledDependency::class)
        ->autowire(AdvancedDeoptRoot::class, AdvancedDeoptRoot::class)
        ->autowire(AdvancedDeoptScoped::class, AdvancedDeoptScoped::class, lifetime: LifetimeEnum::Scoped);

    $path = advancedCompilationArtifactPath();
    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $root = testRequireInstance($runtime->get(AdvancedDeoptRoot::class), AdvancedDeoptRoot::class);
        testEnterScope($runtime, 'request');
        $scoped = $runtime->get(AdvancedDeoptScoped::class);

        expect(fn() => $builder->value('late.value', 'blocked'))
            ->toThrow(ContainerException::class, 'ContainerBuilder is finalized')
            ->and($runtime->get(AdvancedDeoptRoot::class))->toBe($root)
            ->and($runtime->get(AdvancedCompiledDependency::class))->toBe($root->dependency)
            ->and($runtime->get(AdvancedDeoptScoped::class))->toBe($scoped);

        testLeaveScope($runtime);
    } finally {
        removeAdvancedCompilationArtifact($path);
    }
});
