<?php

declare(strict_types=1);

use Infocyph\InterMix\DI\ContainerBuilder;
use Infocyph\InterMix\DI\Support\FactoryDefinition;

it('includes explicit autowire and factory class files in preload metadata', function (): void {
    $root = sys_get_temp_dir() . '/intermix-preload-' . bin2hex(random_bytes(8));
    mkdir($root, 0700);
    $classFile = $root . '/service.php';
    $artifact = $root . '/preload.php';
    $class = 'PreloadFixture' . bin2hex(random_bytes(8));

    try {
        file_put_contents($classFile, '<?php final class ' . $class . ' {}');
        require $classFile;
        if (!class_exists($class, false)) {
            throw new RuntimeException('Preload fixture class was not loaded.');
        }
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
        foreach ([$artifact, $classFile] as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        rmdir($root);
    }
});
