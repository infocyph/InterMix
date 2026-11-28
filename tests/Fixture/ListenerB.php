<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

final class ListenerB
{
    public function __invoke(): string
    {
        return 'B';
    }
}
