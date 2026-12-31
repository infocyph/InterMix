================================================
Runwire and Cache Integration
================================================

InterMix runs with PHP and its PSR interfaces. Add Runwire for host context
propagation or a PSR-6 provider for definition caching.

Supported targets
-----------------

The integration targets are ``infocyph/runwire:^5.0`` and
``infocyph/cachelayer:^4.3``. The Runwire package requires 64-bit PHP 8.4 or
later in the 8.x series and ``ext-filter``. The core definition cache accepts
any PSR-6 pool. See :doc:`upgrade-12.0` for deployment and migration.

Runwire ownership
-----------------

The host owns the Runwire runtime, request, coroutine scope, worker/event-loop,
listener, signal and cancellation lifecycles. InterMix never creates or closes
those host-owned objects.

Declare the Runwire execution contexts as scoped inputs during bootstrap:

.. code-block:: php

    use Infocyph\InterMix\DI\ContainerBuilder;
    use Infocyph\InterMix\Integration\Runwire\RunwireIntegration;

    $builder = ContainerBuilder::create('application');
    RunwireIntegration::registerInputs($builder);

    $container = $builder->build();
    $integration = new RunwireIntegration(
        $container,
        ownsCacheLayerLifecycle: true,
    );

At worker bootstrap bind the host's existing ``RuntimeContext``:

.. code-block:: php

    $integration->bind($runtimeContext);

At request/task entry pass the host's existing ``RequestContext`` and optional
``CoroutineScope``:

.. code-block:: php

    $result = $integration->withinRequest(
        $requestContext,
        $coroutineScope,
        static fn($container) => $container->get(App\Handler::class),
    );

``withinRequest()`` owns only the InterMix logical DI scope. The exact Runwire
runtime/request/scope instances are seeded into their declared scoped inputs and
the DI frame is closed in ``finally``.

Child tasks
-----------

When the host spawns Runwire child work, wrap the child callback at the spawn
boundary:

.. code-block:: php

    $task = $scope->spawn(
        $integration->wrapChild(
            $requestContext,
            $scope,
            static fn($container) => $container->get(App\Job::class)->run(),
        ),
    );

The wrapper uses Runwire's inherited ``TaskLocal`` snapshot to attach the same
process-local InterMix ``ScopeContext``. A borrowed DI scope handle is attached
and detached only; InterMix never closes the owner's Runwire scope.

The host must await or join child work before completing the request boundary.

CacheLayer forwarding
---------------------

InterMix shares the same ``RuntimeContext``, ``RequestContext`` and
``CoroutineScope`` with CacheLayer for the duration of the callback, including
when CacheLayer has no worker binding. A matching outer CacheLayer context is
restored when the callback returns or throws. InterMix rejects a conflicting
active CacheLayer runtime.

Leave ``ownsCacheLayerLifecycle`` at its default of ``false`` to borrow context.
Set it to ``true`` on the single host-designated bridge that should acquire and
release a CacheLayer worker binding.

Definition caching
------------------

Definition caching is explicit and PSR-6 based. Provide a stable application
namespace, a release/generation identity, and opt in each persistable definition:

.. code-block:: php

    $runtime = ContainerBuilder::create('application')
        ->definitionCache(
            $psr6Pool,
            namespace: 'orders-api',
            generation: '2026.10.01',
        )
        ->factory('settings', static fn() => ['region' => 'ap-south'])
        ->cacheDefinition('settings')
        ->build();

Only scalar, ``null`` and recursively safe array values are persisted. Objects,
closures, resources, cyclic arrays, over-depth values and over-budget values are
not admitted. Cache keys are opaque and isolate the explicit namespace, generation, selected
environment (including unset versus a literal name), and service ID. Reuse the
same deployment generation across equivalent builders, and change it on release
or cache policy changes. Previously populated environment-agnostic entries will
miss after this fix and can be retired using provider retention policy.

Cache-provider lifecycle, invalidation, topology and transport configuration stay
with the supplied PSR-6 provider. InterMix does not create or infer a cache
backend.

Failure policy
--------------

Definition-cache failures are fail-open by default. Pass ``failOpen: false`` to
``definitionCache()`` when cache failures must surface.

Runwire context mismatches fail closed. Completed, canceled, deadline-expired
or differently bound requests, conflicting CacheLayer worker bindings, and
coroutine scopes supplied without ``RUNWIRE_COROUTINES`` capability are rejected.
An attached child must use the request that owns the captured DI scope, even
when two requests share a runtime. Check cancellation during work with
``checkpoint(scope, request)``. When the host has the current task's token,
pass it as ``taskCancellation:`` to check task-specific cancellation as well.
The host retains ownership of the task and its token.
A bridge configured with ``ownsCacheLayerLifecycle: true`` releases the downstream
worker binding only when it actually created that binding; an existing
compatible host-owned binding remains with its original owner.
