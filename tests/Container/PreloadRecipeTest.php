<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;
use Infocyph\InterMix\Tests\Container\Fixtures\PreloadRecipeFixture;

require_once __DIR__ . '/Fixtures/PreloadRecipeFixture.php';

it('includes explicit autowire and factory class files in preload metadata', function (): void {
    $root = sys_get_temp_dir() . '/intermix-preload-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $classFile = __DIR__ . '/Fixtures/PreloadRecipeFixture.php';
    $artifact = $root . '/preload.php';
    $class = PreloadRecipeFixture::class;

    try {
        ContainerBuilder::create()
            ->autowire('service', $class)
            ->factory('factory', FactoryDefinition::construct($class))
            ->generatePreload($artifact);
        $source = file_get_contents($artifact);
        if (!is_string($source)) {
            throw new RuntimeException('Preload artifact could not be read.');
        }
        expect(substr_count($source, $classFile))->toBe(1);
    } finally {
        if (is_file($artifact)) {
            unlink($artifact);
        }
        rmdir($root);
    }
});
