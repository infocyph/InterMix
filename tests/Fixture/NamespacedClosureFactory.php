<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

use Infocyph\InterMix\DI\Container;
use stdClass;

final class NamespacedClosureFactory
{
    /**
     * @return array{0:string,1:stdClass}
     * @throws \RuntimeException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    public static function invoke(Container $container): array
    {
        $withoutArguments = $container->invoke(static fn(): string => 'ok');
        $withArgument = $container->invoke(static fn(stdClass $value): stdClass => $value);
        if (!is_string($withoutArguments) || !$withArgument instanceof stdClass) {
            throw new \RuntimeException('Unexpected closure invocation results.');
        }

        return [$withoutArguments, $withArgument];
    }
}
