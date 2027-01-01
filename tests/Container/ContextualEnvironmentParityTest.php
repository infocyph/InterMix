<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\Attribute\Inject;
use Infocyph\InterMix\DI\ContainerBuilder;

interface BatchBEnvironmentService {}
final class BatchBDefaultService implements BatchBEnvironmentService {}
final class BatchBSelectedService implements BatchBEnvironmentService {}

readonly class BatchBConsumer
{
    public function __construct(
        public BatchBEnvironmentService $service,
        public int $limit,
        public bool $enabled,
        public ?string $label,
    ) {}

    /** @return array{int, BatchBEnvironmentService} */
    public function report(int $limit, BatchBEnvironmentService $service): array
    {
        return [$limit, $service];
    }
}

final readonly class BatchBReportConsumer extends BatchBConsumer {}

test('named contextual literals and environment aliases have dynamic and compiled parity', function (): void {
    $path = sys_get_temp_dir() . '/intermix-batch-b-' . bin2hex(random_bytes(8)) . '.php';
    $builder = ContainerBuilder::create()
        ->setEnvironment('test')
        ->autowire(BatchBEnvironmentService::class, BatchBDefaultService::class)
        ->bindInterfaceForEnv('test', BatchBEnvironmentService::class, BatchBSelectedService::class)
        ->alias('environment-service', BatchBEnvironmentService::class)
        ->value('limit', 99)
        ->autowire('123', BatchBDefaultService::class)
        ->autowire(BatchBConsumer::class, BatchBConsumer::class, tags: ['batch-b-contextual'])
        ->autowire(BatchBReportConsumer::class, BatchBReportConsumer::class, arguments: ['enabled' => true], tags: ['batch-b-contextual'])
        ->alias('contextual-report', BatchBReportConsumer::class);
    $builder->when(BatchBConsumer::class)->needs('$limit')->giveValue(0);
    $builder->when(BatchBConsumer::class)->needs('$enabled')->giveValue(false);
    $builder->when(BatchBConsumer::class)->needs('$label')->giveValue(null);
    $builder->when(BatchBReportConsumer::class)->needs('$limit')->giveValue(100);
    $builder->when(BatchBReportConsumer::class)->needs('$enabled')->giveValue(false);
    $builder->when(BatchBReportConsumer::class)->needs('$label')->giveValue('report');
    $report = $builder->compile($path, strict: true);
    try {
        $sourceFree = ContainerBuilder::loadProductionArtifact($path, $report['graph'], 'test');
        foreach ([$builder->build(), $builder->production($path), $sourceFree] as $runtime) {
            $consumer = $runtime->get(BatchBConsumer::class);
            if (!$consumer instanceof BatchBConsumer) {
                throw new RuntimeException('Expected contextual consumer.');
            }
            $reportConsumer = testRequireInstance($runtime->get(BatchBReportConsumer::class), BatchBReportConsumer::class);
            $tagged = iterator_to_array($runtime->tagged('batch-b-contextual'));
            $fresh = $runtime->make(BatchBReportConsumer::class);
            expect($runtime->invoke([$reportConsumer, 'report']))->toBe([100, $reportConsumer->service])
                ->and($fresh->limit)->toBe(100)
                ->and($fresh->label)->toBe('report')
                ->and($reportConsumer->limit)->toBe(100)
                ->and($reportConsumer->enabled)->toBeTrue()
                ->and($reportConsumer->label)->toBe('report')
                ->and($reportConsumer->service)->toBe($consumer->service)
                ->and($runtime->get('contextual-report'))->toBe($reportConsumer)
                ->and($tagged)->toHaveCount(2)
                ->and($tagged[BatchBConsumer::class])->toBe($consumer)
                ->and($tagged[BatchBReportConsumer::class])->toBe($reportConsumer)
                ->and($consumer->limit)->toBe(0)
                ->and($consumer->enabled)->toBeFalse()
                ->and($consumer->label)->toBeNull()
                ->and($consumer->service)->toBeInstanceOf(BatchBSelectedService::class)
                ->and($consumer->service)->toBe($runtime->get('environment-service'))
                ->and($runtime->get('limit'))->toBe(99)
                ->and($runtime->get('123'))->toBeInstanceOf(BatchBDefaultService::class);
        }
    } finally {
        unlink($path);
        $directory = dirname($report['artifact']);
        unlink($report['artifact']);
        unlink($directory . '/manifest.json');
        rmdir($directory);
        rmdir($path . '.builds');
    }
});

interface BatchBPropertyEnvironmentService {}

final class BatchBPropertySelectedService implements BatchBPropertyEnvironmentService {}

class BatchBPropertyEnvironmentBase
{
    #[Inject(BatchBPropertyEnvironmentService::class)]
    public ?BatchBPropertyEnvironmentService $explicit = null;
}

final class BatchBPropertyEnvironmentConsumer extends BatchBPropertyEnvironmentBase
{
    #[Inject]
    public ?BatchBPropertyEnvironmentService $implicit = null;
}

test('discovers environment-only property dependencies for strict compiled and dynamic runtimes', function (): void {
    $path = sys_get_temp_dir() . '/intermix-batch-b-property-' . bin2hex(random_bytes(8)) . '.php';
    $builder = ContainerBuilder::create()
        ->setEnvironment('test')
        ->enablePropertyAttributes()
        ->bindInterfaceForEnv('test', BatchBPropertyEnvironmentService::class, BatchBPropertySelectedService::class)
        ->autowire(BatchBPropertyEnvironmentConsumer::class, BatchBPropertyEnvironmentConsumer::class);
    $report = $builder->compile($path, strict: true);
    try {
        expect($report['compiled'])->toContain(BatchBPropertyEnvironmentConsumer::class, BatchBPropertySelectedService::class);
        foreach ([$builder->build(), $builder->production($path)] as $runtime) {
            $consumer = testRequireInstance($runtime->get(BatchBPropertyEnvironmentConsumer::class), BatchBPropertyEnvironmentConsumer::class);
            expect($consumer->implicit)->toBeInstanceOf(BatchBPropertySelectedService::class)
                ->and($consumer->explicit)->toBeInstanceOf(BatchBPropertySelectedService::class);
        }
    } finally {
        unlink($path);
        $directory = dirname($report['artifact']);
        unlink($report['artifact']);
        unlink($directory . '/manifest.json');
        rmdir($directory);
        rmdir($path . '.builds');
    }
});

class BatchBRelativeRoot {}

final class BatchBRelativeAlternative {}

class BatchBRelativeBase extends BatchBRelativeRoot
{
    public function __construct(
        public parent $root,
        public parent|BatchBRelativeAlternative $choice,
    ) {}
}

final class BatchBRelativeConsumer extends BatchBRelativeBase {}

test('resolves inherited relative named and compound types against their declaring class', function (): void {
    $path = sys_get_temp_dir() . '/intermix-batch-b-relative-' . bin2hex(random_bytes(8)) . '.php';
    $builder = ContainerBuilder::create()
        ->autowire(BatchBRelativeRoot::class, BatchBRelativeRoot::class)
        ->autowire(BatchBRelativeConsumer::class, BatchBRelativeConsumer::class);
    $report = $builder->compile($path, strict: true);
    try {
        foreach ([$builder->build(), $builder->production($path)] as $runtime) {
            $consumer = testRequireInstance($runtime->get(BatchBRelativeConsumer::class), BatchBRelativeConsumer::class);
            $root = $runtime->get(BatchBRelativeRoot::class);
            expect($consumer->root)->toBe($root)
                ->and($consumer->choice)->toBe($root);
        }
    } finally {
        unlink($path);
        $directory = dirname($report['artifact']);
        unlink($report['artifact']);
        unlink($directory . '/manifest.json');
        rmdir($directory);
        rmdir($path . '.builds');
    }
});
