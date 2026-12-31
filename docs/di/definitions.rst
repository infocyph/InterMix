.. _di.definitions:

================
Definitions
================

ContainerBuilder uses explicit definition kinds.

Values
------

value() returns the supplied value exactly. A Closure, callable-looking array, class-name string, false, and null remain literal values. Literal arrays, including contextual ``giveValue()``
arrays, are copied at registration so changes through PHP references do not
change the recipe. Objects and closures retain their identity. Literal arrays
accept up to 100,000 elements across 1,024 levels and reject cyclic references.
Autowire argument and property arrays use the same element budget and a 64-level
depth limit. The compiler and artifact identity apply their own limits.

.. code-block:: php

   $builder
       ->value('name', 'InterMix')
       ->value('enabled', false)
       ->value('callback', static fn () => 'literal closure');

Autowired classes
-----------------

.. code-block:: php

   $builder->autowire(
       Logger::class,
       JsonLogger::class,
       arguments: ['channel' => 'api'],
       lifetime: LifetimeEnum::Singleton,
       tags: ['logging'],
       properties: ['enabled' => true],
   );

Factories
---------

Runtime closures and explicit FactoryDefinition recipes are separate factory forms:

.. code-block:: php

   $builder->factory(
       'token',
       static fn () => bin2hex(random_bytes(16)),
       lifetime: LifetimeEnum::Transient,
   );

Use FactoryDefinition for compilation-safe construction/static-factory recipes.

Aliases and inputs
------------------

.. code-block:: php

   $builder
       ->alias(Psr\Log\LoggerInterface::class, Logger::class)
       ->input(RequestContext::class);

input() declares a scoped value that the host supplies when entering a structured scope. Environment overrides may change its tags; its lifetime is always scoped.

Validation
----------

``validate()`` checks the mutable builder without finalizing it. It reports
invalid wiring, including aliases that lead to cycles and singleton dependencies
that can reach a scoped service or input. The default check inspects recipes
without running service factories. Use ``validate(strict: true)`` to throw when
the builder has issues. A successful runtime finalization freezes the graph and
prevents further changes to the builder.
