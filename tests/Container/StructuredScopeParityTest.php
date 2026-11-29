<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\ProductionContainer;
use Infocyph\InterMix\DI\Support\LifetimeEnum;
use Infocyph\InterMix\Exceptions\ContainerException;

final class StructuredParityScopedLeaf {}

function structuredParityArtifactPath(): string
{
    return sys_get_temp_dir() . '/intermix-structured-parity-' . bin2hex(random_bytes(8)) . '.php';
}

function removeStructuredParityArtifact(string $path): void
{
    foreach ([$path, $path . '.meta.json'] as $artifact) {
        if (is_file($artifact)) {
            unlink($artifact);
        }
    }
}

/**
 * @param Container|ProductionContainer $container
 * @throws \Exception
 * @throws \Psr\Cache\InvalidArgumentException
 * @throws \Throwable
 * @throws \Infocyph\InterMix\Exceptions\ContainerException
 * @throws \Infocyph\InterMix\Exceptions\ScopeCleanupException
 */
function exerciseStructuredScopeParity(object $container): void
{
    testEnterScope($container, 'request', ['request.seed' => 'seeded']);
    $parentLeaf = $container->get('leaf');
    $parentIsland = $container->get('island');
    $context = $container->captureScopeContext();

    $spawn = static function () use ($container, $context): Fiber {
        return new Fiber(static fn(): array => $container->withinScopeContext(
            $context,
            static function (Container|ProductionContainer $active): array {
                $sharedLeaf = $active->get('leaf');
                $sharedIsland = $active->get('island');
                $seed = $active->get('request.seed');
                testEnterScope($active, 'nested');
                $nestedLeaf = $active->get('leaf');
                $nestedIsland = $active->get('island');
                expect(Fiber::suspend('nested-ready'))->toBeNull();
                testLeaveScope($active);

                return [
                    $sharedLeaf,
                    $sharedIsland,
                    $nestedLeaf,
                    $nestedIsland,
                    $active->get('leaf'),
                    $active->get('island'),
                    $seed,
                ];
            },
        ));
    };

    $left = $spawn();
    $right = $spawn();
    expect($left->start())->toBe('nested-ready')
        ->and($right->start())->toBe('nested-ready');
    $left->resume();
    $right->resume();
    $leftResult = $left->getReturn();
    $rightResult = $right->getReturn();
    if (!is_array($leftResult) || !array_is_list($leftResult) || count($leftResult) !== 7
        || !is_array($rightResult) || !array_is_list($rightResult) || count($rightResult) !== 7
    ) {
        throw new RuntimeException('Expected seven scope parity results from each Fiber.');
    }

    foreach ([$leftResult, $rightResult] as $result) {
        expect($result[0])->toBe($parentLeaf)
            ->and($result[1])->toBe($parentIsland)
            ->and($result[2])->not->toBe($parentLeaf)
            ->and($result[3])->not->toBe($parentIsland)
            ->and($result[4])->toBe($parentLeaf)
            ->and($result[5])->toBe($parentIsland)
            ->and($result[6])->toBe('seeded');
    }

    expect($leftResult[2])->not->toBe($rightResult[2])
        ->and($leftResult[3])->not->toBe($rightResult[3]);

    $throwing = new Fiber(static function () use ($container, $context): void {
        $container->withinScopeContext(
            $context,
            static function (Container|ProductionContainer $active): never {
                testEnterScope($active, 'nested-failure');
                $active->get('leaf');
                throw new RuntimeException('parity-child-failure');
            },
        );
    });
    expect(fn(): mixed => $throwing->start())->toThrow(RuntimeException::class, 'parity-child-failure')
        ->and($container->get('leaf'))->toBe($parentLeaf)
        ->and($container->get('island'))->toBe($parentIsland);

    testLeaveScope($container);
    $container->resetCurrentExecutionScope();
    $container->resetCurrentExecutionScope();

    $stale = new Fiber(static fn(): mixed => $container->withinScopeContext(
        $context,
        static fn(): null => null,
    ));
    expect(fn(): mixed => $stale->start())->toThrow(ContainerException::class);
}

it('keeps structured scope semantics identical in the dynamic container', function (): void {
    $container = ContainerBuilder::create(uniqid('structured_parity_dynamic_'))
        ->releaseIdentity('intermix-test')
        ->input('request.seed')
        ->autowire('leaf', StructuredParityScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->factory('island', static fn(): stdClass => new stdClass(), lifetime: LifetimeEnum::Scoped)
        ->build();

    exerciseStructuredScopeParity($container);
});

it('keeps structured scope semantics identical across compiled runtime islands', function (): void {
    $builder = ContainerBuilder::create(uniqid('structured_parity_compiled_'))
        ->releaseIdentity('intermix-test');
    $builder->input('request.seed')
        ->autowire('leaf', StructuredParityScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->factory('island', static fn(): stdClass => new stdClass(), lifetime: LifetimeEnum::Scoped);

    $path = structuredParityArtifactPath();
    try {
        $builder->compile($path);
        $runtime = $builder->production($path);
        exerciseStructuredScopeParity($runtime);
    } finally {
        removeStructuredParityArtifact($path);
    }
});

it('keeps structured scope semantics identical across independent frozen production runtimes', function (): void {
    $builder = ContainerBuilder::create(uniqid('structured_parity_frozen_'))
        ->releaseIdentity('intermix-test');
    $builder->input('request.seed')
        ->autowire('leaf', StructuredParityScopedLeaf::class, lifetime: LifetimeEnum::Scoped)
        ->factory('island', static fn(): stdClass => new stdClass(), lifetime: LifetimeEnum::Scoped);

    $path = structuredParityArtifactPath();
    try {
        $builder->compile($path);
        $first = $builder->production($path);
        $second = $builder->production($path);

        expect($first)->not->toBe($second);
        exerciseStructuredScopeParity($first);
        exerciseStructuredScopeParity($second);
    } finally {
        removeStructuredParityArtifact($path);
    }
});
