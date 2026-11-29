<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Build;

use Infocyph\InterMix\DI\Attribute\Inject;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;

/**
 * @phpstan-import-type ServiceArgument from StaticRuntimePlanner
 * @psalm-import-type ServiceArgument from StaticRuntimePlanner
 * @phpstan-import-type MethodPlan from StaticRuntimePlanner
 * @psalm-import-type MethodPlan from StaticRuntimePlanner
 * @internal
 */
final class StaticMethodPlanner
{
    /**
     * Plan a requested method with supplied overrides, returning a reason when unsupported.
     *
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $supplied
     * @return array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool}|string
     * @throws \ReflectionException
     */
    public function explicitPlan(
        DefinitionGraph $graph,
        ReflectionClass $class,
        string $methodName,
        array $supplied = [],
    ): array|string {
        if (!$class->hasMethod($methodName)) {
            return "method '{$class->getName()}::{$methodName}()' does not exist";
        }

        $resource = $graph->classResourcesFor($class->getName())['method'] ?? null;

        return $this->planMethod(
            $graph,
            $class,
            $class->getMethod($methodName),
            $supplied + $this->resourceParameters($resource),
        );
    }

    /**
     * Plan the configured or attributed post-construction method, or null when none applies.
     *
     * @param ReflectionClass<object> $class
     * @return array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool}|null
     * @throws \ReflectionException
     */
    public function plan(DefinitionGraph $graph, ReflectionClass $class): ?array
    {
        $resource = $graph->classResourcesFor($class->getName())['method'] ?? null;
        $methodName = $this->targetMethod($class, $resource);
        if ($methodName === null) {
            return null;
        }

        return $this->planMethod(
            $graph,
            $class,
            $class->getMethod($methodName),
            $this->resourceParameters($resource),
        );
    }

    /**
     * @param ReflectionClass<object> $class
     * @return array{configured: bool, method: string|null}
     */
    private function configuredMethod(ReflectionClass $class, mixed $candidate): array
    {
        if (!$candidate) {
            return ['configured' => false, 'method' => null];
        }

        return [
            'configured' => true,
            'method' => is_string($candidate) && $class->hasMethod($candidate) ? $candidate : null,
        ];
    }

    private function hasRuntimeParameterAttribute(DefinitionGraph $graph, ReflectionParameter $parameter): bool
    {
        return array_any(
            $parameter->getAttributes(),
            fn(ReflectionAttribute $attribute): bool => $attribute->getName() !== Inject::class
                && $graph->hasAttributeType($attribute->getName()),
        );
    }

    /**
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $supplied
     * @return array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool}
     */
    private function planMethod(DefinitionGraph $graph, ReflectionClass $class, ReflectionMethod $method, array $supplied): array
    {
        if (!$method->isPublic()) {
            return $this->runtimePlan($method);
        }
        if ($graph->methodAttributesEnabled()
            && array_any(
                $method->getParameters(),
                fn(ReflectionParameter $parameter): bool => $this->hasRuntimeParameterAttribute($graph, $parameter),
            )
        ) {
            return $this->runtimePlan($method);
        }

        $attributeArguments = [];
        if ($graph->methodAttributesEnabled()) {
            $attributeArguments = new StaticInjectPlanner()->methodArguments($graph, $method);
            if (is_string($attributeArguments)) {
                return $this->runtimePlan($method);
            }
        }

        $parameters = new StaticParameterPlanner()->callablePlan(
            $graph,
            $class,
            $method,
            $supplied,
            'method',
            true,
            $attributeArguments,
        );
        if (is_string($parameters)) {
            return $this->runtimePlan($method);
        }

        $reflectionParameters = $method->getParameters();
        $parameterNames = array_any(
            $reflectionParameters,
            static fn(ReflectionParameter $parameter): bool => $parameter->isVariadic(),
        )
            ? null
            : array_map(
                static fn(ReflectionParameter $parameter): string => $parameter->getName(),
                $reflectionParameters,
            );

        return [
            'method' => $method->getName(),
            'arguments' => $parameters['arguments'],
            'dependencies' => $parameters['dependencies'],
            ...($parameterNames !== null ? ['parameterNames' => $parameterNames] : []),
            ...($method->isStatic() ? ['static' => true] : []),
        ];
    }

    /** @return array<int|string, mixed> */
    private function resourceParameters(mixed $resource): array
    {
        if (!is_array($resource)) {
            return [];
        }

        $parameters = $resource['params'] ?? [];

        return is_array($parameters) ? $parameters : [];
    }

    /** @return array{method: string, arguments: list<ServiceArgument>, dependencies: list<string>, parameterNames?: list<string>, static?: bool, runtime?: bool} */
    private function runtimePlan(ReflectionMethod $method): array
    {
        return [
            'method' => $method->getName(),
            'arguments' => [],
            'dependencies' => [],
            'runtime' => true,
        ];
    }

    /** @param ReflectionClass<object> $class */
    private function targetMethod(ReflectionClass $class, mixed $resource): ?string
    {
        $registered = $this->configuredMethod(
            $class,
            is_array($resource) ? ($resource['on'] ?? null) : null,
        );
        if ($registered['configured']) {
            return $registered['method'];
        }

        return null;
    }
}
