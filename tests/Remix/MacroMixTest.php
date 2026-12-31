<?php

declare(strict_types=1);

use Infocyph\InterMix\Remix\MacroMix;

/**
 * @method static string sayHello()
 * @method self setName(string $name)
 * @method string greet(string $name)
 * @method string whisper(string $message)
 * @method string ping()
 * @method string uppercase(string $value)
 * @method string reverse(string $value)
 * @method string shout(string $value)
 * @method static int lockedDirect()
 * @method static int lockedA()
 * @method static int lockedB()
 * @method static string lockFreeRead()
 * @method static string name(string $prefix)
 * @method static int suffix(string $value)
 */
final class MacroTestClass
{
    use MacroMix;

    public const ENABLE_LOCK = true;

    public string $name = '';

    /** @return Closure(string): self */
    public function nameMacro(): Closure
    {
        return function (string $name): self {
            $this->name = $name;

            return $this;
        };
    }
}

/**
 * @method static string direct()
 * @method static string configured()
 */
final class UnlockedMacroTestClass
{
    use MacroMix;

    public const ENABLE_LOCK = false;
}

final class StaticMacroMixin
{
    public static function ping(): string
    {
        return 'pong';
    }
}

final class MacroReceiver
{
    public function __construct(private readonly string $name) {}

    public function name(string $prefix): string
    {
        return $prefix . $this->name;
    }

    protected function suffix(int $value): int
    {
        return $value + 1;
    }
}

it('keeps mixed instance methods bound to their registered receivers', function (): void {
    $receiver = new MacroReceiver('receiver');
    MacroTestClass::mix($receiver);

    try {
        expect(MacroTestClass::name(prefix: 'original '))->toBe($receiver->name('original '))
            ->and(MacroTestClass::suffix('41'))->toBe(42);
    } finally {
        MacroTestClass::removeMacro('name');
        MacroTestClass::removeMacro('suffix');
    }
});

it('registers & calls macros', function () {
    MacroTestClass::macro('sayHello', static fn () => 'Hello, MacroMix!');
    expect(MacroTestClass::sayHello())->toBe('Hello, MacroMix!');
});

it('detects & removes macros', function () {
    MacroTestClass::macro('sayGoodbye', static fn () => 'Goodbye, MacroMix!');
    expect(MacroTestClass::hasMacro('sayGoodbye'))->toBeTrue();
    MacroTestClass::removeMacro('sayGoodbye');
    expect(MacroTestClass::hasMacro('sayGoodbye'))->toBeFalse();
});

it('supports method chaining in macros', function () {
    $origin = new MacroTestClass();
    MacroTestClass::macro('setName', $origin->nameMacro());

    $object = new MacroTestClass();
    $object->setName('MacroMix')->setName('Chained!');
    expect($object->name)->toBe('Chained!')
        ->and($origin->name)->toBe('');
});

it('mixes methods from another class', function () {
    $mixin = new class {
        public function greet(string $name): string
        {
            return "Hello, $name!";
        }

        protected function whisper(string $message): string
        {
            return "psst... $message";
        }
    };

    MacroTestClass::mix($mixin);

    $object = new MacroTestClass();

    expect($object->greet('World'))->toBe('Hello, World!');
    expect($object->whisper('John'))->toBe('psst... John');
});

it('mixes via class string', function () {
    // Confirm mix() accepts class names
    MacroTestClass::mix(StaticMacroMixin::class);

    expect((new MacroTestClass())->ping())->toBe('pong');
});

it('loads macros from a configuration array', function () {
    $config = [
        'uppercase' => fn (string $value): string => strtoupper($value),
        'reverse'   => fn (string $value): string => strrev($value),
    ];

    MacroTestClass::loadMacrosFromConfig($config);

    $object = new MacroTestClass();
    expect($object->uppercase('hello'))->toBe('HELLO');
    expect($object->reverse('hello'))->toBe('olleh');
});

it('loads macros from annotations', function () {
    $mixin = new class {
        /**
         * @Macro("shout")
         */
        public function shout(string $value): string
        {
            return strtoupper($value).'!';
        }
    };

    MacroTestClass::loadMacrosFromAnnotations($mixin);

    expect((new MacroTestClass())->shout('hello'))->toBe('HELLO!');
});

it('retrieves all registered macros', function () {
    MacroTestClass::macro('macroOne', fn () => 'Macro 1');
    MacroTestClass::macro('macroTwo', fn () => 'Macro 2');

    $macros = MacroTestClass::getMacros();
    $keys   = array_keys($macros);

    expect($keys)->toContain('macroOne', 'macroTwo');
    expect($macros['macroOne']())->toBe('Macro 1');
    expect($macros['macroTwo']())->toBe('Macro 2');
});

it('throws when calling an undefined macro', function () {
    $object = new MacroTestClass();
    expect(fn (): mixed => $object->__call('undefinedMacro', []))
        ->toThrow(Exception::class, sprintf(
            'Method %s::undefinedMacro does not exist.',
            MacroTestClass::class
        ));
});

it('uses the direct mutation path when locking is disabled', function () {
    UnlockedMacroTestClass::macro('direct', static fn(): string => 'ok');
    UnlockedMacroTestClass::loadMacrosFromConfig([
        'configured' => static fn(): string => 'configured',
    ]);

    expect(UnlockedMacroTestClass::direct())->toBe('ok')
        ->and(UnlockedMacroTestClass::configured())->toBe('configured');

    UnlockedMacroTestClass::removeMacro('direct');
    expect(UnlockedMacroTestClass::hasMacro('direct'))->toBeFalse();
});

it('protects direct and bulk mutations when locking is enabled', function () {
    MacroTestClass::macro('lockedDirect', static fn(): int => 1);
    MacroTestClass::loadMacrosFromConfig([
        'lockedA' => static fn(): int => 2,
        'lockedB' => static fn(): int => 3,
    ]);

    expect(MacroTestClass::lockedDirect())->toBe(1)
        ->and(MacroTestClass::lockedA())->toBe(2)
        ->and(MacroTestClass::lockedB())->toBe(3);

    MacroTestClass::removeMacro('lockedDirect');
    expect(MacroTestClass::hasMacro('lockedDirect'))->toBeFalse();
});

it('releases the mutation lock when an operation throws', function () {
    $mutate = new ReflectionMethod(MacroTestClass::class, 'mutate');

    expect(fn(): mixed => $mutate->invoke(null, static fn() => throw new RuntimeException('failed')))
        ->toThrow(RuntimeException::class, 'failed');

    $path = sys_get_temp_dir() . '/intermix-locks/macro-' . hash('xxh128', MacroTestClass::class) . '.lock';
    $handle = fopen($path, 'c');
    if ($handle === false) {
        throw new RuntimeException('Unable to open test lock.');
    }

    expect(flock($handle, LOCK_EX | LOCK_NB))->toBeTrue();
    flock($handle, LOCK_UN);
    fclose($handle);
});

it('keeps reads and macro execution lock-free', function () {
    MacroTestClass::macro('lockFreeRead', static fn(): string => 'read');
    $path = sys_get_temp_dir() . '/intermix-locks/macro-' . hash('xxh128', MacroTestClass::class) . '.lock';
    $handle = fopen($path, 'c');
    if ($handle === false) {
        throw new RuntimeException('Unable to open test lock.');
    }
    flock($handle, LOCK_EX);

    try {
        expect(MacroTestClass::hasMacro('lockFreeRead'))->toBeTrue()
            ->and(MacroTestClass::getMacros())->toHaveKey('lockFreeRead')
            ->and(MacroTestClass::lockFreeRead())->toBe('read');
    } finally {
        flock($handle, LOCK_UN);
        fclose($handle);
    }
});
