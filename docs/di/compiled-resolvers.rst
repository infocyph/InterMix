.. _di.compiled-resolvers:

================================================
Compiled runtimes
================================================

Compilation consumes the same finalized DefinitionGraph used by dynamic build().

.. code-block:: php

   $builder = ContainerBuilder::create('app')
       ->releaseIdentity('release-2026-10-01')
       ->autowire(Logger::class, JsonLogger::class)
       ->autowire(Service::class, Service::class);

   $report = $builder->compile(
       __DIR__ . '/var/intermix.php',
       strict: true,
   );

   $runtime = $builder->production(__DIR__ . '/var/intermix.php');

Strict and hybrid modes
-----------------------

Strict compilation rejects graphs that need a fallback before publishing an
artifact. Its exception names the affected definitions, methods, properties or
scope hooks. Use strict mode when deploying a source-free runtime.

For mixed graphs, use the default hybrid mode and load the artifact with its
frozen fallback graph. The compilation report's ``fallback_reasons`` lists
the requirements, including runtime islands in otherwise compiled services.
``skipped`` continues to list definitions handled entirely through fallback.
Runtime-only closures and opaque metadata stay in the runtime graph.

Declared scoped inputs
----------------------

Inputs are native compiled entries. Declaring an input does not require a dynamic
fallback or a release identity. Its consumers and aliases can also compile when
their remaining features are supported.

.. code-block:: php

   $builder = ContainerBuilder::create('app')
       ->input(ExecutionId::class);
   $report = $builder->compile($path, strict: true);

   // At bootstrap, source the expected graph from immutable deployment metadata.
   $runtime = ContainerBuilder::loadProductionArtifact($path, $deployment['intermix_graph']);
   $runtime->withinScope(
       'job',
       static fn ($active) => $active->get(ExecutionId::class),
       [ExecutionId::class => $executionId],
   );

Record the report's graph identity in deployment metadata during the build.
Input values belong to the active scope. Missing inputs, undeclared seeds and
resolution outside a scope fail closed. Nested scopes require their own seeds;
explicit scope-context attachments share their owner's seeds. Singleton
construction cannot capture a scoped input.

Runtime factories and unsupported lifecycle hooks retain their frozen fallback
and matching release identity requirements. Existing manifest validation also
applies to input-bearing artifacts.

Validation
----------

Production loading validates InterMix major/ABI, PHP major/minor, runtime
checksum, graph identity, environment identity, release identity, fallback
metadata and build identity before activation. Generated PHP is limited to
32 MiB. The manifest accepts at most 2 MiB and 16 levels of JSON nesting.
Graph identity traversal of recipes has a separate depth and node budget.

InterMix 12.0 uses ABI 3 and manifest major 12. Recompile artifacts and update
deployment identities when upgrading from 11.x. The auto-binding option
contributes to graph identity, so changing that policy also requires
recompilation and updated deployment metadata. See :doc:`../upgrade-12.0`
for activation and rollback.

Publication
-----------

Generated output is staged as a complete versioned build and activated atomically.
Keep the build root and active pointer under deployment ownership on the same
filesystem. Retain the prior complete build for rollback. Remove old build
directories only after their workers and any rollback window have ended.

Use xxh128 for graph and build identity and to detect accidental corruption.
When deployment artifacts cross a trust boundary, verify a SHA3-256 digest of
each file against authenticated release metadata before installing the build
into the trusted directory. Protect both the executable and manifest after
verification.

Prevalidated loading
--------------------

``productionPrevalidated(path, digest)`` loads against the configured builder's
frozen graph. Source-free deployments can use the lower-level loader:

.. code-block:: php

   use Infocyph\InterMix\DI\Build\StaticRuntimeGenerator;

   $runtime = new StaticRuntimeGenerator()->loadPrevalidated(
       $path,
       $deployment['intermix_digest'],
   );

The digest is the lowercase xxh128 value returned by ``compile()``. Validate the
artifact during deployment, then protect the artifact and expected digest as an
immutable pair. Prevalidated loading compares the expected digest with the
manifest and retains compatibility, build-identity and fallback checks; it
deliberately does not hash the runtime file again. Without a builder graph, this
path relies on the trusted deployment digest rather than independently comparing
an expected graph or environment. Use ``loadProductionArtifact()`` for normal
source-free loading with explicit graph and environment checks.
