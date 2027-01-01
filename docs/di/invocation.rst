.. _di.invocation:

================================================
Runtime invocation
================================================

Runtime invocation is explicit.

make()
------

make() constructs a fresh class instance and accepts positional or named constructor arguments.

.. code-block:: php

   $job = $runtime->make(Job::class, ['name' => 'nightly']);

invoke()
--------

invoke() executes a real PHP callable and resolves missing typed parameters through the runtime.

.. code-block:: php

   $handler = $runtime->make(Handler::class);

   $result = $runtime->invoke(
       [$handler, 'handle'],
       ['payload' => $payload],
   );

Functions, closures, invokable objects, and valid callable arrays are supported. Pass a PHP callable to select the function or method to run.

Supplied parameter values
-------------------------

Named arguments match the PHP parameter name directly, without a dollar sign:

.. code-block:: php

   $legend = $runtime->invoke(
       static fn (int $legend): int => $legend,
       ['legend' => 32],
   );
   // $legend === 32

Supplied arguments take precedence over automatic resolution. Key presence is
checked independently of the value, so zero, false and nullable null are supplied
values. Matching a name does not convert its value into an object; class conversion
requires the explicit auto-binding policy below. Without a supplied argument,
the container checks the concrete consumer's contextual bindings, compatible
registered values by parameter name and type, configured injection, and PHP
defaults or nullable fallback. Relative parameter types use the declaring class.
Compound types follow PHP reflection order and skip incompatible candidates.

A named argument takes precedence when the same parameter also has a positional
argument. Values left over after matching fixed parameters are passed to a
variadic parameter, keeping named keys and the order of positional values.
Unused entries are ignored when the callable has no variadic parameter. To pass
a PHP reference to a by-reference parameter, supply a referenced array element.
That argument goes directly to PHP without auto-binding. Constructor recipes
that require reference binding use dynamic resolution.

An artifact retains portable contextual and environment bindings for fresh
construction and explicit invocation. Opaque contextual values and factory
closures require the builder's runtime graph. Repeated eligible calls can reuse
bounded metadata plans internally.

Automatic parameter binding
---------------------------

Enable conversion explicitly when a class parameter should receive an object derived
from a supplied value, such as a model identifier:

.. code-block:: php

   use Infocyph\InterMix\DI\ContainerBuilder;

   final readonly class Logger
   {
       public function __construct(public int $id) {}

       public static function fromBoundValue(mixed $value): static
       {
           if (!is_int($value)) {
               throw new InvalidArgumentException('An integer logger ID is required.');
           }

           return new self($value);
       }
   }

   $builder = new ContainerBuilder();
   $builder->enableAutoBind()->value('logger', 32);
   $runtime = $builder->build();
   $logger = $runtime->invoke(static fn(Logger $logger): Logger => $logger);
   // $logger->id === 32

The same conversion applies to named and positional ``make()`` and ``invoke()``
arguments, registered parameter values, and declared scope inputs. The method must
be public, static, accept exactly one argument by value, and return an instance of
the declared parameter class. Compatible objects and nullable ``null`` values pass
through unchanged. Classes without this method retain ordinary injection behavior.
Union, intersection and variadic parameters retain ordinary type resolution.

Conversion errors propagate to the caller. InterMix does not choose a database,
perform implicit lookups, or translate exceptions into HTTP responses; the class
owns conversion and the host application owns error handling. No conversion result
is cached separately from the receiving service's declared lifetime.

For execution-owned values, declare ``input('logger')`` and supply the identifier
through ``withinScope()`` seeds. Services depending on that input must be scoped or
transient. Native compilation preserves the conversion contract without requiring
a fallback graph solely for auto-binding. Recompile artifacts for ABI 3.

PSR-11
------

Use get() for configured/resolvable services and has() for the PSR-11 resolvability check.
