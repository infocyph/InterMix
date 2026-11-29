<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\DI\Attribute\AttributeResolverInterface;
use Infocyph\InterMix\DI\Attribute\AttributeResolution;
use Reflector;

final class MethodAttrResolver implements AttributeResolverInterface
{
    /** @throws \InvalidArgumentException */
    #[\Override]
    public function resolve(
        object $attributeInstance,
        Reflector $target,
        RuntimeContainerInterface $container
    ): AttributeResolution {
        if (!$attributeInstance instanceof MethodAttr || !$target instanceof \ReflectionMethod) {
            throw new \InvalidArgumentException('Expected MethodAttr on a method.');
        }

        fwrite(
            STDERR,
            '[TEST] '
            . $attributeInstance->message
            . ' on '
            . $target->getName()
            . ' in '
            . $container::class
            . "\n"
        );

        return AttributeResolution::Unresolved;
    }
}
