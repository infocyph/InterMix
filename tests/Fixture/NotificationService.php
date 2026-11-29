<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

use Infocyph\InterMix\DI\Attribute\Inject;

final class NotificationService
{
    #[Inject(FileLogger::class)]
    public ?LoggerInterface $logger = null;

    /** @throws \LogicException */
    public function notify(string $message): void
    {
        if ($this->logger === null) {
            throw new \LogicException('Logger must be injected before notifying.');
        }
        $this->logger->log('Notification: '.$message);
    }
}
