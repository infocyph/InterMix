<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

/**
 * If ClassB also depends on ClassA, it forms a cycle.
 */
final class ServiceA
{
    public function __construct(ServiceB $b)
    {
        // cycle if b also depends on a
    }
}
