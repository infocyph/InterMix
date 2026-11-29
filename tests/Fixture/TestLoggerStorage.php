<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Tests\Fixture;

/**
 * Stores logs in-memory for test verification.
 */
final class TestLoggerStorage
{
    /** @var list<string> */
    public static array $logs = [];

    public static function reset(): void
    {
        self::$logs = [];
    }
}
