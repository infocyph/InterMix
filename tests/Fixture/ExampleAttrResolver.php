<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Attribute\AttributeResolverInterface;
use Reflector;

final class ExampleAttrResolver implements AttributeResolverInterface
{
    /** @throws \InvalidArgumentException */
    #[\Override]
    public function resolve(
        object $attributeInstance,
        Reflector $target,
        RuntimeContainerInterface $container
    ): mixed {
        if (!$attributeInstance instanceof ExampleAttr) {
            throw new \InvalidArgumentException('Expected ExampleAttr.');
        }

        return strtoupper($attributeInstance->value);
    }
}
