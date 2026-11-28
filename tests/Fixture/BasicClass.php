<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

/**
 * Simple class with NO constructor.
 * Tests basic instantiation via container.
 */
final class BasicClass
{
    public function sayHello(): string
    {
        return 'Hello from BasicClass';
    }
}
