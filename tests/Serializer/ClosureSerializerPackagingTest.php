<?php

declare(strict_types=1);

it('keeps Opis Closure serialization optional for production installs', function () {
    $contents = file_get_contents(dirname(__DIR__, 2) . '/composer.json');
    if ($contents === false) {
        throw new RuntimeException('Unable to read composer.json.');
    }
    $composer = json_decode($contents, true, flags: JSON_THROW_ON_ERROR);
    if (!is_array($composer) || !is_array($composer['require'] ?? null)
        || !is_array($composer['require-dev'] ?? null) || !is_array($composer['suggest'] ?? null)
    ) {
        throw new RuntimeException('Invalid Composer dependency metadata.');
    }

    expect($composer['require'])->not->toHaveKey('opis/closure')
        ->and($composer['require-dev'])->toHaveKey('opis/closure')
        ->and($composer['suggest'])->toHaveKey('opis/closure');
});
