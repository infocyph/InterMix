.. _benchmark:

=====================
Benchmarking InterMix
=====================

InterMix maintains component PhpBench suites plus release acceptance harnesses.

Component benchmarks
--------------------

Run the PHPForge quick benchmark profile:

.. code-block:: bash

   composer ic:bench:quick

The suites cover dynamic and compiled resolution, definition caching, request paths, structured scopes, runtime features, and Fence behavior.

Release regression
------------------

``benchmarks/ReleaseRegression.php`` compares the release candidate with the
published InterMix 11.3 revision on PHP 8.4, 8.5 and 8.6. Its paired-median
limits are 3% for sequential production lookups and 5% for isolated Fiber work.

Representative host acceptance
------------------------------

``benchmarks/HostAcceptance.php`` measures equivalent persistent-host work with
version-specific setup outside the measured loop. Dynamic mode runs at
concurrency 1, 8, 32 and 64. Strict source-free production and hybrid modes run
at concurrency 32 on PHP 8.4, 8.5 and 8.6. The trusted prevalidated mode also
runs at concurrency 32 on PHP 8.5. Provider acceptance exercises Runwire 5.0
and CacheLayer 4.3. Isolated package tests cover the older bridge combinations
listed in :doc:`upgrade-12.0`.

It records:

* successful RPS and RPM,
* completed/failed responses,
* actual end-to-end per-request p50/p95/p99 latency,
* batch scheduling p50/p95/p99 as a separate diagnostic,
* elapsed time and process CPU utilization,
* steady and peak RSS,
* PHP memory usage and memory growth,
* bounded latency samples spanning the complete measured interval,
* maximum in-flight requests.

The workload is closed-loop and has no external request queue, so it reports that queue model explicitly instead of publishing a fabricated queue-depth value.

The runner first compares 11.3 with itself and requires less than 2% median
absolute RPM variation across seven pairs. The release comparison then uses
seven alternating 30-second baseline/candidate pairs and two five-minute pairs
run in opposite orders. Both throughput gates retain the 2% regression ceiling.
Tail-latency and resource ceilings use the worst five-minute observations.
Only correct, completed responses count toward successful throughput.

A component microbenchmark is diagnostic evidence, not proof of application-level performance.

Benchmark process input and output
----------------------------------

The repository-only acceptance commands preload the chosen Composer autoloader
with PHP's ``auto_prepend_file`` setting. Measurement JSON is emitted on stdout;
redirect it to a local file using the shell. Comparison commands consume a
bounded JSON object on stdin rather than reading paths supplied through PHP CLI
options. The release comparison object contains ``baseline`` and ``current``
sample lists; host comparison also requires ``baseline-long`` and
``current-long``. A soak comparison receives a single result under ``soak``.
The hosted workflow constructs these objects from the original paired sample
files, without changing sample counts or regression thresholds.

.. code-block:: bash

   php -d "auto_prepend_file=$PWD/vendor/autoload.php" benchmarks/ReleaseRegression.php > result.json
   # comparison.json contains baseline and current sample lists
   php benchmarks/ReleaseRegression.php --compare --max-sequential=3 --max-fiber=5 < comparison.json
