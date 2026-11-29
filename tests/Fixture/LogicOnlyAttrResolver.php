<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

use Infocyph\InterMix\DI\Attribute\AttributeResolverInterface;
use Infocyph\InterMix\DI\Attribute\AttributeResolution;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use ReflectionProperty;
use Reflector;

final class LogicOnlyAttrResolver implements AttributeResolverInterface
{
    /**
     * @throws \InvalidArgumentException
     * @throws \Psr\Container\NotFoundExceptionInterface
     * @throws \Psr\Container\ContainerExceptionInterface
     */
    #[\Override]
    public function resolve(object $attributeInstance, Reflector $target, RuntimeContainerInterface $container): AttributeResolution
    {
        if (!$attributeInstance instanceof LogicOnlyAttr || !$target instanceof ReflectionProperty) {
            throw new \InvalidArgumentException('Expected LogicOnlyAttr on a property.');
        }

        $logger = $container->get(DummyLogger::class);
        if (!$logger instanceof DummyLogger) {
            throw new \InvalidArgumentException('Expected a test logger.');
        }
        $logger->log($attributeInstance->level . ': ' . $target->getName());

        return AttributeResolution::Unresolved;
    }
}
