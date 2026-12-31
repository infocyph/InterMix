<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Resolver\Concerns;

use Infocyph\InterMix\DI\Attribute\AttributeResolution;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionFunctionAbstract;
use ReflectionParameter;

trait ResolvesAssociativeParameters
{
    /**
     * @param ReflectionClass<object> $class
     * @param array<int|string, mixed> $processed
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function assertAutowireDependency(ReflectionFunctionAbstract $reflector, ReflectionParameter $parameter, ReflectionClass $class, string $type, array $processed): void
    {
        if ($type === 'constructor' && $parameter->getDeclaringClass()?->getName() === $class->getName()) {
            throw new ContainerException("Circular dependency on {$class->getName()}");
        }
        if ($this->alreadyExist($class->getName(), $processed)) {
            throw new ContainerException(
                "Multiple instances for {$class->getName()} in " . $this->ownerFor($reflector) . "::{$reflector->getShortName()}()",
            );
        }
    }

    /**
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     */
    private function autoBindParameter(ReflectionParameter $parameter, mixed $value): mixed
    {
        $type = $parameter->getType();
        if (!$type instanceof \ReflectionNamedType || $type->isBuiltin()) {
            return $value;
        }

        $class = ReflectionResource::getClassReflection(
            $this->normalizeSelfParent($type->getName(), $parameter->getDeclaringClass()),
        )->getName();

        return self::bindValue($class, $value, $type->allowsNull());
    }

    /**
     * @param class-string $candidate
     * @param array<int, \ReflectionNamedType> $group
     * @param ReflectionClass<object>|null $declaring
     */
    private function classSatisfiesGroup(string $candidate, array $group, ?ReflectionClass $declaring): bool
    {
        return array_all($group, function (\ReflectionNamedType $type) use ($candidate, $declaring): bool {
            $required = $this->normalizeSelfParent($type->getName(), $declaring);

            return (class_exists($required) || interface_exists($required)) && is_a($candidate, $required, true);
        });
    }

    /**
     * @param array<int, ReflectionParameter> $availableParams
     * @param array<int|string, mixed> $suppliedParameters
     * @param array<string, mixed> $parameterAttribute
     * @return array{
     *   availableParams: array<int, ReflectionParameter>,
     *   processed: array<string, mixed>,
     *   availableSupply: array<int|string, mixed>,
     *   sort: array<string, int>
     * }
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function resolveAssociativeParameters(
        ReflectionFunctionAbstract $reflector,
        array $availableParams,
        string $type,
        array $suppliedParameters,
        array $parameterAttribute,
        string $consumer,
    ): array {
        $processed = [];
        $paramsLeft = [];
        $sort = [];
        $availableSupply = $suppliedParameters;

        foreach ($availableParams as $key => $param) {
            $paramName = $param->getName();
            $sort[$paramName] = $key;

            if ($param->isVariadic()) {
                $paramsLeft[] = $param;

                break;
            }

            if ($param->isPassedByReference() && array_key_exists($paramName, $suppliedParameters)) {
                $processed[$paramName] = &$suppliedParameters[$paramName];
                unset($availableSupply[$paramName]);

                continue;
            }

            $resolvedValue = $this->tryResolveAssociative(
                $reflector,
                $param,
                $type,
                $suppliedParameters,
                $parameterAttribute,
                $processed,
                $consumer,
            );

            if ($resolvedValue !== AttributeResolution::Unresolved) {
                $processed[$paramName] = $resolvedValue;
                unset($availableSupply[$paramName]);

                continue;
            }

            $paramsLeft[] = $param;
        }

        return [
            'availableParams' => $paramsLeft,
            'processed' => $processed,
            'availableSupply' => $availableSupply,
            'sort' => $sort,
        ];
    }

    /**
     * @param array<int|string, mixed> $processed
     * @param array<int, array<int, \ReflectionNamedType>> $groups
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \InvalidArgumentException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Exception
     * @throws \Throwable
     */
    private function resolveAutowireGroups(
        ReflectionFunctionAbstract $reflector,
        ReflectionParameter $parameter,
        string $type,
        array $processed,
        array $groups,
    ): mixed {
        $declaring = $parameter->getDeclaringClass();
        foreach ($groups as $group) {
            foreach ($group as $named) {
                $name = $this->applyEnvOverride(
                    $this->normalizeSelfParent($named->getName(), $declaring),
                );
                if ($named->isBuiltin() || !class_exists($name)) {
                    continue;
                }

                $reflection = ReflectionResource::getClassReflection($name);
                if (!$reflection->isInstantiable() || !$this->classSatisfiesGroup($name, $group, $declaring)) {
                    continue;
                }
                $this->assertAutowireDependency($reflector, $parameter, $reflection, $type, $processed);

                return $this->classResolver->resolveClassInstance($reflection);
            }
        }

        return AttributeResolution::Unresolved;
    }

    /**
     * @param array<int, array<int, \ReflectionNamedType>> $groups
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Throwable
     */
    private function resolveCompatibleDefinition(ReflectionParameter $parameter, array $groups): mixed
    {
        $definition = $this->resolveByDefinitionType($parameter->getName(), $parameter);
        if ($definition === AttributeResolution::Unresolved) {
            return $definition;
        }
        if ($this->satisfiesAnyTypeGroup($definition, $groups, $parameter)) {
            return $definition;
        }
        if ($this->repository->isAutoBindEnabled()) {
            $bound = $this->autoBindParameter($parameter, $definition);
            // A converted result has already passed the single-class check in bindValue().
            if ($bound !== $definition) {
                return $bound;
            }
        }

        return AttributeResolution::Unresolved;
    }

    /**
     * @param array<int, array<int, \ReflectionNamedType>> $groups
     * @throws \Exception
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function resolveContextualGroups(string $consumer, ReflectionParameter $parameter, array $groups): mixed
    {
        if (!$this->repository->hasContextualBindings()) {
            return AttributeResolution::Unresolved;
        }

        $declaring = $parameter->getDeclaringClass();
        if ($consumer === '') {
            return AttributeResolution::Unresolved;
        }

        $namedBinding = '$' . $parameter->getName();
        if ($this->repository->hasContextualBinding($consumer, $namedBinding)) {
            return $this->suppliedParameterValue(
                $parameter,
                $this->resolveContextualBinding($consumer, $namedBinding),
            );
        }

        foreach (array_merge(...$groups) as $named) {
            $name = $this->normalizeSelfParent($named->getName(), $declaring);
            if ($named->isBuiltin() || !$this->repository->hasContextualBinding($consumer, $name)) {
                continue;
            }

            $resolved = $this->resolveContextualDependency(
                $consumer,
                ReflectionResource::getClassReflection($name),
            );
            if ($resolved === AttributeResolution::Unresolved) {
                continue;
            }
            $resolved = $this->suppliedParameterValue($parameter, $resolved);
            if ($this->satisfiesAnyTypeGroupsForDeclaring($resolved, $groups, $declaring)) {
                return $resolved;
            }
        }

        return AttributeResolution::Unresolved;
    }

    /**
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function resolveIndividualAttribute(
        ReflectionParameter $param,
        mixed $attributeValue,
    ): mixed {
        if (!is_string($attributeValue)) {
            return $this->suppliedParameterValue($param, $attributeValue);
        }

        $definition = $this->resolveByDefinitionType($attributeValue, $param);
        if ($definition !== AttributeResolution::Unresolved) {
            return $this->suppliedParameterValue($param, $definition);
        }

        if (function_exists($attributeValue)) {
            $reflectionFn = ReflectionResource::getFunctionReflection($attributeValue);

            return $attributeValue(...$this->resolve($reflectionFn, [], 'constructor'));
        }

        return $attributeValue;
    }

    /**
     * @param array<int, ReflectionAttribute<\Infocyph\InterMix\DI\Attribute\Inject>> $attributes
     * @return array<string, mixed>
     */
    private function resolveMethodAttributes(array $attributes): array
    {
        $first = $attributes[0] ?? null;
        if ($first === null || $first->getArguments() === []) {
            return [];
        }

        $arguments = $first->newInstance()->getMethodArguments();
        if (!is_array($arguments)) {
            return [];
        }

        $normalized = [];
        foreach ($arguments as $key => $value) {
            if (is_string($key)) {
                $normalized[$key] = $value;
            }
        }

        return $normalized;
    }

    /**
     * @param array<int, array<int, \ReflectionNamedType>> $groups
     */
    private function satisfiesAnyTypeGroup(mixed $value, array $groups, ReflectionParameter $parameter): bool
    {
        if ($groups === []) {
            return true;
        }

        $declaring = $parameter->getDeclaringClass();

        return array_any($groups, fn($group) => $this->satisfiesTypeGroup($value, $group, $declaring));
    }

    /**
     * @param array<int, array<int, \ReflectionNamedType>> $groups
     * @param ReflectionClass<object>|null $declaring
     */
    private function satisfiesAnyTypeGroupsForDeclaring(mixed $value, array $groups, ?ReflectionClass $declaring): bool
    {
        return array_any($groups, fn($group) => $this->satisfiesTypeGroup($value, $group, $declaring));
    }

    /**
     * @param array<int, \ReflectionNamedType> $group
     * @param ReflectionClass<object>|null $declaring
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     */
    private function satisfiesTypeGroup(mixed $value, array $group, ?ReflectionClass $declaring): bool
    {
        foreach ($group as $named) {
            if ($value === null && $named->allowsNull()) {
                continue;
            }
            if ($named->isBuiltin()) {
                if (self::acceptsBuiltinValue($value, $named->getName())) {
                    continue;
                }

                return false;
            }

            $name = $this->normalizeSelfParent($named->getName(), $declaring);
            if (!is_object($value) || !$value instanceof $name) {
                return false;
            }
        }

        return true;
    }

    private function suppliedParameterValue(ReflectionParameter $parameter, mixed $value): mixed
    {
        return $this->repository->isAutoBindEnabled() ? $this->autoBindParameter($parameter, $value) : $value;
    }

    /**
     * @param array<int|string, mixed> $suppliedParameters
     * @param array<string, mixed> $parameterAttribute
     * @param array<string, mixed> $processed
     * @throws \Exception
     * @throws \Infocyph\InterMix\Exceptions\ContainerException
     * @throws \Psr\Cache\InvalidArgumentException
     * @throws \ReflectionException
     * @throws \Throwable
     */
    private function tryResolveAssociative(
        ReflectionFunctionAbstract $reflector,
        ReflectionParameter $param,
        string $type,
        array $suppliedParameters,
        array $parameterAttribute,
        array $processed,
        string $consumer,
    ): mixed {
        $paramName = $param->getName();
        if (array_key_exists($paramName, $suppliedParameters)) {
            return $this->suppliedParameterValue($param, $suppliedParameters[$paramName]);
        }

        $groups = $this->extractTypeGroups($param);
        $contextual = $this->resolveContextualGroups($consumer, $param, $groups);
        if ($contextual !== AttributeResolution::Unresolved) {
            return $contextual;
        }

        $definition = $this->resolveCompatibleDefinition($param, $groups);
        if ($definition !== AttributeResolution::Unresolved) {
            return $definition;
        }

        if (array_key_exists($paramName, $parameterAttribute)) {
            $resolved = $this->resolveIndividualAttribute($param, $parameterAttribute[$paramName]);
            if ($resolved !== AttributeResolution::Unresolved) {
                return $resolved;
            }
        }

        return $groups === []
            ? AttributeResolution::Unresolved
            : $this->resolveAutowireGroups($reflector, $param, $type, $processed, $groups);
    }
}
