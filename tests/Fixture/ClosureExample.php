<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

final class ClosureExample
{
    public function __invoke(string $message): string
    {
        return "ClosureExample says: $message";
    }
}
