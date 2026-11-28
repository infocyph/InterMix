<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;

interface BatchBEnvironmentService {}
final class BatchBDefaultService implements BatchBEnvironmentService {}
final class BatchBSelectedService implements BatchBEnvironmentService {}

final readonly class BatchBConsumer
{
    public function __construct(
        public BatchBEnvironmentService $service,
        public int $limit,
        public bool $enabled,
        public ?string $label,
    ) {}
}

test('named contextual literals and environment aliases have dynamic and compiled parity', function (): void {
    $path = sys_get_temp_dir() . '/intermix-batch-b-' . bin2hex(random_bytes(8)) . '.php';
    $builder = ContainerBuilder::create()
        ->setEnvironment('test')
        ->autowire(BatchBEnvironmentService::class, BatchBDefaultService::class)
        ->bindInterfaceForEnv('test', BatchBEnvironmentService::class, BatchBSelectedService::class)
        ->alias('environment-service', BatchBEnvironmentService::class)
        ->value('limit', 99)
        ->autowire('123', BatchBDefaultService::class)
        ->autowire(BatchBConsumer::class, BatchBConsumer::class);
    $builder->when(BatchBConsumer::class)->needs('$limit')->giveValue(0);
    $builder->when(BatchBConsumer::class)->needs('$enabled')->giveValue(false);
    $builder->when(BatchBConsumer::class)->needs('$label')->giveValue(null);
    $report = $builder->compile($path, strict: true);
    try {
        foreach ([$builder->build(), $builder->production($path)] as $runtime) {
            $consumer = $runtime->get(BatchBConsumer::class);
            if (!$consumer instanceof BatchBConsumer) {
                throw new RuntimeException('Expected contextual consumer.');
            }
            expect($consumer->limit)->toBe(0)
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
