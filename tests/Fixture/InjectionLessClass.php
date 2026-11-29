<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

final class InjectionLessClass
{
    public ?string $internalProperty = null;
    public static ?string $staticProperty = null;

    public function __construct(private string $id)
    {
    }

    /** @return array{internalProperty: string, staticProperty: string, constructor: string, method: string} */
    public function ilc(string $param): array
    {
        return [
            'internalProperty' => $this->internalProperty ?? 'xyz',
            'staticProperty'   => self::$staticProperty ?? 'xyz',
            'constructor'      => $this->id,
            'method'           => $param
        ];
    }
}
