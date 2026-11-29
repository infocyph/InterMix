<?php

declare(strict_types=1);

namespace Infocyph\InterMix\Benchmarks;

use RuntimeException;

/** Resolve local filesystem paths supplied by the trusted benchmark CLI operator. */
final class BenchmarkFiles
{
    /**
     * Resolve a readable regular file; stream wrappers are not accepted.
     * @throws \RuntimeException
     */
    public static function readable(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved === false || !is_file($resolved) || !is_readable($resolved)) {
            throw new RuntimeException("Benchmark input is not a readable local file: {$path}");
        }

        return $resolved;
    }

    /**
     * Write a result in an existing local directory without following an output symlink.
     * @throws \RuntimeException
     */
    public static function write(string $path, string $contents): void
    {
        $directory = realpath(dirname($path));
        $name = basename($path);
        if ($directory === false || !is_dir($directory) || $name === '' || $name === '.' || $name === '..') {
            throw new RuntimeException("Benchmark output has no valid local directory or filename: {$path}");
        }

        $resolved = $directory . DIRECTORY_SEPARATOR . $name;
        if (is_link($resolved) || (file_exists($resolved) && !is_file($resolved))) {
            throw new RuntimeException("Benchmark output is not a regular local file: {$path}");
        }
        if (file_put_contents($resolved, $contents, LOCK_EX) === false) {
            throw new RuntimeException("Unable to write benchmark output: {$path}");
        }
    }
}
