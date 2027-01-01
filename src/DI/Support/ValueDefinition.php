<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Support;

use Infocyph\InterMix\DI\Internal\BoundedValueInspector;

/** @internal */
final readonly class ValueDefinition
{
    public mixed $value;

    /**
     * Wrap a literal so definition resolution never interprets it as executable metadata.
     */
    public function __construct(mixed $value)
    {
        $this->value = is_array($value)
            ? BoundedValueInspector::snapshot($value, 'Literal values', BoundedValueInspector::LITERAL_MAX_DEPTH)
            : $value;
    }
}
