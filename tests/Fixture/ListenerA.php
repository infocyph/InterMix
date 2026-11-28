<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

final class ListenerA
{
    public function __invoke(): string
    {
        return 'A';
    }
}
