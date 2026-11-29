.. _di.debug-tracing:

================
Debug tracing
================

Tracing is configured before finalization:

.. code-block:: php

   use Infocyph\InterMix\DI\Support\TraceLevelEnum;

   $builder->enableDebugTracing(true, TraceLevelEnum::Verbose);
   $runtime = $builder->build();

Container exposes debug(id) for a focused resolution trace and tracer() for explicit diagnostic access.

Diagnostics are optional and should remain disabled on ordinary hot paths unless required by the host.

Persistent workers
------------------

An enabled tracer retains at most 4096 trace entries, 4096 distinct dependency
edges and 256 active spans. Once a collection is full, further additions are
dropped until it is cleared or, for active spans, a span completes. Existing
edge counts continue to accumulate. Call ``retentionStats()`` before exporting to
inspect retained and dropped counts without closing spans. The limits bound
record counts, not the size of individual caller-provided context payloads.
Do not put large object graphs or sensitive request values into trace context.

Call ``clear()`` at the end of a diagnostic session, or use a clearing exporter
(``toArray()``, ``toCli()`` or a successful ``getFormatted()`` call). Clearing also
invalidates outstanding span completion callbacks and resets the retention
counters. ``dependencyGraph(true)`` clears only graph edges and their drop count,
while still completing open spans as before. Normal disabled resolution paths
perform no trace buffering.
