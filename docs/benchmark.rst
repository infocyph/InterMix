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

benchmarks/ReleaseRegression.php compares the immutable 10.1.1 and 11.2.1 baselines with the current candidate on PHP 8.4, 8.5 and 8.6. It remains a mandatory diagnostic signal for hot-path regressions.

Representative host acceptance
------------------------------

benchmarks/HostAcceptance.php measures equivalent persistent-host request/job work using version-specific setup outside the measured loop. Dynamic mode is measured across the full concurrency curve, while generated production and hybrid-fallback modes are measured at the representative c32 point on PHP 8.4, 8.5 and 8.6. Provider acceptance separately exercises the Runwire 4.0.1 and CacheLayer 4.2 host boundaries.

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

The release comparison uses seven alternating baseline/candidate process pairs plus two five-minute sustained baseline/candidate pairs run in opposite orders. Both throughput gates retain the 2% regression ceiling; the balanced long-run ordering reduces host-frequency and thermal drift without widening the budget. Tail-latency and resource ceilings use the worst observed five-minute baseline/candidate evidence. Response validation is mandatory; invalid or failed responses never count as successful throughput.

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
