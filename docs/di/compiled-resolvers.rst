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

Strict compilation rejects unsupported definitions.

Strict mode checks skipped definitions; it does not guarantee that every hook or
runtime option is native. Check the published manifest's fallback requirements
before choosing source-free loading.

Hybrid compilation records frozen fallback requirements explicitly. Runtime-only closures or opaque metadata are not silently serialized into generated PHP.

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

Production loading validates InterMix major/ABI, PHP major/minor, source digest, graph identity, environment identity, release identity, fallback metadata, artifact identity, and build identity before activation.

InterMix 11.3 retains ABI 3. Recompile deployment artifacts when upgrading to
obtain the compiler corrections, and update the associated deployment identities.
Loaders reject incompatible artifacts. The auto-binding option contributes to
the graph identity, so changing that policy also requires recompilation and
updated deployment metadata.

Publication
-----------

Generated output is staged as a complete versioned build and activated atomically. Publish complete build directories, then switch traffic. Treat generated PHP and metadata as trusted deployment artifacts.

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
