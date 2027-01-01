.. _di.preload:

================================================
Class preload generation
================================================

ContainerBuilder can generate a preload file from finalized configuration metadata.

.. code-block:: php

   $builder = ContainerBuilder::create('app')
       ->autowire(Logger::class, JsonLogger::class)
       ->autowire(Service::class, Service::class);

   $builder->generatePreload(__DIR__ . '/preload.php');

Preload discovery includes explicitly registered class resources, autowire
classes (including selected environment implementations), and exportable factory
recipe classes. Files are deduplicated and use absolute deployment paths.
Discovery does not recursively traverse the whole dependency graph or execute
factories to discover returned objects.

Configure the generated file through PHP's ``opcache.preload`` setting at process
startup. The generated script includes the selected trusted class files. Start
the process with the matching deployment paths and its required autoload setup.
After a release switch, restart the workers with the preload for that release.

Preload generation finalizes the builder. Create a new builder if wiring must change afterward. Treat the generated preload file as a deployment artifact and regenerate it with the matching application release.
