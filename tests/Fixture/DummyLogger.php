<?php

declare(strict_types=1);
namespace Infocyph\InterMix\Tests\Fixture;

final class DummyLogger
{
    /** @var list<string> */
    public array $records = [];

    public function log(string $msg): void
    {
        $this->records[] = $msg;
    }
}
