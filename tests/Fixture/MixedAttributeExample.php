<?php

declare(strict_types=1);
namespace Infocyph\InterMix\Tests\Fixture;

use Infocyph\InterMix\DI\Attribute\Inject;
use stdClass;

final class MixedAttributeExample
{
    #[Inject]
    public ?stdClass $std = null;

    #[Inject('name')]
    public string $name = 'not injected';

    #[ExampleAttr('TEST')]
    public string $custom = 'not injected';
}
