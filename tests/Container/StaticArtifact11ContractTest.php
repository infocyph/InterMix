<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Container;

use FilesystemIterator;
use Infocyph\InterMix\DI\Build\StaticRuntimeArtifactMetadata;
use Infocyph\InterMix\DI\Build\StaticRuntimeGenerator;
use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\Exceptions\ContainerException;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionMethod;
use RuntimeException;
use SplFileInfo;
use stdClass;

interface StaticArtifact11Left {}

interface StaticArtifact11Right {}

final class StaticArtifact11Service implements StaticArtifact11Left, StaticArtifact11Right {}

function staticArtifact11Path(): string
{
    return sys_get_temp_dir() . '/intermix-static-artifact11-' . bin2hex(random_bytes(8)) . '.php';
}

/**
 * @throws \RuntimeException
 */
function removeStaticArtifact11Tree(string $path): void
{
    foreach ([$path, $path . '.meta.json'] as $link) {
        if (is_link($link) || is_file($link)) {
            unlink($link);
        }
    }

    $root = $path . '.builds';
    if (!is_dir($root)) {
        return;
    }

    $entries = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST,
    );
    foreach ($entries as $entry) {
        if (!$entry instanceof SplFileInfo) {
            throw new RuntimeException('Expected an artifact filesystem entry.');
        }
        $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
    }
    rmdir($root);
}

it('publishes an immutable versioned build and atomically activates its runtime pointer', function () {
    $builder = ContainerBuilder::create(uniqid('artifact11_versioned_'))
        ->autowire('service', StaticArtifact11Service::class);
    $path = staticArtifact11Path();

    try {
        $report = $builder->compile($path);
        $runtime = $builder->productionPrevalidated($path, $report['digest']);

        expect(is_link($path))->toBeTrue()
            ->and(realpath($path))->toBe($report['artifact'])
            ->and(basename(dirname($report['artifact'])))->toBe($report['build'])
            ->and(is_file(dirname($report['artifact']) . '/manifest.json'))->toBeTrue()
            ->and($report['graph'])->toMatch('/^[a-f0-9]{32}$/')
            ->and($runtime->get('service'))->toBeInstanceOf(StaticArtifact11Service::class);
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('rejects a mismatched frozen graph before activating the artifact runtime', function () {
    $compiler = ContainerBuilder::create(uniqid('artifact11_graph_source_'))
        ->value('mode', 'source');
    $path = staticArtifact11Path();

    try {
        $compiler->compile($path);
        $loader = ContainerBuilder::create(uniqid('artifact11_graph_loader_'))
            ->value('mode', 'different');

        expect(fn() => $loader->production($path))
            ->toThrow(ContainerException::class, 'graph identity');
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('bounds artifact graph identity traversal even for values handled by fallback', function (): void {
    $value = [];
    for ($depth = 0; $depth < 520; ++$depth) {
        $value = [$value];
    }

    $builder = ContainerBuilder::create()->value('deep', $value);
    $path = staticArtifact11Path();

    try {
        expect(fn(): array => $builder->compile($path))
            ->toThrow(ContainerException::class, 'Static runtime graph identity exceeds its depth limit')
            ->and(is_file($path))->toBeFalse();
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('rejects oversized manifest and runtime files before prevalidated activation', function (): void {
    $path = staticArtifact11Path();
    try {
        $report = ContainerBuilder::create()->value('mode', 'valid')->compile($path, strict: true);
        $manifest = dirname($report['artifact']) . '/manifest.json';
        $original = file_get_contents($manifest);
        if (!is_string($original)) {
            throw new RuntimeException('Unable to read initial manifest.');
        }
        file_put_contents($manifest, str_repeat(' ', 2_097_153));
        expect(fn() => new StaticRuntimeGenerator()->loadPrevalidated($path, $report['digest']))
            ->toThrow(ContainerException::class, 'manifest exceeds its size limit');
        file_put_contents($manifest, $original);

        $file = fopen($report['artifact'], 'r+b');
        if ($file === false) {
            throw new RuntimeException('Unable to open runtime fixture.');
        }
        try {
            ftruncate($file, StaticRuntimeArtifactMetadata::MAX_RUNTIME_BYTES + 1);
        } finally {
            fclose($file);
        }
        expect(fn() => new StaticRuntimeGenerator()->loadPrevalidated($path, $report['digest']))
            ->toThrow(ContainerException::class, 'artifact exceeds its size limit');
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('publishes identical native bytes for equivalent selected environment maps', function (): void {
    $path = staticArtifact11Path();
    $make = static function (bool $reverse) use ($path): array {
        $builder = ContainerBuilder::create()->setEnvironment('production')->value('mode', 'ready');
        $interfaces = $reverse
            ? [StaticArtifact11Right::class, StaticArtifact11Left::class]
            : [StaticArtifact11Left::class, StaticArtifact11Right::class];
        foreach ($interfaces as $interface) {
            $builder->bindInterfaceForEnv('production', $interface, StaticArtifact11Service::class);
        }

        return $builder->compile($path, strict: true);
    };

    try {
        $first = $make(false);
        $second = $make(true);
        expect($second)->toBe($first)
            ->and(ContainerBuilder::loadProductionArtifact($path, $first['graph'], 'production')->get('mode'))->toBe('ready');
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('requires fallback for a scope hook without treating its name as a service ID', function (): void {
    $builder = ContainerBuilder::create()
        ->value('scope:request', 42)
        ->releaseIdentity('intermix-scope-hook')
        ->onScopeLeave('request', static function (): void {});
    $path = staticArtifact11Path();

    try {
        $report = $builder->compile($path);
        $manifest = new StaticRuntimeArtifactMetadata()->readCompatible($report['artifact']);
        expect($manifest['intermix_major'])->toBe(12)
            ->and($manifest['fallback']['required'])->toBeTrue()
            ->and($manifest['fallback']['ids'])->toBe([]);
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('requires an explicit matching release identity for opaque hybrid fallback state', function () {
    $path = staticArtifact11Path();

    try {
        $builder = ContainerBuilder::create(uniqid('artifact11_hybrid_'))
            ->releaseIdentity('release-a')
            ->factory('dynamic', static fn(): object => new stdClass());
        $report = $builder->compile($path);
        $runtime = $builder->productionPrevalidated($path, $report['digest']);

        expect($report['skipped'])->toHaveKey('dynamic')
            ->and($runtime->get('dynamic'))->toBeInstanceOf(stdClass::class);

        $missing = ContainerBuilder::create(uniqid('artifact11_hybrid_missing_'))
            ->factory('dynamic', static fn(): object => new stdClass());
        expect(fn() => $missing->production($path))
            ->toThrow(ContainerException::class, 'release identity');

        $wrong = ContainerBuilder::create(uniqid('artifact11_hybrid_wrong_'))
            ->releaseIdentity('release-b')
            ->factory('dynamic', static fn(): object => new stdClass());
        expect(fn() => $wrong->production($path))
            ->toThrow(ContainerException::class, 'release identity');
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('rejects an old ABI manifest before requiring its runtime file', function () {
    $path = staticArtifact11Path();
    $build = str_repeat('a', 32);
    $directory = $path . '.builds/' . $build;
    $sentinel = $path . '.executed';

    try {
        mkdir($directory, 0755, true);
        $runtimePath = $directory . '/runtime.php';
        file_put_contents(
            $runtimePath,
            "<?php file_put_contents(" . var_export($sentinel, true) . ", 'yes'); return new stdClass();\n",
        );
        $digest = hash_file('xxh128', $runtimePath);
        file_put_contents(
            $directory . '/manifest.json',
            json_encode([
                'abi' => 1,
                'intermix_major' => 10,
                'php' => PHP_MAJOR_VERSION . '.' . PHP_MINOR_VERSION,
                'digest' => $digest,
                'graph' => str_repeat('0', 32),
                'environment' => null,
                'compiled' => [],
                'skipped' => [],
                'fallback' => [
                    'required' => false,
                    'identity_required' => false,
                    'ids' => [],
                    'release_identity' => null,
                ],
                'artifact' => 'runtime.php',
                'build' => $build,
            ], JSON_THROW_ON_ERROR),
        );
        symlink($runtimePath, $path);

        expect(fn() => new StaticRuntimeGenerator()->load($path))
            ->toThrow(ContainerException::class, 'ABI')
            ->and(is_file($sentinel))->toBeFalse();
    } finally {
        if (is_file($sentinel)) {
            unlink($sentinel);
        }
        removeStaticArtifact11Tree($path);
    }
});

it('preserves the active build when publication of a replacement build fails', function () {
    $path = staticArtifact11Path();
    $probe = staticArtifact11Path();

    try {
        $first = ContainerBuilder::create(uniqid('artifact11_first_'))->value('mode', 'one');
        $first->compile($path);
        $active = realpath($path);

        $second = ContainerBuilder::create(uniqid('artifact11_second_'))->value('mode', 'two');
        $next = $second->compile($probe);
        mkdir($path . '.builds/' . $next['build'], 0755, true);

        $replacement = ContainerBuilder::create(uniqid('artifact11_replacement_'))->value('mode', 'two');
        expect(fn() => $replacement->compile($path))
            ->toThrow(ContainerException::class, 'incomplete')
            ->and(realpath($path))->toBe($active)
            ->and($first->production($path)->get('mode'))->toBe('one');
    } finally {
        removeStaticArtifact11Tree($path);
        removeStaticArtifact11Tree($probe);
    }
});


it('rejects corrupted reusable builds without replacing the active artifact', function (): void {
    $path = staticArtifact11Path();

    try {
        $first = ContainerBuilder::create()->value('mode', 'first')->compile($path);
        $second = ContainerBuilder::create()->value('mode', 'second')->compile($path);
        file_put_contents($first['artifact'], "<?php return null;\n");

        $candidate = ContainerBuilder::create()->value('mode', 'first');
        expect(fn() => $candidate->compile($path))
            ->toThrow(ContainerException::class, 'hash')
            ->and(realpath($path))->toBe($second['artifact'])
            ->and(ContainerBuilder::loadProductionArtifact($path, $second['graph'])->get('mode'))->toBe('second');
    } finally {
        removeStaticArtifact11Tree($path);
    }
});

it('retains the complete winner when a competing staged build reaches publication late', function (): void {
    $path = staticArtifact11Path();

    try {
        $builder = ContainerBuilder::create()->value('mode', 'shared');
        $report = $builder->compile($path);
        $published = dirname($report['artifact']);
        $staging = $path . '.builds/.staging-competitor';
        mkdir($staging);
        copy($report['artifact'], $staging . '/runtime.php');
        copy($published . '/manifest.json', $staging . '/manifest.json');

        $publish = new ReflectionMethod(StaticRuntimeGenerator::class, 'publishStagedBuild');
        $publish->invoke(new StaticRuntimeGenerator(), $staging, $published, $report['build']);

        expect(realpath($path))->toBe($report['artifact'])
            ->and(hash_file('xxh128', $report['artifact']))->toBe($report['digest'])
            ->and(is_dir($staging))->toBeTrue()
            ->and($builder->productionPrevalidated($path, $report['digest'])->get('mode'))->toBe('shared');

        $incomplete = $path . '.builds/incomplete-competitor';
        mkdir($incomplete);
        file_put_contents($incomplete . '/unexpected', 'incomplete');
        expect(fn(): mixed => $publish->invoke(new StaticRuntimeGenerator(), $staging, $incomplete, 'incomplete-competitor'))
            ->toThrow(ContainerException::class, 'incomplete');
        expect(realpath($path))->toBe($report['artifact']);
    } finally {
        removeStaticArtifact11Tree($path);
    }
});
