.. _release-11-3:

=============================
InterMix 11.3 release notes
=============================

InterMix 11.3 strengthens compiler parity, execution ownership, deployment
artifact validation, and provider integration while retaining the immutable
builder/runtime model and compiled artifact ABI 3.

Compatibility and migration
---------------------------

The minimum PHP version remains 8.4. Core QA, static analysis, and host
acceptance cover PHP 8.4, 8.5 and 8.6. Native Swoole and OpenSwoole carrier
qualification runs on PHP 8.5; it does not certify those extensions on PHP 8.6.

The public constants of the Single, Multi and Limit Fence traits now have
native bool and int types. This is an intentional backward-incompatible change
in 11.3. Consumers that redeclare the constants must remove the redundant
declarations or match the trait's native type, visibility and value.
Subclass overrides must satisfy PHP's constant type rules.
Existing default values and runtime limit overrides are retained.

Example:

.. code-block:: php

   use Infocyph\InterMix\Fence\Limit;

   final class ReportCache
   {
       use Limit;

       public const bool FENCE_KEYED = true;
       public const int FENCE_LIMIT = 2;
   }

Prefer using the trait without redundant constant declarations. See :doc:`fence`.

Compiler and deployment
-----------------------

Named contextual values, including zero, false and null, preserve explicit
argument precedence. Contextual constructor resolution uses the concrete
consumer class in dynamic and compiled modes, including inherited constructors.
Named and compound relative PHP types retain their declaring-class semantics.
Unsupported dynamic bindings retain protected fallback requirements.

Preload generation discovers explicitly registered object-backed autowire
definitions and exportable factory recipe classes, including selected
environment implementations. It does not execute factories or recursively
traverse every dependency.

Compiler planning is consolidated internally without changing the public
runtime contract or artifact ABI. Artifact publication stages complete builds
and validates matching identities before activation. Concurrent publication
and corrupted-artifact rejection are covered by hosted regression tests.

Rebuild runtime artifacts and preload files for the new deployment, even when
the ABI is unchanged. Install the matching graph, environment, release and
digest metadata alongside the generated files. The compile digest is xxh128,
not SHA-256. Use the regular validated loader by default and trusted
prevalidated loading only with immutable deployment metadata.

See :doc:`di/registration`, :doc:`di/compiled-resolvers` and :doc:`di/preload`.

Execution ownership
-------------------

Dynamic and compiled scope handling protects sequential owners from unrelated
Fiber or native coroutine carriers, retains null seed presence and enforces
singleton capture guards. Captured scope contexts belong to their original
runtime and must be borrowed on a separate carrier. The host joins child
work before scope closure; borrowers do not close the owner's scope.

Caller-owned closure reflection metadata no longer retains those closures
through the shared reflection cache. Scope cleanup, shared construction and
carrier isolation remain covered by the runtime regressions and persistent
host acceptance.

See :doc:`di/scopes` and :doc:`process-state-11.0`.

Optional integrations
---------------------

The 11.3 qualification matrix targets Runwire 4.0.1, CacheLayer 4.2 and Opis
Closure 4.5. None is a mandatory runtime dependency for core DI. CacheLayer
remains an optional PSR-6 implementation; the Runwire bridge forwards the
host-owned contexts and releases only downstream bindings it acquired.

See :doc:`integrations` and :doc:`serializer`.

Release qualification
---------------------

The hosted gates include core QA and static analysis, comparisons with
InterMix 10.1.1 and 11.2.1, dynamic/production/hybrid host acceptance, persistent
soak, provider acceptance, package installation and documentation. The
native coroutine matrix is separate. See :doc:`benchmark` for measurement
and acceptance methodology.

Separate downstream applications should verify their own integration contracts
against the installed 11.3 package before deployment.
