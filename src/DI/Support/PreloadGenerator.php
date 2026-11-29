<?php

declare(strict_types=1);

namespace Infocyph\InterMix\DI\Support;

use Infocyph\InterMix\DI\Container;
use Infocyph\InterMix\DI\Internal\ContainerAccess;
use Infocyph\InterMix\Internal\AtomicFileWriter;
use Infocyph\InterMix\Internal\ReflectionResource;
use ReflectionException;

final class PreloadGenerator
{
    /**
     * Generate a preload file at the given path. The file lists known class files
     * discovered from current registration metadata. Entries are absolute and
     * deployment-path-specific; discovery does not traverse the whole graph.
     *
     * @throws ReflectionException
     * @throws \RuntimeException
     */
    public function generate(Container $container, string $filePath): void
    {
        $repo = ContainerAccess::repository($container);

        $classes = array_keys($repo->getClassResource());

        foreach ($repo->getFunctionReference() as $id => $def) {
            if ($def instanceof AutowireDefinition) {
                $classes[] = $repo->getEnvConcrete((string) $id) ?? $def->class;
            } elseif ($def instanceof FactoryDefinition) {
                $classes[] = $def->class;
            } elseif (is_string($def) && class_exists($def)) {
                $classes[] = $def;
            } elseif (is_array($def) && isset($def[0]) && is_string($def[0]) && class_exists($def[0])) {
                $classes[] = $def[0];
            }
        }

        $paths = [];
        foreach (array_unique($classes) as $fqcn) {
            $f = (ReflectionResource::getClassReflection($fqcn))->getFileName();
            if ($f !== false) {
                $paths[$f] = true;
            }
        }

        $list = var_export(array_keys($paths), true);
        $code = <<<PHP
            <?php

            declare(strict_types=1);

            foreach ($list as \$file) {
                require_once \$file;
            }
            PHP;

        AtomicFileWriter::write($filePath, $code);
    }
}
