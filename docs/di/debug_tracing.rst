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
inspect retained and dropped counts without closing spans. Trace labels are
limited to 512 bytes. Oversized dependency labels are dropped. Each event
retains at most 16 caller context fields with keys up to 64 bytes and strings
up to 192 bytes. Objects, arrays and resources are represented by their type.
Credential-like keys, including authorization, password and token, have their
values replaced with ``[redacted]``. Supply diagnostic labels and context that
are safe to display.

Call ``clear()`` at the end of a diagnostic session, or use a clearing exporter
(``toArray()``, ``toCli()`` or a successful ``getFormatted()`` call). Clearing also
invalidates outstanding span completion callbacks and resets the retention
counters. ``dependencyGraph(true)`` clears only graph edges and their drop count,
while still completing open spans as before. Normal disabled resolution paths
perform no trace buffering.
