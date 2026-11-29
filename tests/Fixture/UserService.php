<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

/**
 * Example of constructor injection with an interface + scalar param.
 */
final class UserService
{
    private LoggerInterface $logger;
    private string $dbName;

    public function __construct(LoggerInterface $logger, string $dbName = 'test_db')
    {
        $this->logger = $logger;
        $this->dbName = $dbName;
    }

    /** @param array<array-key, mixed> $userData */
    public function createUser(array $userData): bool
    {
        $this->logger->log('Creating user in '.$this->dbName.' with '.count($userData).' field(s)');

        return true;
    }

    public function getDbName(): string
    {
        return $this->dbName;
    }
}
