<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\LifetimeEnum;

final class MethodCompiledDependency {}

final readonly class MethodRegisteredConstructor
{
    public function __construct(
        public MethodCompiledDependency $dependency,
        public string $label,
    ) {}
}

final class MethodRegisteredInvocation
{
    public int $calls = 0;
    public ?MethodCompiledDependency $dependency = null;
    public string $label = 'unset';

    public function boot(MethodCompiledDependency $dependency, string $label = 'default'): void
    {
        ++$this->calls;
        $this->dependency = $dependency;
        $this->label = $label;
    }
}

final class MethodRuntimeParameterInvocation
{
    /** @return array{MethodCompiledDependency, string} */
    public function run(MethodCompiledDependency $dependency, string $label = 'default'): array
    {
        return [$dependency, $label];
    }
}

final class MethodVariadicInvocation
{
    /** @return array<int|string, string> */
    public function run(string ...$labels): array
    {
        return $labels;
    }
}

final readonly class MethodConfiguredVariadic
{
    /** @var array<int|string, mixed> */
    public array $tail;

    public function __construct(public int $value, mixed ...$tail)
    {
        $this->tail = $tail;
    }
}

final class MethodStaticInvocation
{
    public static ?MethodCompiledDependency $dependency = null;
    public static string $label = 'unset';

    public static function boot(MethodCompiledDependency $dependency, string $label = 'default'): void
    {
        self::$dependency = $dependency;
        self::$label = $label;
    }
}

final class MethodCallOnInvocation
{
    public const CALL_ON = 'boot';
    public ?MethodCompiledDependency $dependency = null;

    public function boot(MethodCompiledDependency $dependency): void
    {
        $this->dependency = $dependency;
    }
}

function methodCompilationArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-method-' . bin2hex(random_bytes(8)) . '.php';
}

function removeMethodCompilationArtifact(string $path): void
{
    foreach ([$path, $path . '.meta.json'] as $artifact) {
        if (is_file($artifact)) {
            unlink($artifact);
        }
    }
}

it('compiles deterministic constructor arguments through the canonical graph', function () {
    $builder = ContainerBuilder::create(uniqid('method_constructor_'));
    $builder->autowire(MethodCompiledDependency::class, MethodCompiledDependency::class)
        ->autowire(
            MethodRegisteredConstructor::class,
            MethodRegisteredConstructor::class,
            ['label' => 'compiled-constructor'],
        );

    $development = testRequireInstance($builder->build()->get(MethodRegisteredConstructor::class), MethodRegisteredConstructor::class);
    $path = methodCompilationArtifactPath();

    try {
        $report = $builder->compile($path);
        $runtime = $builder->production($path);
        $service = testRequireInstance($runtime->get(MethodRegisteredConstructor::class), MethodRegisteredConstructor::class);

        expect($report['compiled'])->toContain(MethodRegisteredConstructor::class)
            ->and($development->label)->toBe('compiled-constructor')
            ->and($service->label)->toBe('compiled-constructor')
            ->and($service->dependency)->toBe($runtime->get(MethodCompiledDependency::class));
    } finally {
        removeMethodCompilationArtifact($path);
    }
});

it('invokes instance methods with injection and caller overrides in both runtimes', function () {
    $builder = ContainerBuilder::create(uniqid('method_runtime_parameters_'));
    $builder->autowire(MethodCompiledDependency::class, MethodCompiledDependency::class)
        ->autowire(
            MethodRuntimeParameterInvocation::class,
            MethodRuntimeParameterInvocation::class,
            lifetime: LifetimeEnum::Transient,
        );

    $development = $builder->build();
    $developmentResult = $development->invoke(
        [testRequireInstance($development->make(MethodRuntimeParameterInvocation::class), MethodRuntimeParameterInvocation::class), 'run'],
        ['label' => 'runtime-named'],
    );
    $path = methodCompilationArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $named = $runtime->invoke(
            [testRequireInstance($runtime->make(MethodRuntimeParameterInvocation::class), MethodRuntimeParameterInvocation::class), 'run'],
            ['label' => 'runtime-named'],
        );
        $override = new MethodCompiledDependency();
        $positional = $runtime->invoke(
            [testRequireInstance($runtime->make(MethodRuntimeParameterInvocation::class), MethodRuntimeParameterInvocation::class), 'run'],
            [0 => $override, 1 => 'runtime-positional'],
        );

        if (!is_array($developmentResult) || !array_is_list($developmentResult) || count($developmentResult) !== 2
            || !is_array($named) || !array_is_list($named) || count($named) !== 2
        ) {
            throw new RuntimeException('Expected the dependency and label invocation results.');
        }

        expect($developmentResult[1])->toBe('runtime-named')
            ->and($named[0])->toBe($runtime->get(MethodCompiledDependency::class))
            ->and($named[1])->toBe('runtime-named')
            ->and($positional)->toBe([$override, 'runtime-positional']);
    } finally {
        removeMethodCompilationArtifact($path);
    }
});

it('invokes static and variadic callables explicitly', function () {
    MethodStaticInvocation::$dependency = null;
    MethodStaticInvocation::$label = 'unset';

    $builder = ContainerBuilder::create(uniqid('method_explicit_'));
    $builder->autowire(MethodCompiledDependency::class, MethodCompiledDependency::class)
        ->autowire(MethodVariadicInvocation::class, MethodVariadicInvocation::class);
    $path = methodCompilationArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);

        $runtime->invoke([MethodStaticInvocation::class, 'boot'], ['label' => 'compiled-static']);
        $variadic = $runtime->invoke(
            [testRequireInstance($runtime->get(MethodVariadicInvocation::class), MethodVariadicInvocation::class), 'run'],
            ['first', 'second'],
        );

        expect(MethodStaticInvocation::$dependency)
            ->toBe($runtime->get(MethodCompiledDependency::class))
            ->and(MethodStaticInvocation::$label)->toBe('compiled-static')
            ->and($variadic)->toBe(['first', 'second']);
    } finally {
        removeMethodCompilationArtifact($path);
        MethodStaticInvocation::$dependency = null;
        MethodStaticInvocation::$label = 'unset';
    }
});

it('preserves variadic keys, nulls, and caller references across invocation modes', function (): void {
    $builder = ContainerBuilder::create()
        ->autowire(MethodConfiguredVariadic::class, MethodConfiguredVariadic::class, [0]);
    $path = methodCompilationArtifactPath();

    try {
        $report = $builder->compile($path, strict: true);
        $loaded = ContainerBuilder::loadProductionArtifact($path, $report['graph']);
        foreach ([$builder->build(), $builder->production($path), $loaded] as $runtime) {
            $configured = testRequireInstance($runtime->get(MethodConfiguredVariadic::class), MethodConfiguredVariadic::class);
            $fresh = $runtime->make(MethodConfiguredVariadic::class, ['flag' => false, 1 => null, 0 => 7]);
            $number = 41;
            $result = $runtime->invoke(
                static function (int &$value, mixed ...$rest): array {
                    return [++$value, $rest];
                },
                ['flag' => false, 1 => null, 0 => &$number],
            );
            expect($configured->value)->toBe(0)
                ->and($configured->tail)->toBe([])
                ->and($fresh->value)->toBe(7)
                ->and($fresh->tail)->toBe([null, 'flag' => false])
                ->and($result)->toBe([42, [null, 'flag' => false]])
                ->and($number)->toBe(42);
        }
    } finally {
        removeMethodCompilationArtifact($path);
    }
});

it('does not infer post-construction methods', function () {
    $builder = ContainerBuilder::create(uniqid('method_explicit_only_'));
    $builder->autowire(MethodCompiledDependency::class, MethodCompiledDependency::class)
        ->autowire(MethodRegisteredInvocation::class, MethodRegisteredInvocation::class)
        ->autowire(MethodCallOnInvocation::class, MethodCallOnInvocation::class);
    $path = methodCompilationArtifactPath();

    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        $registered = testRequireInstance($runtime->get(MethodRegisteredInvocation::class), MethodRegisteredInvocation::class);
        $callOn = testRequireInstance($runtime->get(MethodCallOnInvocation::class), MethodCallOnInvocation::class);

        $reflection = new ReflectionClass($builder);
        expect($reflection->hasMethod('registerMethod'))->toBeFalse()
            ->and($reflection->hasMethod('setDefaultMethod'))->toBeFalse()
            ->and($registered->calls)->toBe(0)
            ->and($callOn->dependency)->toBeNull();

        $runtime->invoke([$registered, 'boot'], ['label' => 'explicit']);

        expect($registered->calls)->toBe(1)
            ->and($registered->label)->toBe('explicit')
            ->and($registered->dependency)->toBe($runtime->get(MethodCompiledDependency::class));
    } finally {
        removeMethodCompilationArtifact($path);
    }
});
