<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

/**
 * Constructor injection for multiple interfaces + scalar strings.
 */
final class ClassInitWInterface
{
    private string $dbS;

    public function __construct(
        protected InterfaceA $interfaceA,
        protected InterfaceB $interfaceB,
        protected InterfaceC $interfaceC,
        protected string $myString,
        string $dbS
    ) {
        $this->dbS = $dbS;
    }

    /** @return array{classA: InterfaceA, classB: InterfaceB, classC: InterfaceC, myString: string, dbS: string} */
    public function getValues(): array
    {
        return [
            'classA'   => $this->interfaceA,
            'classB'   => $this->interfaceB,
            'classC'   => $this->interfaceC,
            'myString' => $this->myString,
            'dbS'      => $this->dbS,
        ];
    }
}
