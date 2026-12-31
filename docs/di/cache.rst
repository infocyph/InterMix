.. _di.cache:

================================================
Definition caching
================================================

InterMix accepts a host-supplied PSR-6 pool. CacheLayer 4.3 is the optional
provider in the InterMix 12.0 test matrix.

Configuration
-------------

.. code-block:: php

   $builder
       ->definitionCache(
           $pool,
           namespace: 'application',
           generation: '2026-10-01',
           failOpen: true,
       )
       ->factory('settings', SettingsFactory::definition())
       ->cacheDefinition('settings');

Only explicitly eligible singleton factory definitions participate.

Warmup
------

.. code-block:: php

   $report = $builder->warmDefinitionCache();

The report contains hit, written, skipped and failed counts. Eligible entries
are read and committed in batches of up to 128. A valid cached null, false or
zero counts as a hit. Fail-open warmup reports failed provider batches and can
still resolve their definitions. Strict warmup surfaces provider failures,
including missing bulk items. Earlier batches may already have committed when
a later batch fails. The pool controls deferred writes and their atomicity.

Safety
------

Cache namespace and generation are explicit. Each selected environment has a distinct
key identity, including unset versus a literal ``default`` environment. The
explicit generation is the cross-builder invalidation boundary; local
configuration revisions do not alter it. Rotate generation when changing
deployment wiring, factories or cache policy. InterMix 12 starts with a cold
explicit definition cache under the ``imx12.`` key format. Retire older keys
through the provider's retention policy.

The pool should be trusted and reserved for appropriate immutable application
values. Definitions containing objects, references, excessive nesting or
more than 1 MiB in string keys and values can still resolve in process. They
bypass external persistence. A cached item must pass the same eligibility checks.
Cancellation from a provider stops resolution. In a PSR-11 ``get()`` call it is
available as the container exception's cause.

With CacheLayer 4.3 and Runwire 5.0, InterMix forwards the host's runtime,
request and coroutine context through :doc:`../integrations`.
