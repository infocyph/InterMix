<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Build\DefinitionGraph;
use Infocyph\InterMix\DI\Build\StaticRuntimeGenerator;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Exceptions\NotFoundException;
use Psr\Container\NotFoundExceptionInterface;

final class StaticRuntimeLeaf {}

final readonly class StaticRuntimeMiddle
{
    public function __construct(public StaticRuntimeLeaf $leaf) {}
}

final readonly class StaticRuntimeRoot
{
    public function __construct(public StaticRuntimeMiddle $middle) {}
}

interface StaticRuntimeContract {}

final class StaticRuntimeDefaultService implements StaticRuntimeContract {}

final class StaticRuntimeContextService implements StaticRuntimeContract {}

final class StaticRuntimeEnvironmentService implements StaticRuntimeContract {}

final readonly class StaticRuntimeContractConsumer
{
    public function __construct(public StaticRuntimeContract $service) {}
}

final class StaticRuntimeMethodConsumer
{
    public ?StaticRuntimeContract $service = null;

    public function boot(StaticRuntimeContract $service): void
    {
        $this->service = $service;
    }

    /** @throws \RuntimeException */
    public function invoke(#[Inject(StaticRuntimeContract::class)] mixed $service): StaticRuntimeContract
    {
        return testRequireInstance($service, StaticRuntimeContract::class);
    }
}

function staticRuntimeArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-static-runtime-' . bin2hex(random_bytes(8)) . '.php';
}

function removeStaticRuntimeArtifact(string $path): void
{
    if (is_file($path)) {
        unlink($path);
    }
}

it('generates direct transient service graphs without a runtime repository', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_transient_'));
    $container->bind(StaticRuntimeLeaf::class, StaticRuntimeLeaf::class, LifetimeEnum::Transient);
    $container->bind(StaticRuntimeMiddle::class, StaticRuntimeMiddle::class, LifetimeEnum::Transient);
    $container->bind('root', StaticRuntimeRoot::class, LifetimeEnum::Transient);

    $path = staticRuntimeArtifactPath();
    try {
        $generated = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($container->getRepository()),
            $path,
        );
        $runtime = $generated['runtime'];

        $first = testRequireInstance($runtime->get('root'), StaticRuntimeRoot::class);
        $second = testRequireInstance($runtime->get('root'), StaticRuntimeRoot::class);
        testRequireInstance($first->middle, StaticRuntimeMiddle::class);
        testRequireInstance($first->middle->leaf, StaticRuntimeLeaf::class);

        expect($generated['compiled'])->toContain(
            StaticRuntimeLeaf::class,
            StaticRuntimeMiddle::class,
            'root',
        )
            ->and($second)->not->toBe($first)
            ->and($second->middle)->not->toBe($first->middle)
            ->and($runtime->has('root'))->toBeTrue()
            ->and($runtime->has('missing'))->toBeFalse();
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('specializes singleton identity inside the generated runtime', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_singleton_'));
    $container->singleton(StaticRuntimeLeaf::class);
    $container->singleton(StaticRuntimeMiddle::class);
    $container->singleton('root', StaticRuntimeRoot::class);

    $path = staticRuntimeArtifactPath();
    try {
        $runtime = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($container->getRepository()),
            $path,
        )['runtime'];

        expect($runtime->get('root'))->toBe($runtime->get('root'))
            ->and($runtime->get(StaticRuntimeMiddle::class))->toBe($runtime->get(StaticRuntimeMiddle::class))
            ->and($runtime->get(StaticRuntimeLeaf::class))->toBe($runtime->get(StaticRuntimeLeaf::class));
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('rejects unknown identifiers using the PSR not-found contract', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_not_found_'));
    $container->singleton(StaticRuntimeLeaf::class);

    $path = staticRuntimeArtifactPath();
    try {
        $runtime = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($container->getRepository()),
            $path,
        )['runtime'];

        try {
            $runtime->get('missing');
        } catch (NotFoundExceptionInterface $exception) {
            testRequireInstance($exception, NotFoundException::class);
            expect($exception->getMessage())->toContain('missing');

            return;
        }

        throw new \RuntimeException('Expected a PSR not-found exception.');
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('keeps dynamic contextual bindings outside the static graph', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_dynamic_contextual_'));
    $container->singleton(StaticRuntimeLeaf::class);
    $container->singleton(StaticRuntimeMiddle::class);
    $container->singleton('root', StaticRuntimeRoot::class);
    $container->when(StaticRuntimeMiddle::class)
        ->needs(StaticRuntimeLeaf::class)
        ->give(new StaticRuntimeLeaf());

    $path = staticRuntimeArtifactPath();
    try {
        $generated = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($container->getRepository()),
            $path,
        );

        expect($generated['compiled'])->not->toContain(StaticRuntimeMiddle::class, 'root')
            ->and($generated['skipped'][StaticRuntimeMiddle::class])->toContain('dynamic contextual binding')
            ->and($generated['skipped']['root'])->toContain('not statically compiled');
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('folds deterministic contextual class bindings into the static graph', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_contextual_'));
    $container->singleton('consumer', StaticRuntimeContractConsumer::class);
    $container->when(StaticRuntimeContractConsumer::class)
        ->needs(StaticRuntimeContract::class)
        ->give(StaticRuntimeContextService::class);

    $path = staticRuntimeArtifactPath();
    try {
        $generated = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($container->getRepository()),
            $path,
        );
        $consumer = testRequireInstance($generated['runtime']->get('consumer'), StaticRuntimeContractConsumer::class);

        expect($generated['compiled'])->toContain('consumer', StaticRuntimeContextService::class)
            ->and($consumer->service)->toBeInstanceOf(StaticRuntimeContextService::class);
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('folds the active environment interface binding into the static graph', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_environment_'));
    $container->singleton('consumer', StaticRuntimeContractConsumer::class);
    $container->options()->bindInterfaceForEnv(
        'production',
        StaticRuntimeContract::class,
        StaticRuntimeEnvironmentService::class,
    );
    $container->setEnvironment('production');

    $path = staticRuntimeArtifactPath();
    try {
        $generated = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($container->getRepository()),
            $path,
        );
        $consumer = testRequireInstance($generated['runtime']->get('consumer'), StaticRuntimeContractConsumer::class);

        expect($generated['compiled'])->toContain('consumer', StaticRuntimeEnvironmentService::class)
            ->and($consumer->service)->toBeInstanceOf(StaticRuntimeEnvironmentService::class);
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('discovers environment dependencies of registered methods without constructor edges', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_method_environment_'));
    $container->singleton('consumer', StaticRuntimeMethodConsumer::class);
    $container->registration()->registerMethod(StaticRuntimeMethodConsumer::class, 'boot');
    $container->options()->bindInterfaceForEnv(
        'production',
        StaticRuntimeContract::class,
        StaticRuntimeEnvironmentService::class,
    );
    $container->setEnvironment('production');

    $path = staticRuntimeArtifactPath();
    try {
        $generator = new StaticRuntimeGenerator();
        $generated = $generator->generate(DefinitionGraph::from($container->getRepository()), $path);
        $runtime = $generator->loadCompiled($path, $generated['graph'], 'production');
        $compiled = testRequireInstance($runtime->get('consumer'), StaticRuntimeMethodConsumer::class);
        $dynamic = testRequireInstance($container->get('consumer'), StaticRuntimeMethodConsumer::class);

        expect($generated['compiled'])->toContain('consumer', StaticRuntimeEnvironmentService::class)
            ->and($compiled->service)->toBeInstanceOf(StaticRuntimeEnvironmentService::class)
            ->and($dynamic->service)->toBeInstanceOf(StaticRuntimeEnvironmentService::class);
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('discovers explicit injection targets in legacy invocation recipes without fallback', function () {
    $container = new ConfigurationContainer(uniqid('static_runtime_invocation_environment_'));
    $container->definitions()->bind('handler', [StaticRuntimeMethodConsumer::class, 'invoke']);
    $container->options()->setOptions(methodAttributes: true);
    $container->options()->bindInterfaceForEnv(
        'production',
        StaticRuntimeContract::class,
        StaticRuntimeEnvironmentService::class,
    );
    $container->setEnvironment('production');

    $path = staticRuntimeArtifactPath();
    try {
        $generator = new StaticRuntimeGenerator();
        $generated = $generator->generate(DefinitionGraph::from($container->getRepository()), $path);
        $runtime = $generator->loadCompiled($path, $generated['graph'], 'production');

        expect($generated['compiled'])->toContain('handler', StaticRuntimeEnvironmentService::class)
            ->and($runtime->get('handler'))->toBeInstanceOf(StaticRuntimeEnvironmentService::class)
            ->and($container->get('handler'))->toBeInstanceOf(StaticRuntimeEnvironmentService::class);
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});

it('keeps the declared default implementation outside the selected environment', function (): void {
    $container = new ConfigurationContainer(uniqid('static_runtime_default_environment_'));
    $container->singleton(StaticRuntimeContract::class, StaticRuntimeDefaultService::class);
    $container->singleton('consumer', StaticRuntimeContractConsumer::class);
    $container->options()->bindInterfaceForEnv(
        'production',
        StaticRuntimeContract::class,
        StaticRuntimeEnvironmentService::class,
    );
    $container->setEnvironment('test');

    $path = staticRuntimeArtifactPath();
    try {
        $generated = new StaticRuntimeGenerator()->generate(
            DefinitionGraph::from($container->getRepository()),
            $path,
        );
        $compiled = testRequireInstance($generated['runtime']->get('consumer'), StaticRuntimeContractConsumer::class);
        $dynamic = testRequireInstance($container->get('consumer'), StaticRuntimeContractConsumer::class);

        expect($compiled->service)->toBeInstanceOf(StaticRuntimeDefaultService::class)
            ->and($dynamic->service)->toBeInstanceOf(StaticRuntimeDefaultService::class);
    } finally {
        removeStaticRuntimeArtifact($path);
    }
});
