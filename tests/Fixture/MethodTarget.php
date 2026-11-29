<?php

declare(strict_types=1);
namespace Infocyph\InterMix\Tests\Fixture;
use Infocyph\InterMix\DI\Attribute\Inject;

final class MethodTarget
{
    /** @var array{override: string, custom: string}|array{} */
    public array $result = [];

    #[MethodAttr('send')]
    #[ExampleAttr]
    public function send(
        #[Inject('api_key')] string $override,
        #[ExampleAttr('TEST')] string $custom
    ): void {
        $this->result = [
            'override' => $override,
            'custom' => $custom,
        ];
    }
}
