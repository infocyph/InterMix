<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Infocyph\InterMix\DI\ProductionContainer;

/** @internal */
abstract class ProductionContainerAccess extends ProductionContainer
{
    /**
     * Attach a caller-supplied fallback through the protected production runtime boundary.
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \InvalidArgumentException
     */
    public static function attachFallback(
        ProductionContainer $runtime,
        ConfigurationContainer $fallback,
    ): void {
        $runtime->attachRuntimeFallback($fallback);
    }
}
