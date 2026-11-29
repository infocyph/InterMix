<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

final class EmailService
{
    private bool $initialized = false;

    public function __construct()
    {
        // no direct constructor injection
    }

    /** @param array<array-key, mixed> $config */
    public function setConfig(array $config): void
    {
        // For testing method injection
        unset($config);
        $this->initialized = true;
    }

    /**
     * @throws \RuntimeException
     */
    public function send(string $to, string $subject, string $body): bool
    {
        if (! $this->initialized) {
            throw new \RuntimeException('EmailService not configured!');
        }
        // Keep fixture behavior simple while intentionally consuming inputs.
        return $to !== '' && $subject !== '' && $body !== '';
    }
}
