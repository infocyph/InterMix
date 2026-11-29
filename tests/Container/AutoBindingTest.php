<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use DomainException;
use Fiber;
use FilesystemIterator;
use Infocyph\InterMix\DI\Build\StaticRuntimeArtifactMetadata;
use Infocyph\InterMix\DI\Build\StaticRuntimeGenerator;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\Internal\ContainerAccess;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Exceptions\ContainerException;
use LogicException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;
use TypeError;
use WeakReference;

final readonly class AutoBoundLogger
{
    /** Preserve the original value so conversion can be checked without scalar coercion. */
    public function __construct(public mixed $value = 'autowired') {}

    /**
     * Convert a supplied binding without retaining execution values.
     * @throws \DomainException
     */
    public static function fromBoundValue(mixed $value): static
    {
        if ($value === 'missing') {
            throw new DomainException('Logger binding was not found.');
        }

        return new self($value);
    }
}

final readonly class AutoBoundConsumer
{
    /** Exercise native and dynamic constructor parameter binding. */
    public function __construct(public AutoBoundLogger $logger) {}
}

final readonly class AutoBoundNullableConsumer
{
    /** Explicit null bindings remain null for nullable class parameters. */
    public function __construct(public ?AutoBoundLogger $logger) {}
}

final readonly class AutoBoundScalarConsumer
{
    /** A compatible primitive binding must work even when auto-binding is disabled. */
    public function __construct(public int $logger) {}
}

final readonly class AutoBoundDefaultScalarConsumer
{
    /** Incompatible literal bindings retain the same default in native and dynamic resolution. */
    public function __construct(public int $logger = 1) {}
}

final class AutoBoundMethodConsumer
{
    public ?AutoBoundLogger $seen = null;

    /** Explicit method argument attributes share the same conversion contract. */
    #[\Infocyph\InterMix\DI\Attribute\Inject(logger: 'identifier')]
    public function attributed(AutoBoundLogger $logger): AutoBoundLogger
    {
        return $logger;
    }

    /** Exercise native invocation recipes and runtime argument overrides. */
    public function run(AutoBoundLogger $logger): AutoBoundLogger
    {
        return $this->seen = $logger;
    }
}

final class AutoBoundWithoutConverter
{
    /** Classes without the conversion convention retain ordinary autowiring. */
    public function __construct(public string $value = 'autowired') {}
}

final class AutoBoundPureMethodConsumer
{
    /** Read a bound object without retaining it in a long-lived handler. */
    public function run(AutoBoundLogger $logger): mixed
    {
        return $logger->value;
    }
}

final class AutoBoundWrongResult
{
    /** An incompatible result must fail rather than falling back to autowiring. */
    public static function fromBoundValue(mixed $value): mixed
    {
        return $value;
    }
}

final class AutoBoundInstanceMethod
{
    /** Instance conversion methods cannot be used before constructing the target. */
    public function fromBoundValue(mixed $value): self
    {
        return $value instanceof self ? $value : $this;
    }
}

final class AutoBoundPrivateMethod
{
    public static function create(mixed $value): self
    {
        return self::fromBoundValue($value);
    }

    private static function fromBoundValue(mixed $value): self
    {
        return $value instanceof self ? $value : new self();
    }
}

final class AutoBoundReferenceMethod
{
    /** Bound values are passed by value to prevent mutation of scope inputs. */
    public static function fromBoundValue(mixed &$value): self
    {
        return $value instanceof self ? $value : new self();
    }
}

/**
 * Load compiled modes without retaining the builder or an original source graph.
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function autoBindingRuntime(ContainerBuilder $builder, string $mode, string $path): RuntimeContainerInterface
{
    if ($mode === 'dynamic') {
        return $builder->build();
    }

    $report = $builder->compile($path, strict: true);
    $contents = file_get_contents(dirname($report['artifact']) . '/manifest.json');
    if ($contents === false) {
        throw new RuntimeException('Unable to read the compiled manifest.');
    }
    $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || !is_array($manifest['fallback'] ?? null) || !array_key_exists('required', $manifest['fallback'])) {
        throw new RuntimeException('Missing compiled fallback metadata.');
    }
    expect($manifest['fallback']['required'])->toBeFalse();

    return $mode === 'compiled'
        ? ContainerBuilder::loadProductionArtifact($path, $report['graph'])
        : new StaticRuntimeGenerator()->loadPrevalidated($path, $report['digest']);
}

beforeEach(function () {
    $this->path = sys_get_temp_dir() . '/intermix-auto-binding-' . bin2hex(random_bytes(8)) . '.php';
});

afterEach(function () {
    if (is_link($this->path)) {
        unlink($this->path);
    }
    $root = $this->path . '.builds';
    if (!is_dir($root)) {
        return;
    }
    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        if (!$entry instanceof SplFileInfo) {
            throw new RuntimeException('Expected an artifact filesystem entry.');
        }
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
});

it('converts named literal bindings only after auto-binding is enabled', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->value('logger', 32)
        ->autowire('consumer', AutoBoundConsumer::class), $mode, $this->path);

    expect(testRequireInstance($runtime->get('consumer'), AutoBoundConsumer::class)->logger->value)->toBe(32);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('keeps ordinary autowiring when auto-binding is disabled', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()
        ->value('logger', 32)->autowire('consumer', AutoBoundConsumer::class), $mode, $this->path);

    expect(testRequireInstance($runtime->get('consumer'), AutoBoundConsumer::class)->logger->value)->toBe('autowired')
        ->and(fn(): mixed => $runtime->invoke(static fn(AutoBoundLogger $logger) => $logger, ['logger' => 32]))
        ->toThrow(TypeError::class);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('converts explicit named and positional arguments and preserves compatible objects', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind(), $mode, $this->path);
    $callback = static fn(AutoBoundLogger $logger): AutoBoundLogger => $logger;
    $object = new AutoBoundLogger(64);

    expect(testRequireInstance($runtime->invoke($callback, ['logger' => 32]), AutoBoundLogger::class)->value)->toBe(32)
        ->and(testRequireInstance($runtime->invoke($callback, [0]), AutoBoundLogger::class)->value)->toBe(0)
        ->and($runtime->invoke($callback, ['logger' => $object]))->toBe($object)
        ->and(testRequireInstance($runtime->make(AutoBoundConsumer::class, ['logger' => 17]), AutoBoundConsumer::class)->logger->value)->toBe(17);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('preserves explicit and seeded nullable null values', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->input('logger')
        ->autowire('consumer', AutoBoundNullableConsumer::class, lifetime: LifetimeEnum::Scoped), $mode, $this->path);

    expect($runtime->invoke(static fn(?AutoBoundLogger $logger) => $logger, ['logger' => null]))->toBeNull();
    $runtime->withinScope('null', function (RuntimeContainerInterface $active): void {
        expect(testRequireInstance($active->get('consumer'), AutoBoundNullableConsumer::class)->logger)->toBeNull();
    }, ['logger' => null]);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('converts scoped inputs without leaking between sequential or concurrent executions', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->input('logger')
        ->autowire('consumer', AutoBoundConsumer::class, lifetime: LifetimeEnum::Scoped), $mode, $this->path);
    $first = testRequireInstance($runtime->withinScope('request', fn(RuntimeContainerInterface $active): mixed => $active->get('consumer'), ['logger' => 32]), AutoBoundConsumer::class);
    $second = testRequireInstance($runtime->withinScope('request', fn(RuntimeContainerInterface $active): mixed => $active->get('consumer'), ['logger' => 64]), AutoBoundConsumer::class);
    expect($first->logger->value)->toBe(32)->and($second->logger->value)->toBe(64)
        ->and($first->logger)->not->toBe($second->logger);

    $one = new Fiber(fn(): mixed => $runtime->withinScope('request', function (RuntimeContainerInterface $active): mixed {
        expect(Fiber::suspend(testRequireInstance($active->get('consumer'), AutoBoundConsumer::class)->logger->value))->toBeNull();
        return testRequireInstance($active->get('consumer'), AutoBoundConsumer::class)->logger->value;
    }, ['logger' => 1]));
    $two = new Fiber(fn(): mixed => $runtime->withinScope('request', fn(RuntimeContainerInterface $active): mixed => testRequireInstance($active->get('consumer'), AutoBoundConsumer::class)->logger->value, ['logger' => 2]));
    expect($one->start())->toBe(1);
    $two->start();
    $one->resume();
    expect($one->getReturn())->toBe(1)->and($two->getReturn())->toBe(2);
    expect(fn(): mixed => $runtime->get('consumer'))->toThrow(ContainerException::class);
    expect(fn(): mixed => $runtime->withinScope('missing', fn(RuntimeContainerInterface $active): mixed => $active->get('consumer')))
        ->toThrow(ContainerException::class, 'not supplied');
    expect(fn(): mixed => $runtime->withinScope('undeclared', static fn() => null, ['other' => 1]))
        ->toThrow(ContainerException::class, 'declared scoped');
})->with(['dynamic', 'compiled', 'prevalidated']);

it('rejects singleton capture of converted scoped input', function (string $mode) {
    $builder = new ContainerBuilder()->enableAutoBind()->input('logger')->autowire('consumer', AutoBoundConsumer::class);
    if ($mode === 'dynamic') {
        // Builder validation rejects captive dependencies before a runtime can be created.
        expect(fn() => $builder->build())->toThrow(ContainerException::class);
        return;
    }
    expect(fn() => $builder->compile($this->path, strict: true))->toThrow(ContainerException::class);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('propagates conversion failures instead of silently autowiring another object', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind(), $mode, $this->path);
    expect(fn(): mixed => $runtime->invoke(static fn(AutoBoundLogger $logger) => $logger, ['logger' => 'missing']))
        ->toThrow(DomainException::class, 'not found');
    expect(fn(): mixed => $runtime->invoke(static fn(AutoBoundWrongResult $logger) => $logger, ['logger' => 32]))
        ->toThrow(ContainerException::class, 'must return an instance');
})->with(['dynamic', 'compiled', 'prevalidated']);

it('allows private conversion helpers only through explicit class-owned factories', function (): void {
    $instance = AutoBoundPrivateMethod::create(32);
    expect(AutoBoundPrivateMethod::create($instance))->toBe($instance);
});

it('rejects invalid conversion method contracts', function (string $class) {
    $runtime = new ContainerBuilder()->enableAutoBind()->build();
    $callback = match ($class) {
        AutoBoundInstanceMethod::class => static fn(AutoBoundInstanceMethod $logger) => $logger,
        AutoBoundPrivateMethod::class => static fn(AutoBoundPrivateMethod $logger) => $logger,
        default => static fn(AutoBoundReferenceMethod $logger) => $logger,
    };
    expect(fn(): mixed => $runtime->invoke($callback, ['logger' => 32]))
        ->toThrow(ContainerException::class, 'public, static');
})->with([AutoBoundInstanceMethod::class, AutoBoundPrivateMethod::class, AutoBoundReferenceMethod::class]);

it('passes compatible named primitive bindings without enabling auto-binding', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->value('logger', 32)
        ->autowire('consumer', AutoBoundScalarConsumer::class), $mode, $this->path);
    expect(testRequireInstance($runtime->get('consumer'), AutoBoundScalarConsumer::class)->logger)->toBe(32)
        ->and($runtime->invoke(static fn(int $logger) => $logger))->toBe(32)
        ->and($runtime->invoke(static fn(int|string $logger) => $logger))->toBe(32);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('supports the legacy options facade and rejects changes after locking', function () {
    $configuration = new ConfigurationContainer();
    $configuration->options()->enableAutoBind()->definitions()->bind('logger', 32);
    expect(testRequireInstance($configuration->invoke(static fn(AutoBoundLogger $logger) => $logger), AutoBoundLogger::class)->value)->toBe(32);
    $configuration->lock();
    expect(fn() => $configuration->options()->enableAutoBind(false))->toThrow(ContainerException::class, 'locked');
    $builder = new ContainerBuilder()->enableAutoBind();
    $runtime = $builder->build();
    expect(ContainerAccess::repository($runtime)->isAutoBindEnabled())->toBeTrue();
    expect(fn() => $builder->enableAutoBind(false))->toThrow(ContainerException::class);
});

it('includes auto-binding policy in graph identity and requires the new compiled ABI', function () {
    $enabled = new ContainerBuilder()->enableAutoBind()->value('same', 32);
    $report = $enabled->compile($this->path);
    $disabled = new ContainerBuilder()->value('same', 32);
    expect(fn() => $disabled->production($this->path))->toThrow(ContainerException::class, 'graph identity');
    $manifestPath = dirname($report['artifact']) . '/manifest.json';
    $contents = file_get_contents($manifestPath);
    if ($contents === false) {
        throw new RuntimeException('Unable to read the compiled manifest.');
    }
    $manifest = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($manifest) || !array_key_exists('abi', $manifest)) {
        throw new RuntimeException('Missing compiled ABI metadata.');
    }
    expect($manifest['abi'])->toBe(StaticRuntimeArtifactMetadata::ABI);
    $manifest['abi'] = 2;
    file_put_contents($manifestPath, json_encode($manifest, JSON_THROW_ON_ERROR));
    expect(fn() => ContainerBuilder::loadProductionArtifact($this->path, $report['graph']))
        ->toThrow(ContainerException::class);
});


it('converts explicit method invocation with registered native bindings', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->value('logger', 32)
        ->autowire('handler', AutoBoundMethodConsumer::class), $mode, $this->path);
    $handler = testRequireInstance($runtime->get('handler'), AutoBoundMethodConsumer::class);
    expect(testRequireInstance($runtime->invoke([$handler, 'run']), AutoBoundLogger::class)->value)->toBe(32)
        ->and(testRequireInstance($runtime->invoke([$handler, 'run'], ['logger' => 64]), AutoBoundLogger::class)->value)->toBe(64)
        ->and(testRequireInstance($runtime->invoke([$handler, 'run'], [0]), AutoBoundLogger::class)->value)->toBe(0)
        ->and(testRequireInstance($runtime->invoke([testRequireInstance($runtime->make(AutoBoundMethodConsumer::class), AutoBoundMethodConsumer::class), 'run']), AutoBoundLogger::class)->value)->toBe(32);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('preserves classes without converters when enabled', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->value('logger', 32), $mode, $this->path);
    expect(testRequireInstance($runtime->invoke(static fn(AutoBoundWithoutConverter $logger) => $logger), AutoBoundWithoutConverter::class)->value)->toBe('autowired');
    expect(fn(): mixed => $runtime->invoke(static fn(AutoBoundWithoutConverter $logger) => $logger, ['logger' => 32]))
        ->toThrow(TypeError::class);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('defers native conversion until runtime and validates the returned object', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->value('logger', 'missing')
        ->autowire('consumer', AutoBoundConsumer::class), $mode, $this->path);
    try {
        $runtime->get('consumer');
        throw new LogicException('Conversion must reject the missing binding.');
    } catch (DomainException|ContainerException $exception) {
        $cause = $mode === 'dynamic' ? $exception->getPrevious() : $exception;
        expect(testRequireInstance($cause, DomainException::class)->getMessage())->toContain('not found');
    }
})->with(['dynamic', 'compiled', 'prevalidated']);

it('keeps primitive type compatibility independent of class conversion', function () {
    $configuration = new ConfigurationContainer();
    $configuration->options()->enableAutoBind();
    $definitions = $configuration->definitions();
    foreach ([['value' => false, 'callback' => static fn(bool $value): bool => $value],
        ['value' => 0, 'callback' => static fn(int $value): int => $value],
        ['value' => 1, 'callback' => static fn(float $value): float => $value],
        ['value' => [], 'callback' => static fn(iterable $value): iterable => $value],
        ['value' => '32', 'callback' => static fn(string $value): string => $value],
        ['value' => null, 'callback' => static fn(?int $value): ?int => $value]] as $case) {
        $definitions->bind('value', $case['value']);
        expect($configuration->invoke($case['callback']))->toBe($case['value'] === 1 ? 1.0 : $case['value']);
    }
});

it('applies native conversion to legacy invocation recipes without requiring fallback', function () {
    $configuration = new ConfigurationContainer();
    $configuration->options()->enableAutoBind();
    $configuration->definitions()->bind('logger', 32)->bind('handler', [AutoBoundMethodConsumer::class, 'run']);
    $graph = \Infocyph\InterMix\DI\Build\DefinitionGraph::from(ContainerAccess::repository($configuration));
    $generator = new StaticRuntimeGenerator();
    $report = $generator->generate($graph, $this->path);
    $runtime = $generator->loadCompiled($this->path, $report['graph'], null);
    expect(testRequireInstance($runtime->get('handler'), AutoBoundLogger::class)->value)->toBe(32);

    $fresh = new ReflectionMethod($runtime, 'freshCompiledInvocationWithParameters');
    $result = null;
    $arguments = [AutoBoundMethodConsumer::class, 'run', ['logger' => 64], &$result];
    expect($fresh->invokeArgs($runtime, $arguments))->toBeTrue()->and(testRequireInstance($result, AutoBoundLogger::class)->value)->toBe(64);
    $arguments = [AutoBoundMethodConsumer::class, 'run', [0], &$result];
    expect($fresh->invokeArgs($runtime, $arguments))->toBeTrue()->and(testRequireInstance($result, AutoBoundLogger::class)->value)->toBe(0);
});

it('converts contextual literal bindings consistently across runtimes', function (string $mode) {
    $builder = new ContainerBuilder()->enableAutoBind()->autowire('consumer', AutoBoundConsumer::class);
    $builder->when(AutoBoundConsumer::class)->needs(AutoBoundLogger::class)->giveValue(32);
    $runtime = autoBindingRuntime($builder, $mode, $this->path);
    expect(testRequireInstance($runtime->get('consumer'), AutoBoundConsumer::class)->logger->value)->toBe(32);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('converts method argument attribute targets in runtime invocations', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->enableMethodAttributes()->value('identifier', 32)
        ->autowire('handler', AutoBoundMethodConsumer::class), $mode, $this->path);
    expect(testRequireInstance($runtime->invoke([testRequireInstance($runtime->get('handler'), AutoBoundMethodConsumer::class), 'attributed']), AutoBoundLogger::class)->value)->toBe(32);
})->with(['dynamic', 'compiled', 'prevalidated']);

it('converts class-named inputs and releases converted objects when their scope closes', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->enableAutoBind()->input(AutoBoundLogger::class)
        ->autowire('handler', AutoBoundPureMethodConsumer::class)
        ->autowire('consumer', AutoBoundConsumer::class, lifetime: LifetimeEnum::Scoped), $mode, $this->path);
    foreach (['request', 'job', 'scheduler'] as $scope) {
        $reference = $runtime->withinScope($scope, function (RuntimeContainerInterface $active): WeakReference {
            $logger = testRequireInstance($active->get('consumer'), AutoBoundConsumer::class)->logger;
            expect($logger->value)->toBe(32)
                ->and($active->invoke([testRequireInstance($active->get('handler'), AutoBoundPureMethodConsumer::class), 'run']))->toBe(32);
            return WeakReference::create($logger);
        }, [AutoBoundLogger::class => 32]);
        expect($reference->get())->toBeNull();
    }
})->with(['dynamic', 'compiled', 'prevalidated']);


it('preserves compatible named bindings when a typed native dependency also exists', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()
        ->autowire(AutoBoundLogger::class, AutoBoundLogger::class, ['value' => 64])
        ->autowire('logger', AutoBoundLogger::class, ['value' => 32])
        ->autowire('handler', AutoBoundPureMethodConsumer::class), $mode, $this->path);
    expect(testRequireInstance($runtime->get(AutoBoundLogger::class), AutoBoundLogger::class)->value)->toBe(64)
        ->and($runtime->invoke([testRequireInstance($runtime->get('handler'), AutoBoundPureMethodConsumer::class), 'run']))->toBe(32);
})->with(['dynamic', 'compiled', 'prevalidated']);


it('keeps default primitive resolution consistent when a named literal is incompatible', function (string $mode) {
    $runtime = autoBindingRuntime(new ContainerBuilder()->value('logger', 'invalid')
        ->autowire('consumer', AutoBoundDefaultScalarConsumer::class), $mode, $this->path);
    expect(testRequireInstance($runtime->get('consumer'), AutoBoundDefaultScalarConsumer::class)->logger)->toBe(1);
})->with(['dynamic', 'compiled', 'prevalidated']);
