<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Resolver\Concerns;

use Infocyph\InterMix\Exceptions\ContainerException;
use Psr\Cache\InvalidArgumentException;
use ReflectionException;
use ReflectionFunctionAbstract;
use ReflectionMethod;
use ReflectionParameter;

trait ResolvesNumericAndVariadicParameters
{
    /**
     * @param array<int|string, mixed> $processed
     * @param array<int|string, mixed> $variadic
     * @param array<string, int> $sort
     * @return array<int<0, max>|string, mixed>
     */
    private function processVariadic(
        array $processed,
        array $variadic,
        array $sort,
    ): array {
        $positional = array_filter($variadic, is_int(...), ARRAY_FILTER_USE_KEY);
        if ($positional !== []) {
            uksort(
                $processed,
                static fn(int|string $a, int|string $b): int => ($sort[(string) $a] ?? PHP_INT_MAX) <=> ($sort[(string) $b] ?? PHP_INT_MAX),
            );
            $processed = array_merge(array_values($processed), $positional);
            $variadic = array_diff_key($variadic, $positional);
        }

        // PHP array_merge preserves named keys and renumbers every integer key from zero.
        /** @var array<int<0, max>|string, mixed> $merged */
        $merged = array_merge($processed, $variadic);

        return $merged;
    }

    /**
     * @throws ContainerException
     */
    private function resolveFallbackValue(ReflectionParameter $param, ReflectionFunctionAbstract $reflector): mixed
    {
        if ($param->isDefaultValueAvailable()) {
            return $param->getDefaultValue();
        }

        if ($param->allowsNull()) {
            return null;
        }

        $owner = $reflector instanceof ReflectionMethod
            ? $reflector->getDeclaringClass()->getName()
            : $reflector->getName();

        throw new ContainerException(
            "Resolution failed for '{$param->getName()}' in {$owner}::{$reflector->getShortName()}()",
        );
    }

    /**
     * @param array<int, ReflectionParameter> $availableParams
     * @param array<int|string, mixed> $suppliedParameters
     * @return array{
     *   processed: array<string, mixed>,
     *   variadic: array<int|string, mixed>|null
     * }
     *
     * @throws ContainerException
     * @throws ReflectionException
     * @throws InvalidArgumentException
     */
    private function resolveNumericDefaultParameters(
        ReflectionFunctionAbstract $reflector,
        array $availableParams,
        array $suppliedParameters,
        bool $applyAttribute,
    ): array {
        $processed = [];
        $variadic = null;
        foreach ($availableParams as $param) {
            $paramName = $param->getName();

            if ($param->isVariadic()) {
                $variadic = $suppliedParameters;

                break;
            }

            $data = $applyAttribute ? $this->resolveParameterAttribute($param) : ['isResolved' => false, 'inject' => false, 'value' => null];
            if ($data['isResolved']) {
                $data['inject'] && $processed[$paramName] = $this->suppliedParameterValue($param, $data['value']);

                continue;
            }

            $processed[$paramName] = $this->resolveFallbackValue($param, $reflector);
        }

        return [
            'processed' => $processed,
            'variadic' => $variadic,
        ];
    }
}
