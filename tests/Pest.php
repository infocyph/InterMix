<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ProductionContainer;
use Infocyph\InterMix\DI\RuntimeContainerInterface;

require_once __DIR__ . '/../src/functions.php';

/**
 * Package-internal access retained only for migrated low-level scope-store tests.
 *
 * @param array<string, mixed> $instances
 * @throws \ReflectionException
 */
function testEnterScope(
    RuntimeContainerInterface $runtime,
    string $scope,
    array $instances = [],
): RuntimeContainerInterface {
    $owner = $runtime instanceof ProductionContainer
        ? ProductionContainer::class
        : Container::class;
    new ReflectionMethod($owner, 'enterScope')->invoke($runtime, $scope, $instances);

    return $runtime;
}

/**
 * Package-internal access retained only for migrated low-level scope-store tests.
 * @throws \ReflectionException
 */
function testLeaveScope(RuntimeContainerInterface $runtime): RuntimeContainerInterface
{
    $owner = $runtime instanceof ProductionContainer
        ? ProductionContainer::class
        : Container::class;
    new ReflectionMethod($owner, 'leaveScope')->invoke($runtime);

    return $runtime;
}

/**
 * Require the concrete result type before inspecting a dynamically resolved test value.
 *
 * @template T of object
 * @param class-string<T> $class
 * @return T
 * @throws \RuntimeException
 */
function testRequireInstance(mixed $value, string $class): object
{
    if (!$value instanceof $class) {
        throw new RuntimeException('Expected ' . $class . ', got ' . get_debug_type($value));
    }

    return $value;
}

/**
 * Capture an expected exception without losing its concrete type or accepting a successful call.
 *
 * @template T of Throwable
 * @param callable(): mixed $operation
 * @param class-string<T> $class
 * @return T
 * @throws \RuntimeException
 */
function testRequireThrown(callable $operation, string $class): Throwable
{
    try {
        $operation();
    } catch (Throwable $failure) {
        return testRequireInstance($failure, $class);
    }

    throw new RuntimeException('Expected exception ' . $class . '.');
}

/**
 * Validate compilation reports retrieved from dynamically typed test state.
 *
 * @return array{compiled: list<string>, skipped: array<int|string, string>, digest: string, graph: string, build: string, artifact: string}
 * @throws \RuntimeException
 */
function testRequireCompilationReport(mixed $report): array
{
    if (!is_array($report)) {
        throw new RuntimeException('Expected a compilation report.');
    }

    $compiled = $report['compiled'] ?? null;
    $skipped = $report['skipped'] ?? null;
    $digest = $report['digest'] ?? null;
    $graph = $report['graph'] ?? null;
    $build = $report['build'] ?? null;
    $artifact = $report['artifact'] ?? null;

    if (!is_array($compiled) || !array_is_list($compiled) || !is_array($skipped)) {
        throw new RuntimeException('Invalid compilation report entries.');
    }
    if (!is_string($digest) || !is_string($graph) || !is_string($build) || !is_string($artifact)) {
        throw new RuntimeException('Invalid compilation report metadata.');
    }

    $compiledIds = [];
    foreach ($compiled as $id) {
        if (!is_string($id)) {
            throw new RuntimeException('Invalid compiled identifier.');
        }
        $compiledIds[] = $id;
    }

    $skippedReasons = [];
    foreach ($skipped as $id => $reason) {
        if (!is_string($reason)) {
            throw new RuntimeException('Invalid skipped definition reason.');
        }
        $skippedReasons[$id] = $reason;
    }

    return [
        'compiled' => $compiledIds,
        'skipped' => $skippedReasons,
        'digest' => $digest,
        'graph' => $graph,
        'build' => $build,
        'artifact' => $artifact,
    ];
}
