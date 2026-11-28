<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Internal;

use Closure;
use Infocyph\InterMix\DI\ProductionContainer;
use LogicException;

/** @internal */
final class ProductionContainerAccess
{
    /**
     * Attach a caller-supplied fallback through the protected production runtime boundary.
     *
     * @throws LogicException
     */
    public static function attachFallback(
        ProductionContainer $runtime,
        ConfigurationContainer $fallback,
    ): void {
        $attach = Closure::bind(
            static function (ProductionContainer $runtime, ConfigurationContainer $fallback): void {
                if ($runtime->fallback !== $fallback) {
                    $runtime->fallbackDefinitions = [];
                    $runtime->runtimeIslands = null;
                }

                $runtime->captureFallbackDefinitions($fallback);
                $runtime->installFallbackBridges($fallback);
                $runtime->fallback = $fallback;
                ProductionFallbackState::synchronizeScopes($fallback, $runtime->compiledScope(), $runtime->compiledIds());
            },
            null,
            ProductionContainer::class,
        );
        if ($attach === null) {
            throw new LogicException('Unable to bind the production fallback boundary.');
        }

        $attach($runtime, $fallback);
    }
}
