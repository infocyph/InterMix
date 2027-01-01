Upgrade to InterMix 12.0
========================

Optional Runwire and CacheLayer
-------------------------------

Applications using the Runwire bridge can update their application dependencies
to ``infocyph/runwire:^5.0`` and, for CacheLayer forwarding,
``infocyph/cachelayer:^4.3``. Runwire requires 64-bit PHP 8.4 or later in the
8.x series and ``ext-filter``. Applications using only the container can
upgrade InterMix independently. Definition caching continues to accept any
PSR-6 pool.

The packaged compatibility checks also exercise Runwire 4.0.1 without a
CacheLayer dependency and Runwire 4.2 with CacheLayer 4.2. For new deployments,
use the 5.0 and 4.3 targets above.

Bind the bridge to the host's ``RuntimeContext`` during worker setup. Pass the
active request and coroutine scope on entry and await child work before leaving
the boundary. Borrowed CacheLayer context is now available during that callback
even without a CacheLayer worker binding. The host remains responsible for
completing its requests and managing workers, event loops and coroutine scopes.
A child using a captured InterMix scope passes the same ``RequestContext`` as
its owner. When a host exposes its current task's cancellation token, pass it
as the optional ``taskCancellation`` argument to ``checkpoint()``.
See :doc:`integrations` for examples.

Compiled runtime and preload
----------------------------

Rebuild compiled runtime artifacts and preload files from each application's
frozen definitions using its target PHP version and InterMix 12.0. Both
production loaders check the InterMix major recorded in the artifact manifest.
They reject 11.x artifacts. The artifact ABI remains 3.
Keep compiled configuration within the supported metadata depth and pass
large or deeply nested application values as runtime input where appropriate.

Use ``compile(strict: true)`` for artifacts that can run without a fallback.
Graphs with runtime hooks or other fallback requirements now fail that check
before publication. Use the default hybrid mode and a matching fallback graph
for those applications. The compilation report includes ``fallback_reasons``.

Install dependencies and compile before activating the new release. Switch
the application, compiled artifacts and preload together and restart workers
to pick up the new code. Roll back by reactivating the complete previous
installation, including its matching artifacts and preload.

Definition and invocation contracts
-----------------------------------

``value()`` and contextual ``giveValue()`` snapshot array data when the recipe
is declared. Configure large execution-owned data as a scoped input. Input
lifetime remains scoped in every environment. A plain ``validate()`` call
reports singleton capture of scoped dependencies without running service
factories.

A named argument wins when the same fixed parameter is supplied positionally.
Variadic arguments retain named keys, and reference parameters can use
caller-owned array references in dynamic invocation. Deploy a fallback graph
when a compiled service depends on a constructor requiring reference binding.
See :doc:`di/definitions` and :doc:`di/invocation`.

The internal ``Repository::getContextualBindingShape()`` helper has moved to
``DefinitionGraph::contextualBindingShape()``. The shape now comes from the
frozen graph.

Definition cache
----------------

Explicit definition caching uses the ``imx12.`` key format, so equivalent 11.x
cache entries are cold after an upgrade. Retire the old keys through your
pool's retention policy. Warmup commits batches of up to 128 items and can
leave earlier batches committed if a later one fails. Use a new generation
when deployment wiring or factories change. See :doc:`di/cache`.

Downstream model binding
------------------------

Opt in with ``enableAutoBind()`` on the composition root. Public static
``fromBoundValue(mixed): static`` conversion remains available to downstream
consumers such as DBLayer. Keep the conversion implementation and its
persistence policy in the consuming application or package.

Debug trace context
-------------------

Trace context now keeps bounded scalar diagnostics. Objects and arrays appear
as type names, and credential-like fields are redacted. Formatters and
exporters should use scalar context values.

Fence and MacroMix
------------------

Fence includes in-progress constructions in the limit for each concrete class.
A concurrent attempt on the same slot receives ``LimitExceededException``.
With ``ENABLE_LOCK``, inherited MacroMix registries share the declaring
class's mutation lock and reject reentrant mutation. See :doc:`fence` and
:doc:`remix/macro-mix`.
