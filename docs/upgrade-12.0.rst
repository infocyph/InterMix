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
