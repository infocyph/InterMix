<?php

declare(strict_types=1);
namespace Infocyph\InterMix\Tests\Fixture;
final class LogicOnlyTarget
{
    #[LogicOnlyAttr('debug')]
    public string $value = 'unchanged';
}
