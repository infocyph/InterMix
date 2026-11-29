<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

use Attribute;

#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_PARAMETER)]
final class ExampleAttr
{
    public function __construct(public string $value)
    {
    }
}
