<?php

declare(strict_types=1);

use Fiber;
use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\ProductionContainer;
use Infocyph\InterMix\DI\RuntimeContainerInterface;
use Infocyph\InterMix\Exceptions\ContainerException;
use Infocyph\InterMix\Exceptions\ScopeCleanupException;
use RuntimeException;
use WeakReference;

final class CandidateReadinessMethodProbe
{
    #[Inject(value: 'attribute')]
    public function __invoke(string $value = 'default'): string
    {
        return $value;
    }

    #[Inject(value: 'attribute')]
    public function run(string $value = 'default'): string
    {
        return $value;
    }

    #[Inject(value: 'static-attribute')]
    public static function staticRun(string $value = 'default'): string
    {
        return $value;
    }
}

function candidateReadinessArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-candidate-readiness-' . bin2hex(random_bytes(8)) . '.php';
}

function candidateReadinessRemoveArtifact(?string $path): void
{
    if ($path === null) {
        return;
    }

    foreach ([$path, $path . '.meta.json'] as $artifact) {
        if (is_file($artifact)) {
            unlink($artifact);
        }
    }
}

/**
 * @return array{RuntimeContainerInterface, string|null}
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function candidateReadinessRuntime(ContainerBuilder $builder, bool $production): array
{
    if (!$production) {
        return [$builder->build(), null];
    }

    $path = candidateReadinessArtifactPath();
    $builder->releaseIdentity('candidate-readiness')->compile($path);

    return [$builder->production($path), $path];
}

/**
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function candidateReadinessAssertFullRecovery(bool $production, bool $fiber): void
{
    $leaves = [];
    $builder = ContainerBuilder::create(uniqid('candidate-recovery-', true));
    foreach (['outer', 'inner'] as $scope) {
        $builder->onScopeLeave($scope, static function (string $left) use (&$leaves): void {
            $leaves[] = $left;
            throw new RuntimeException('cleanup-' . $left);
        });
    }
    [$runtime, $path] = candidateReadinessRuntime($builder, $production);

    try {
        $work = static function () use ($runtime, &$leaves): array {
            testEnterScope($runtime, 'outer');
            testEnterScope($runtime, 'inner');

            $failure = null;
            try {
                $runtime->resetCurrentExecutionScope();
            } catch (ScopeCleanupException $exception) {
                $failure = $exception;
            }

            testEnterScope($runtime, 'fresh');
            testLeaveScope($runtime);

            return [$failure, $leaves];
        };

        [$failure, $observed] = $fiber
            ? (static function () use ($work): array {
                $fiber = new Fiber($work);
                $fiber->start();

                $result = $fiber->getReturn();
                if (!is_array($result) || !array_is_list($result) || count($result) !== 2) {
                    throw new RuntimeException('Expected cleanup failure and observed scope leaves.');
                }
                return [$result[0], $result[1]];
            })()
            : $work();

        $failure = testRequireInstance($failure, ScopeCleanupException::class);
        expect($failure->cleanupFailureCount)->toBe(2)
            ->and($observed)->toBe(['inner', 'outer']);
    } finally {
        candidateReadinessRemoveArtifact($path);
    }
}

/**
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function candidateReadinessAssertDrainingAdmission(bool $production): void
{
    $builder = ContainerBuilder::create(uniqid('candidate-draining-', true));
    [$runtime, $path] = candidateReadinessRuntime($builder, $production);

    try {
        $context = null;
        $child = null;

        $ownerFailure = null;
        try {
            $runtime->withinScope('owner', static function (RuntimeContainerInterface $active) use (&$context, &$child): void {
                $context = $active->captureScopeContext();
                $child = new Fiber(static function () use ($active, $context): void {
                    $active->withinScopeContext($context, static function (): void {
                        expect(Fiber::suspend())->toBeNull();
                    });
                });
                $child->start();
            });
        } catch (ContainerException $exception) {
            $ownerFailure = $exception;
        }

        $ownerFailure = testRequireInstance($ownerFailure, ContainerException::class);
        $context = testRequireInstance($context, \Infocyph\InterMix\DI\ScopeContext::class);
        $child = testRequireInstance($child, Fiber::class);
        expect($ownerFailure->getMessage())->toContain('child execution carriers are still attached');

        $late = new Fiber(static fn(): mixed => $runtime->withinScopeContext(
            $context,
            static fn() => 'unexpected',
        ));
        expect(fn(): mixed => $late->start())
            ->toThrow(ContainerException::class, 'draining');

        $child->resume();
        $runtime->resetCurrentExecutionScope();

        expect(fn(): mixed => $runtime->withinScopeContext($context, static fn() => 'stale'))
            ->toThrow(ContainerException::class);
    } finally {
        candidateReadinessRemoveArtifact($path);
    }
}

/**
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \ReflectionException
 * @throws \RuntimeException
 * @throws \InvalidArgumentException
 */
function candidateReadinessAssertReleasedPayload(bool $production): void
{
    $builder = ContainerBuilder::create(uniqid('candidate-release-', true))
        ->input('request');
    [$runtime, $path] = candidateReadinessRuntime($builder, $production);

    try {
        $seed = new stdClass();
        $weak = WeakReference::create($seed);
        $iterator = $runtime->withinScope(
            'request',
            static fn(RuntimeContainerInterface $active): mixed => $active->tagged('empty'),
            ['request' => $seed],
        );

        unset($seed);
        gc_collect_cycles();

        expect($weak->get())->toBeNull();
        expect(iterator_to_array((static function () use ($iterator): \Generator {
            yield from $iterator;
        })()))->toBe([]);

        $seed = new stdClass();
        $weak = WeakReference::create($seed);
        $context = $runtime->withinScope(
            'request',
            static fn(RuntimeContainerInterface $active): mixed => $active->captureScopeContext(),
            ['request' => $seed],
        );

        unset($seed);
        gc_collect_cycles();

        expect($context)->not->toBeNull()
            ->and($weak->get())->toBeNull();
    } finally {
        candidateReadinessRemoveArtifact($path);
    }
}

it('drains every safely closable dynamic frame after multiple cleanup failures', function () {
    candidateReadinessAssertFullRecovery(false, false);
    candidateReadinessAssertFullRecovery(false, true);
});

it('drains every safely closable production frame after multiple cleanup failures', function () {
    candidateReadinessAssertFullRecovery(true, false);
    candidateReadinessAssertFullRecovery(true, true);
});

it('releases closed dynamic scope payloads while stale handles stay alive', function () {
    candidateReadinessAssertReleasedPayload(false);
});

it('releases closed production scope payloads while stale handles stay alive', function () {
    candidateReadinessAssertReleasedPayload(true);
});

it('rejects new dynamic attachments after owner close enters recovery', function () {
    candidateReadinessAssertDrainingAdmission(false);
});

it('rejects new production attachments after owner close enters recovery', function () {
    candidateReadinessAssertDrainingAdmission(true);
});

it('applies method-level Inject consistently across callable forms and supplied precedence', function () {
    foreach ([false, true] as $production) {
        $builder = ContainerBuilder::create(uniqid('candidate-method-attrs-', true))
            ->enableMethodAttributes(true);
        [$runtime, $path] = candidateReadinessRuntime($builder, $production);

        try {
            $target = new CandidateReadinessMethodProbe();

            $method = $target->run(...);
            expect($runtime->invoke([$target, 'run']))->toBe('attribute')
                ->and($runtime->invoke([CandidateReadinessMethodProbe::class, 'staticRun']))->toBe('static-attribute')
                ->and($runtime->invoke($target))->toBe('attribute')
                ->and($runtime->invoke($method))->toBe('attribute')
                ->and($runtime->invoke([$target, 'run'], ['value' => 'supplied']))->toBe('supplied');
        } finally {
            candidateReadinessRemoveArtifact($path);
        }
    }
});
