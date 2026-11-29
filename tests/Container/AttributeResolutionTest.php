<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use Attribute;
use Infocyph\InterMix\DI\Attribute\AttributeResolverInterface;
use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\ConfigurationContainer;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\Tests\Fixture\DummyLogger;
use Infocyph\InterMix\Tests\Fixture\ExampleAttr;
use Infocyph\InterMix\Tests\Fixture\ExampleAttrResolver;
use Infocyph\InterMix\Tests\Fixture\LogicOnlyAttr;
use Infocyph\InterMix\Tests\Fixture\LogicOnlyAttrResolver;
use Infocyph\InterMix\Tests\Fixture\LogicOnlyTarget;
use Infocyph\InterMix\Tests\Fixture\MethodAttr;
use Infocyph\InterMix\Tests\Fixture\MethodAttrResolver;
use Infocyph\InterMix\Tests\Fixture\MethodTarget;
use Infocyph\InterMix\Tests\Fixture\MixedAttributeExample;
use Reflector;

uses()->group('di', 'attribute');

#[Attribute(Attribute::TARGET_PROPERTY)]
final class NullInjection {}

final class NullInjectionResolver implements AttributeResolverInterface
{
    #[\Override]
    public function resolve(object $attributeInstance, Reflector $target, RuntimeContainerInterface $container): mixed
    {
        return null;
    }
}

final class NullableAttributeTarget
{
    #[NullInjection]
    public ?string $value = 'not injected';
}

beforeEach(function () {
    $this->container = new ConfigurationContainer();
});

it('resolves built-in and custom attributes', function () {
    $c = $this->container;

    $c->options()->setOptions(
        injection: true,
        methodAttributes: true,
        propertyAttributes: true,
    );

    $c->attributeRegistry()->register(
        ExampleAttr::class,
        ExampleAttrResolver::class,
    );

    $c->definitions()->bind('name', 'hello');
    $instance = testRequireInstance($c->get(MixedAttributeExample::class), MixedAttributeExample::class);

    expect($instance->name)
        ->toBe('hello')
        ->and($instance->custom)->toBe('TEST');
});

it('supports method parameter attribute injection', function () {
    $c = $this->container;             // provided by pest’s beforeEach / helper

    /* 1️⃣  Enable attribute parsing on methods & properties */
    $c->options()->setOptions(
        injection:           true,
        methodAttributes:    true,
        propertyAttributes:  true,
    );

    /* 2️⃣  Register custom attribute + resolver */
    $c->attributeRegistry()->register(
        ExampleAttr::class,
        ExampleAttrResolver::class,
    );
    $c->attributeRegistry()->register(
        MethodAttr::class,
        MethodAttrResolver::class,
    );

    /* 3️⃣  Bind a container definition that Inject will pick up */
    $c->definitions()->bind('api_key', 'XYZ123');

    /* 4️⃣  Pre-register the method we want the container to invoke */
    $c->registration()->registerMethod(
        MethodTarget::class,
        'send',                          // ← will be called automatically
        ['override' => 'FOO'],           // user-supplied arg (merges with attrs)
    );

    /* 5️⃣  Resolve — constructor + send() are executed */
    $target = testRequireInstance($c->get(MethodTarget::class), MethodTarget::class);

    /* 6️⃣  Assert the merged result from:
            - user arg  ('override' => 'FOO')
            - ExampleAttr resolver ('custom'  => 'TEST')                     */
    expect($target->result)->toBe([
        'override' => 'FOO',
        'custom'   => 'TEST',
    ]);
});

it('supports logic-only custom attribute', function () {
    $c = $this->container;

    $c->attributeRegistry()->register(
        LogicOnlyAttr::class,
        LogicOnlyAttrResolver::class,
    );

    $c->options()->setOptions(
        methodAttributes: true,
        propertyAttributes: true,
    );

    $logger = new DummyLogger();
    $c->definitions()->bind(DummyLogger::class, $logger);
    $instance = testRequireInstance($c->get(LogicOnlyTarget::class), LogicOnlyTarget::class);
    expect($instance->value)->toBe('unchanged')
        ->and($logger->records)->toBe(['debug: value']);
});

it('returns the first positional Inject method argument when requested explicitly', function () {
    $inject = new Inject('first', 'second');

    expect($inject->getMethodArguments(0))->toBe('first');
});

it('treats null as a resolved custom attribute value', function () {
    $this->container->attributeRegistry()->register(
        NullInjection::class,
        NullInjectionResolver::class,
    );
    $this->container->options()->setOptions(propertyAttributes: true);

    $target = testRequireInstance($this->container->get(NullableAttributeTarget::class), NullableAttributeTarget::class);

    expect($target->value)->toBeNull();
});
