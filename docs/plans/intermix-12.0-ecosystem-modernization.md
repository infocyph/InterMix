---
orphan: true
---

# InterMix 12.0 — ecosystem alignment, dependency-injection consolidation and release qualification

Status: implementation proceeds by phase toward **12.0.0**. The optional integration upgrade and compiler migration are in the candidate. Review and release gates remain tracked below.
Branch: `feature/intermix-12.0`, based on `main` at the published [11.3](https://github.com/infocyph/InterMix/releases/tag/11.3) commit `fece391ebdec4053589cf3c842142a5f02ed0e6b` (verified annotated tag resolves to same commit).
Authority for this review is the installed `vendor/infocyph/phpforge/resources/engineering-principles.md` (Git blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`) and its companion `AGENTS.md`, alongside 11.3 public contracts and released ecosystem APIs. Recheck the installed standard when implementing. Scope is **InterMix only**, before DBLayer modernization.

## Execution contract — read before every batch

1. **Complete one phase at a time.** Finish the applicable work and record reviewed decisions for the whole phase. Commit its implementation, tests, docs and tracker together. Record concrete blockers and continue with independent work.
2. **Keep source code as minimal as possible.** User explicitly authorizes consolidating/removing redundant classes, interfaces, traits, methods, wrappers and files. Audit every production source file and every practical call hop. Default to cohesive existing owner/private method; remove dead paths and redundant indirection, consolidate actual overlapping ownership, and justify every new public symbol/type/method/file. Do not merge unrelated classes just to lower count, flatten trust/lifecycle boundaries, force arbitrary line/file quotas, or remove qualifying features. Use PHPForge STRUCT-02 onward, CORE-01 and PERF-01/06/07; retain specialized paths only for real safety, interoperability or measured throughput. Aim for smaller source, fewer unnecessary types/methods/calls and a lower operational footprint than 11.3; any net increase requires a concrete capability, contract, security or measured performance justification.
3. Choose the smallest correct implementation; correctness, security, authorization, integrity and operational stability first; explicit public/protocol contracts next; sustained successful RPM within budgets; then lower total complexity and operating cost. Prefer native PHP, simple direct strict-typed code, bounded data structures, immutable configuration, no unnecessary reflection, allocations, wrappers, or runtime discovery. Never trade off correctness/security or proven representative throughput for raw file count or cosmetic optimization.
4. **No new Composer packages.** Update versions of existing optional/dev dependencies only as necessary. Core remains framework-agnostic and PSR-11 + PSR-6; Runwire, CacheLayer, ArrayKit and Opis must not become mandatory core installation dependencies. ArrayKit is not a current InterMix dependency; integrate at consumer/interop boundary only. No native C/Rust extension, no additional worker ownership, no HTTP/3 or unrelated runtime/database/framework reimplementation. PHP 8.4 minimum currently; qualify real PHP 8.4, 8.5 and 8.6, supported extensions separately. Do not silently assert PHP 9 or extension compatibility.
5. Use `xxh128` (or xxh3) for suitable non-cryptographic keys/identity; SHA3-256 for project-owned cryptographic digest and HMAC where appropriate. Never treat non-crypto digests as authentication, replace standards-mandated algorithms, weaken random/constant-time verification, or introduce ad hoc crypto. Signed closures and executable artifacts have explicit trust boundaries.
6. Before changes, inspect relevant source/callers/tests/docs and applicable PHPForge rules. Record rule ID + ruling, affected boundary, required evidence and status (EXEC-01/02/03). Inventory actual code and production feedback; don't assume a stale defect still exists. Apply all relevant 13-section/CORE/FLOW rules; no broad skip/suppression, detector weakening or scope/threshold trick to force green. Security findings go through private disclosure; public tracker carries sanitized status.
7. **GitHub Actions only** for test, analysis, QA, performance/smoke and qualification. Use existing PHPForge and repo workflows, Ubuntu latest, concurrency cancellation, avoid duplicate push + PR jobs. Keep required QA/analysis/security/standards/documentation and relevant focused behavioral integration active. Defer expensive full host/performance/soak, real extension and broader consumer qualification until relevant milestone or release-ready; targeted benchmarks for material hot-path changes still required. Don't claim release readiness from skipped, stale or pending checks.
8. Update task checkbox and per-phase/aggregate tracker in the same substantive implementation commit (mark implemented once source + tests/docs are complete; hosted verification remains pending until actual exact-head result). Record checks, run URL, SHA and evidence on next substantive commit or PR. A failed task is not verified; link remediation/reopen, no duplicate task or tracker-only churn. Resolve failed mandatory checks before advancing dependent work. Final gates recorded in PR after temporary plan removal, not fake commits.
9. Do not remove supported functionality or approved observable contracts to achieve small size. Public API/default removals allowed only with explicit maintainer-approved disposition, source/caller/dynamic reflection/generated usage evidence, replacement/migration, exact test/analysis and release-note coverage. Major release target permits intentional breaking decisions, not arbitrary changes; avoid indefinite compatibility-wrapper layers where removal is approved.
10. Keep the PR draft; no automatic merge, release/tag/publish, history rewrite or mutation of main/DBLayer/other repos. Separate 4.x/11.x maintenance from next-release work. Before publication close all blocking tasks, archive tracker and exact-head evidence, remove temporary plan and development-only tools. DBLayer begins after qualified InterMix release; downstream fixes are not in scope.

## Baseline and ecosystem alignment

| Project | Current published baseline / target | Role |
| --- | --- | --- |
| InterMix | [11.3](https://github.com/infocyph/InterMix/releases/tag/11.3) — `fece391ebdec4053589cf3c842142a5f02ed0e6b` | Frozen comparator; ABI 3, dynamic and compiled/hybrid DI, explicit structured scopes, PSR-6 and optional utilities. |
| Runwire | [5.0](https://github.com/infocyph/Runwire/releases/tag/5.0) — `4656d6263f4690e70301add8de3efe26b599ed37` | Manifest and existing consumer fixture target `^4.0.1`; local install resolves 4.2. Move the dev target to `^5.0` and exercise exact 5.0 in clean consumers on PHP 8.4, 8.5 and 8.6. Runwire 5.0 requires 64-bit PHP `^8.4` and `ext-filter`. |
| CacheLayer | [4.3](https://github.com/infocyph/CacheLayer/releases/tag/4.3) — `e4f284569180773b39d43280fe5d026cf8ae1ccc` | Manifest and existing consumer fixture target `^4.2`; local install resolves 4.3. Align the dev target to `^4.3`. Definition caching uses PSR-6. The optional bridge can share a borrowed runtime explicitly. |
| ArrayKit | [5.5](https://github.com/infocyph/ArrayKit/releases/tag/5.5) — `c2b714ac3e4ddaf2e8b3166a67662dbf603d996d` | Consumer interoperability with bounded lazy collections, compiled shape validation/strict DTO hydration and guarded paths; **no new InterMix dependency**. |
| DBLayer | [6.41.1](https://github.com/infocyph/DBLayer/releases/tag/6.41.1) | Downstream: current main dev uses InterMix ^11.3 and Runwire ^4.1.1; optional model auto-binding through enableAutoBind/fromBoundValue. Prepare replacement version/contract handoff for DBLayer's own next release. |
| Opis Closure | existing ^4.5 | Optional serializer backend, unchanged dependency role; secure explicit trust boundary. |

11.3 already corrected contextual named scalar binding (including inherited constructors), preload eligibility, bounded tracer retention, carrier isolation, artifact publication, Fence concrete-class registry and signed envelope limits. Do not redo working features. Retest [IMX-001–004 playground feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/intermix.md) against exact baseline and use real contract evidence; old checklist entries may be stale. Existing public docs: `README.md`, `docs/release-11.3.rst`, `docs/upgrade-11.0.rst`, `docs/integrations.rst`, `docs/di/`, `docs/fence.rst`, `docs/remix/`, `docs/serializer.rst`. No open PR or issue was present at initial planning, not proof of defect-free operation.

Current implementation shape (source tree inspection, not full code audit):
- **109 production src files, 769,905 raw Git blob bytes (~0.77 MB)**. DI: 90 files / 698,286 bytes; Integration: 1 / 12,306; Exceptions: 5 / 1,829; Fence: 4 / 10,789; Internal: 2 / 14,192; Remix: 4 / 20,077; Serializer: 2 / 7,683; functions.php: 1 / 4,743. These are source-only, not installed vendor/OPcache/RSS.
- Builder: ContainerBuilder, immutable finalized graph, explicit value/autowire/factory/alias/input, environment/contextual, lifetime, provider and tags. Public runtime: Container/ProductionContainer implementing small RuntimeContainerInterface and PSR-11, get/has, make/invoke, lazy tagged, structured scope/capture. Compiled generator supports strict and hybrid with narrow fallback.
- High-leverage review: large Repository, ContainerBuilder/Container/ProductionContainer, managers and invokers, Static*Planner/Renderer families, dynamic/compiled scope and fallback stores, reflection metadata, repeated lookup/validation/call hops. Source footprint must be measured before/after, not inferred from file count. P09 explicitly covers EVERY source group and new file; remove redundant types/methods rather than expanding to a more abstract framework.
- The tagged Runwire 4.2 and 5.0 source is identical for `RuntimeContext`, `RuntimeCapability`, `RequestContext`, `CancellationToken`, `CoroutineScope` and `TaskLocal`. Run the existing bridge tests with exact 5.0 before changing production code. The 4.0.1 floor predates changes to `CoroutineScope` and `RuntimeContext`, so any 4.x compatibility statement needs its own evidence.
- CacheLayer 4.3 exposes the optional fourth `RuntimeContext` argument to `RunwireIntegration::share()`. InterMix currently bypasses forwarding when CacheLayer's `runtime()` returns null. CacheLayer's accessor can return the current execution context's runtime or the worker binding. Test both sources for conflicts before using the explicit argument, and preserve active-boundary checks and release ownership.
- ABI 3 and the manifest's `intermix_major` field are separate loader checks. `StaticRuntimeArtifactMetadata` currently requires major 11. If the release is 12.0, align the generated and accepted major and test rebuild, rejection and rollback. Change the ABI only if the format or execution contract requires it.

## Intended architecture and design decisions

| Layer | Direction |
| --- | --- |
| Composition root / builder | Normalize, validate and freeze explicit wiring; no service locator in domain code, runtime mutation, unbounded discovery or re-registration. Use shared canonical metadata with build/compiler. |
| Dynamic and compiled runtime | Same semantic contract; minimal direct fast paths, reusable immutable metadata and precise fallback only when required. Compile before deployment; source-free runtime never silently rebuilds configuration graph. |
| Invocation | One parameter and callable resolution semantics, direct fast paths, strictly opt-in typed value conversion for DBLayer and consumer models; no implicit database access. Preserve tags, attributes, hooks, lifetimes and PSR-11. |
| Scoped execution | Explicit owner/borrower state, input seeding, caller/carrier isolation, bounded reservations and deterministic cleanup, host-owned task/loop/request lifecycles. |
| Optional ecosystem bridge | Resolve existing Runwire/CacheLayer capability once at appropriate trusted owner boundary; validate changing request/task/peer ownership and cancellation per entry. No dependency on ArrayKit, no dependency on DBLayer. |
| Cache/artifacts | Caller-owned PSR-6 pool, bounded eligible definitions and deterministic trusted artifact generation/publication, separate identity from authenticated trust. |
| Utility layer | Keep useful Fence, MacroMix, Remix, closure serializer and optional helpers; simplify overlapping helpers/types; no arbitrary utility growth. |

**Feature candidate discipline:** evaluate service composition / decoration using existing recipes, native PHP 8.4 lazy-object opt-in only if real consumer need and measurable benefit (current lazy-loading option defers binding resolution, not proxy objects), reusable invocation plans and richer bounded graph/fallback reports. Prefer existing constructs over new public methods/types; each candidate has evidence, implementation + tests or reviewed no-addition rationale; no promise of new capabilities based solely on competitor feature lists. Preserve all existing qualified features.

## Acceptance and verification

| Rule group | Evidence |
| --- | --- |
| EXEC, CORE, FLOW | Authorized scoped task, source/caller review, root-cause fixes, exact head and actual checks; pending/blocked items and limitations explicit. |
| PERF, MEM | Representative correct operations and successful RPM, bounded work/memory, no speculative caching/hops, A/A noise then matched A/B; report footprint and material changes. |
| COMPAT, TYPE, STRUCT | Strict modern PHP, PSR-11/6, named argument/type/public compatibility, source symbol/file/call-depth audit, simple cohesive ownership and new type justification; verified contract ledger. |
| REQUEST, DATA | Explicit composition, bounded lazy scope and cache work, retry/warmup strictness; no domain DB persistence or dependency on other frameworks. |
| SEC, OBS | Trusted builder/artifacts and serialization, correct crypto, sanitized bounded diagnostics, scope/tenant separation and adversarial/fault tests. |
| CONFIG, OPS | Current dependency floor, optional extensions/packages not required, deterministic compilation/loading/preload, real host isolation, immutable release, rollback. |

Automate source and performance measurements through the existing GitHub Actions workflows and benchmarks. Use the immutable 11.3 SHA for the next-release performance and source inventory baselines. Sum tracked `src/` blob bytes for both revisions to match the 769,905-byte baseline. The current inventory step uses `du -sb`, which includes directory size. Use the same symbol and method counting rules on both revisions and measure package size, generated artifacts, OPcache and RSS independently.

Measure representative workloads with matched runner, PHP build, dependencies, extensions, OPcache/JIT/INI, concurrency, warmup, duration, graph and output semantics. Compare uninstrumented no-dev core, optional integration versions, cold and warm execution, and manual controls in their respective workloads. Freeze workload-specific budgets before A/B and use repeated balanced same-runner pairs (aim for at least five valid pairs). For critical lanes with the default 2% median sustained RPM regression budget, use A/A to show the protocol can resolve a 2% change. Keep noisy results inconclusive and rerun on a calibrated runner. Record sampled duration, RSS and throughput as metrics and use stable workload settings for matching. Require valid results, bounded resources and adherence to error, timeout and latency budgets. Report validated successful RPS × 60 for host RPM, valid ops/sec for component paths, p50/p95/p99, CPU/RSS/OPcache, memory retention, queue/worker utilization, cold start, package and generated footprint.

Qualify PHP >=8.4 actual supported 8.x versions, PHP 8.4/8.5/8.6 core, 64-bit where required by Runwire, optional dependencies absent and present, actual Swoole/OpenSwoole on PHP 8.5 until evidence supports newer, representative dynamic/strict compiled/source-free/hybrid/prevalidated and real Runwire 5.0 + CacheLayer 4.3 + ArrayKit 5.5 packaged consumers. Target future DBLayer binding fixtures and explicitly report version/behavior incompatibilities. Keep dependencies optional, no exception swallow or skip to hide failures.

## Master tracker

Total **115 unique tasks**, 13 phases. The candidate has 105 items implemented, including all P00 through P10 items. Hosted verification and the remaining 10 items are tracked independently. Checked = implemented (verification independently pending until actual hosted pass). Track status with evidence `ID | pending/active/implemented/verified/blocked/approved-disposition | changed paths/decision | PHPForge rulings | workflow URL + checked SHA | limitations`. Phase gate cannot hide pending implementation or stale verification. Approved rejection of speculative candidate is a reviewed scope disposition, not shipped capability. Update aggregate and phase counts with each substantive commit; archive closed tracker in PR before plan removal.

| Phase | Scope | Implemented | Verified | Total | Status |
| --- | --- | ---: | ---: | ---: | --- |
| P00 | Baseline and delivery governance | 8 | 8 | 8 | Verified |
| P01 | Ecosystem alignment and integration dependency floor | 8 | 0 | 8 | Hosted verification pending |
| P02 | Immutable graph, builder and lifetime design | 9 | 9 | 9 | Verified |
| P03 | Invocation, autowiring, attributes and DBLayer readiness | 9 | 9 | 9 | Verified |
| P04 | Compiled graph parity and production hot path | 11 | 0 | 11 | Hosted verification pending |
| P05 | Structured scopes and Runwire 5 runtime bridge | 10 | 10 | 10 | Verified |
| P06 | PSR-6 definition caching and CacheLayer 4.3 | 8 | 8 | 8 | Verified |
| P07 | Generated artifacts, deployment integrity and preload | 8 | 8 | 8 | Verified |
| P08 | Fence, Remix, MacroMix, serialization and helpers | 8 | 8 | 8 | Verified |
| P09 | Whole-source consolidation and measurable structural reduction | 10 | 10 | 10 | Verified |
| P10 | Security, correctness and resource efficiency | 8 | 8 | 8 | Verified |
| P11 | Performance profiling, A/A–A/B and integration qualification | 5 | 0 | 10 | Exact candidate qualification pending |
| P12 | Docs, migration, downstream handoff and release | 3 | 0 | 8 | Hosted verification pending |
| **Total** | | **105** | **78** | **115** | **In progress** |

Start with the baseline and applicable rules in P00-01/P00-04, then take the Runwire dependency slice in P01-01/P01-03 and the affected P01-06 consumer checks. Existing-behavior bridge checks can run against the current DI contract. Graph and invocation changes follow P02, with deeper scope changes in P05 after their lifecycle contracts are established. Apply P09 consolidation and P10 security checks in the owning phase. P11 and P12 close performance, host, package and release evidence on the final revision.

## Detailed task checklist

### P00 — Baseline and delivery governance

Freeze 11.3, upstream published targets and scope before source changes.

- [x] **P00-01 — Baseline and inventory.** Record immutable comparator tag/SHA, production 109 files / 769,905 bytes (Git tree baseline; remeasure LOC, symbols, public methods, source/package bytes and OPcache in CI); build exact public API and capability inventory including undocumented/internal classes versus supported symbols.
- [x] **P00-02 — Map consumer contracts.** Read actual downstream uses of InterMix in DBLayer, Foundation, Infbyte/playground and other relevant existing consumers; enumerate APIs, named args, exception behavior, lifecycle and deployment contracts. No edits to those repositories. Preserve their needed capabilities or provide approved migration.
- [x] **P00-03 — Reconcile production feedback.** Trace IMX-001 contextual scalars, IMX-002 recipe artifact/digest/env/preload, IMX-003 same-carrier attach misuse and IMX-004 runtime readiness from infbyte-app-experiment/feedbacks/intermix.md against 11.3 code/tests. Reproduce outstanding valid gaps in hosted fixtures; close only proven resolved, do not reimplement 11.3 work or weaken valid ownership guards.
- [x] **P00-04 — Map engineering principles.** Cite PHPForge EXEC and 13 rule families per relevant boundary; create source audit inventory and evidence ledger with exact file ownership, rule IDs, severity, acceptance, blockers. Distinguish findings from review thresholds; no blanket rewrites or ruleset bypass.
- [x] **P00-05 — Modernize hosted QA workflow entry.** Keep PHPForge security-standards, tests, analysis/taint, arch, documentation, focused artifact publication and core integration required. Use ubuntu-latest, PR + manual where appropriate, prevent duplicate feature push + PR, concurrency cancel; ensure actual triggered head SHA, no skip-based false-green.
- [x] **P00-06 — Rebase benchmark and release workflow.** Existing release-regression job compares 10.1.1/11.2.1 and host acceptance compares 10.1.1. Preserve historical results, switch next-release qualification comparator to immutable 11.3; make expensive host/benchmark/soak and native extension qualification opt-in milestone/release jobs. Keep required QA/analysis on every task.
- [x] **P00-07 — Freeze acceptance protocol.** Define dynamic, strict compiled, source-free, trusted-prevalidated and hybrid equivalent workloads, baseline/current operation sets, supported PHP and extensions, exact valid output and per-lane budgets. Run targeted Actions A/A calibration before material optimizations; final A/A then A/B later.
- [x] **P00-08 — Version and dependency decision.** Review candidate 12.0 against actual public and artifact compatibility impact. Record the Runwire 5 development target, verified consumer compatibility, any deliberate API removals or additions, and the proposed PHP constraint. Keep 12.0 provisional pending that decision.

#### Consumer contract ledger

| Consumer revision and owner | InterMix contract and evidence |
| --- | --- |
| DBLayer `6004f89`, `tests/Integration/TableRepositoryBindingIntegrationTest.php` and `src/Repository/TableRepository.php` | `enableAutoBind()`, `input('user')`, named `lifetime:` and `strict:`, scoped construction and invocation with named or positional identifiers. Preserve zero, null and existing object identity, and propagate `RecordNotFoundException`. Dynamic, compiled and prevalidated SQLite consumers exercise the inherited converter. |
| Foundation `250456f4`, `src/Runtime/GeneratedRuntimeCompiler.php`, `src/Runtime/ExecutionScope.php` and `src/Container/FoundationGraph.php` | Calls `validate(strict: true)` and `compile(strict: true)`. Its exception translator requires the exact `Strict static compilation rejected unsupported definitions:` prefix. Keep `compiled`, `skipped` and `digest`; the additive fallback reasons follow the existing exception prefix. Runwire and Webrick supply carrier ownership. The owner cleans up `RuntimeExecutionState`; borrowers attach with `withinScopeContext()` and leave disposal with the owner. |
| Infbyte `fea90e2`, `bootstrap/app.php`; playground `94e5da553227ed4ce42196a92289e9772e60b71d`, `qa/workloads/ecosystem-utility-contracts.php` | Infbyte enters through `Foundation::web()`. The separate playground checks named `tags:`, contextual class/reference/value selection including zero, `compile(strict: true)`, `build()`, `production()`, and lazy and unknown tags. Omitted or empty contextual selectors raise `ContainerException`. The contextual parity fixtures cover the library path. |
| Webrick `ac194c6a`, `src/Router/Build/ReleaseCompiler.php`, `ReleaseArtifactLoader.php`, dispatch and Runwire scope bridge | Coordinates the DI artifact with the route artifact and validates expected digests before `production()`. Preserves named request and positional middleware arguments through `invoke()`, and host-owned `withinScope()` entries. Uses `MacroMix` and optional closure serialization. Rebuild and activate both artifacts for a major migration. |

#### Source boundaries and verification

| Source owner | PHPForge rulings and required evidence |
| --- | --- |
| `src/DI/ContainerBuilder.php`, `Build/`, `Support/` | CORE-01 smallest correct change, STRUCT-02/08 cohesive ownership, CONFIG-04 immutable build. Verify deterministic graph, explicit fallback, activation order and existing API through P02/P04/P07. |
| `src/DI/{Container,ProductionContainer,RuntimeContainerInterface}.php`, `Resolver/`, `Invoker/`, `Attribute/`, `Managers/` | COMPAT-02 named arguments, TYPE-01 typed boundaries, REQUEST-01/02 bounded deferred work, PERF-01/07 matched reference workloads. Verify PSR-11 errors, deferred invocation and direct/compiled parity through P02/P03/P04/P11. |
| `src/DI/Internal/`, `src/Integration/Runwire/`, `src/Exceptions/` | MEM-09 retention, OPS-02/04/05 carrier and worker ownership, DATA-04 borrowed resources. Verify cleanup, cancellation, concurrent lookup and optional host fixtures through P05/P10/P11. |
| Definition caching in `Resolver/Concerns/` and `Support/`, tracing in `Support/DebugTracer.php` | DATA-06/07 provider-neutral PSR-6, OBS-02/03 bounded diagnostics, TYPE-01 validated value shapes. Verify generation isolation, cache faults and retained trace size through P06/P10. |
| `src/{Fence,Remix,Serializer,Internal}/` and `src/functions.php` | SEC-01/08 executable payload trust, MEM-09 lifetime bounds, COMPAT-02 public contracts. Verify optional Opis, bounded utilities, cleanup and package content through P07/P08/P09. |
| `composer.json`, `.github/workflows/`, `benchmarks/` and the plan | EXEC-01/02/03 evidence by revision, FLOW-01/02/04 active gates, CONFIG-02 optional packages, PERF-03/07 calibrated acceptance. Verify package isolation, exact-head jobs and sustained budgets through P01/P11/P12. |

The strict-compilation exception prefix was a compatibility finding. The remaining source counts and complexity review thresholds guide the audits. Sustained comparisons and the publication decision remain open in P11/P12.

### P01 — Ecosystem alignment and integration dependency floor

Runwire 5.0 + CacheLayer 4.3 + ArrayKit 5.5, while independent core remains PSR-11/PSR-6.

- [x] **P01-01 — Upgrade optional development integrations.** Change Runwire from `^4.0.1` to `^5.0` in `require-dev`, align the planned CacheLayer constraint from `^4.2` to `^4.3`, and refresh Composer suggestions, README, integration docs and hosted consumer inputs. Resolve the allowed ranges and exercise an exact Runwire 5.0 install on PHP 8.4/8.5/8.6. Record resolved versions and source references. Preserve the independent core install.
- [x] **P01-02 — PHP support compatibility.** Review >=8.4 vs ecosystem ^8.4, propose supported 8.x floor explicitly (do not assert PHP 9 or unsupported extensions). Test lowest 8.4 plus 8.5/8.6; native Swoole/OpenSwoole on PHP 8.5 unless verified compatible on newer PHP. Check deprecations, extension absent, no Composer platform spoof.
- [x] **P01-03 — Verify Runwire 5 compatibility.** Run the existing `RunwireBridgeIntegrationTest` and `RunwireScopeIntegrationTest` with exact 5.0 before editing the bridge. Exercise host-owned request/task contexts, TaskLocal inheritance and restoration, cancellation/deadline, standalone capability handling and cleanup. Use a focused source change only for a reproduced gap. Evaluate 4.0.1 and 4.2 separately before changing or claiming optional 4.x consumer support.
- [x] **P01-04 — Audit CacheLayer 4.3 API delta.** Trace PSR-6 adapters, bound and borrowed Runwire context, memoizer and cache policy changes. 4.3 share() accepts an explicit optional RuntimeContext; prefer explicit borrowed forwarding where appropriate, no extra mandatory global lifecycle. Confirm actual context and failure semantics with packaged tests.
- [x] **P01-05 — ArrayKit 5.5 boundary.** InterMix does not depend on ArrayKit. Audit interoperability with bounded lazy collections, ArrayShape/strict hydration/dot-path guarded APIs at consumer input boundaries; do not adopt ArrayKit as a dependency, duplicate its API or implicitly materialize lazy sources. Add combined consumer fixtures only where relevant.
- [x] **P01-06 — Optional integration packaging.** Inspect a Composer archive from the candidate and install the extracted package in isolated no-dev consumers. Run dynamic and compiled core behavior without Runwire, CacheLayer, ArrayKit or Opis. Exercise Runwire-only bridge behavior, CacheLayer-only PSR-6, the joint exact 5.0/4.3 bridge, ArrayKit 5.5 consumer input and optional Opis serialization. Check resolved versions and invoke each selected integration through its normal entry point. Cover missing-package behavior where an optional feature is selected.
- [x] **P01-07 — DBLayer handoff contract.** Review current DBLayer composer and Model fromBoundValue integration; preserve opt-in auto-binding and consumer error/name semantics. Prepare exact migration note for DBLayer's future dev constraints and Runwire 5. Do not update DBLayer yet; isolate package fixture using published version with InterMix candidate.
- [x] **P01-08 — Integration version and compatibility ledger.** Document supported versions, exact API/behavior diffs, transitional/unsupported combinations and migration. Ensure recommended matrix is 5.0/4.3/5.5, not silent reintroduction of removed paths or permanent dual wrappers.

### P02 — Immutable graph, builder and lifetime design

Audit ContainerBuilder, Container, ConfigurationContainer, DefinitionGraph, Repository, managers and Support definitions.

- [x] **P02-01 — Inventory builder/runtime split.** Confirm builder owns mutations, finalized graph owns immutable wiring, runtime contract contains execution only. Remove redundant forwarding/internal configuration shells where no real boundary, preserve supported public APIs/PSR-11 and isolated builder reuse.
- [x] **P02-02 — Unify definition normalization.** One canonical representation of value, autowire, factory, alias and input; retain literal callable/string values, explicit factory semantics, false/null/zero, numeric-string service IDs and lifetime metadata. Validate once at graph boundary; dynamic and compiled consume same facts.
- [x] **P02-03 — Canonical service ID and graph validation.** Validate ID/tag/context/env key shape, aliases and cycles deterministically, unresolved dependencies and contradictory lifetimes; produce bounded stable diagnostics. Verify PSR-11 has/get/not-found semantics and exception taxonomy.
- [x] **P02-04 — Graph and build budgets.** Propose explicit capacity, depth, metadata/node and validation-work limits with sensible defaults; reuse existing bounds; reject oversized or cyclic configuration deterministically, avoid repeated unbounded recursive traversals in compile/preload/graph export.
- [x] **P02-05 — Environment and contextual selection.** Resolve concrete environment and named/type contextual bindings at finalization; maintain inherited declaring-class relative types and concrete consumer context, precedence and immutable snapshots. Confirm IMX-001 zero/false/null and fallback parity.
- [x] **P02-06 — Provider, tag and pipeline contracts.** Validate deterministic provider registration/order, duplicate behavior, lazy tag resolution and tagged pipeline; expose meaningful graph diagnostics and explicit selection, no service locator injection or eager realization of unrelated entries.
- [x] **P02-07 — Explicit service composition and lazy lookup.** Assess actual consumer needs for service decoration, keyed/named tag selection, deferral and provider/factory wiring. Prefer existing alias/FactoryDefinition/service-reference composition and lazy tagged iteration; implement a small explicit capability only if an evidenced gap cannot be addressed coherently. Record rejected redundant APIs so feature richness does not inflate surface.
- [x] **P02-08 — Lifetime and captive-dependency guard.** Enforce singleton/scoped/transient/input and alias semantics across nested resolution and deferred/hook/factory dependencies. Reject singleton capture of scoped/input across aliases/factories, dynamic or compiled; do not alter legitimate scoped reuse.
- [x] **P02-09 — Bounded fresh construction and graph diagnostics.** Offer/strengthen side-effect-free graph validation, explicit planned fallback reasons, invalid edge/cycle paths, stable graph identity. Never execute user factories merely to inspect metadata unless explicitly requested, and scope validation cost.

#### P02 implementation evidence

| Tasks | Decision and evidence | PHPForge rulings |
| --- | --- | --- |
| P02-01/02/05 | Builder freezes explicit recipes and selected environment/contextual metadata into `DefinitionGraph`. Literal and contextual values share bounded array snapshotting with autowire metadata. Object and closure identity is intentional. Kept the configuration adapter for the legacy fixtures and isolated builder creation. | COMPAT-01, STRUCT-02, DATA-01 |
| P02-03/04/08/09 | `validate()` and finalization share graph and lifetime checks. Shared alias paths are resolved once. Dependency pruning and captive checks visit reverse edges at most once per pass. Active environment overrides must preserve scoped inputs. Reused existing array and artifact limits, with a separate 1,024-level limit for dynamic literal arrays and no blanket graph-size cap. Tests exercise numeric-string IDs, terminal nulls, cycles, missing targets, validation without freezing, scoped inputs and captive rejection. | TYPE-01, PERF-01, DATA-02, OBS-01 |
| P02-06/07 | Retained provider registration order, explicit duplicate handling and scope-bound lazy tags/pipelines. Consumer composition fits existing explicit factories, alias and service-reference recipes. No decoration API or lazy-object registry added. | STRUCT-01, REQUEST-01, COMPAT-01 |

PHP 8.5.4 local diagnostic, five alternating paired builds of a 4,000-alias chain with validated terminal lookups. P00 median 717.0 ms, P02 median 6.7 ms. This measures graph setup and one lookup in PHP CLI. The sustained release gates remain in P11.

P00 and P02 passed the draft PR workflows on `96036056fcbc301dade438d3fb185abc1d21a39f` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52927886039), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52927886009), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52927885542) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52927880192).

### P03 — Invocation, autowiring, attributes and DBLayer readiness

Audit ClassResolver, ParameterResolver, PropertyResolver, Invoker, ReflectionResource, Attribute registry and auto-binding.

- [x] **P03-01 — Unify parameter precedence.** One semantic specification for positional/named/variadic/default/nullable bindings, explicit values vs contextual vs registered services, duplicate/extra argument handling and by-reference policy; verify method/constructor/callable parity including zero,false,null.
- [x] **P03-02 — Compound and relative types.** Resolve union/intersection/DNF, enums, self/parent/static, inherited constructors and ambiguous candidate errors consistently; preserve PHP type validation and named-argument compatibility; test valid and invalid construction.
- [x] **P03-03 — Auto-binding contract for DBLayer.** Optimize and harden explicit enableAutoBind() and public static fromBoundValue(mixed): static conversion; check declared return/target compatibility, no implicit conversion for untrusted values, correct null/false/zero and thrown errors. Test DBLayer model-binding-shaped fixture in make/invoke and source-free compiled modes; no persistence or ORM logic in InterMix.
- [x] **P03-04 — Canonical callable resolution.** Reduce overlapping GenericCall/InjectedCall/CompiledCall/InvocationManager dispatch where equivalent; retain actual callable forms (closure, function, method, static, invokable), visibility and reference rules, safe signature identity; no closure retention or user-specific global plans.
- [x] **P03-05 — Property and method injection semantics.** Unify declared Inject and explicit custom attribute resolver behavior, inherited property/method, visibility, readonly/initialization, optional method/property settings. Enforce strict compilation eligibility; reject unsupported shapes precisely without bypass or implicit magic.
- [x] **P03-06 — Lifecycle hooks and fresh invocation.** Preserve onResolving/onResolved/onScopeLeave exact once and correct order, failure propagation and no partially cached failed singleton. Optimize direct fresh class construction/invoke without lifetime cache reuse or extra reflective work.
- [x] **P03-07 — Bounded reflection and callable caches.** Audit ReflectionResource retention and cache limits, canonical semantic identities, memory churn, clear/resize behavior. Do not retain closures, instances or caller secrets; avoid redundant reflection and argument arrays; cache only immutable class/function metadata when worthwhile.
- [x] **P03-08 — Reusable invocation plan candidate.** Evaluate prevalidated reusable plans for genuinely repeated stable constructor/method signatures using existing compiled plans/direct calls (avoid a new abstraction by default). Implement only demonstrated benefit and bounded lifetime; document explicit supported dynamic fallback.
- [x] **P03-09 — Contract parity matrix.** Data-driven tests of public PSR-11/get/has/make/invoke/tagged/auto-binding, attribute hooks and errors across dynamic, strict source-free, hybrid and prevalidated loaders; compare exact outputs, object identity, dispatch count and exception behavior.

#### P03 implementation evidence

| Tasks | Decision and evidence | PHPForge rulings |
| --- | --- | --- |
| P03-01/02/03 | Shared fixed-argument normalization preserves explicit zero, false, null, caller references and positional/named variadics. Native build plans flag reference binding and unmatched variadic arguments for runtime resolution. Compound resolution checks compatibility before selecting later candidates and uses the declaring class for relative types. Existing DBLayer-shaped conversion fixtures retain the opted-in policy. | COMPAT-01, TYPE-01, DATA-01 |
| P03-04/05/06 | Public invocation dispatches through the existing resolver directly. Inherited method bindings use the concrete receiver. Source-free invocation restores portable contextual and selected environment mappings, including explicit attribute resolver registrations. Opaque contextual recipes require a runtime graph. Removed the compiler's environment discovery class. Existing attribute, hook, generated extension-point and failed singleton tests cover invocation semantics. | STRUCT-02, CONFIG-04, REQUEST-01 |
| P03-07/08/09 | Named function and method reflection cache keys normalize case. Closures bypass shared reflection caches, method caches retain signature metadata, and existing bounded production invocation plans apply only to supported signatures. Retained the generated construction extension points and dynamic fresh invocation for explicit runtime arguments. Added dynamic, builder-backed and source-free coverage for inherited contextual calls, fresh construction, compound service selection and mixed variadic/reference semantics. | PERF-03, MEM-02, COMPAT-01 |

PHP 8.5.4 diagnostic with CLI OPcache and JIT disabled, five alternating pairs of 500,000 validated zero-argument object method invocations after warmup. P02 median 199.6 ms, P03 median 157.7 ms. P11 owns sustained host acceptance.

P03 passed the draft PR workflows on `3a9aeaa343bed121d9f82fbf3089abbfdab31955` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52929212192), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52929211882), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52929211621) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52929203544). The PHP 8.6 Fiber benchmark passed an unchanged-revision rerun after the first attempt exceeded its budget.

### P04 — Compiled graph parity and production hot path

Audit Static*Planner/Renderer, CompiledResolverGenerator, AutomaticClassCompiler, ProductionContainer and fallback islands.

- [x] **P04-01 — Review compiler type and call-hop budget.** Map every Static planner/renderer and duplicated internal production path to responsibility, caller, input/output and tested feature. Consolidate trivially forwarding or overlapping helpers into cohesive owner; preserve concrete code-generation, trust and lifecycle boundaries.
- [x] **P04-02 — Shared frozen semantic inputs.** Make compiler consume canonical normalized graph/metadata from P02/P03 without recreating builder resolution logic at runtime; maintain stable order, deterministic artifacts and precise unsupported reasons.
- [x] **P04-03 — Direct compiled resolution.** Improve compiled singleton/transient/scoped/input fast paths, direct typed constructors, alias/tag dispatch and literal null/false/zero outcomes. Avoid intermediate closures, repeated branch/lookup and fallback allocation where equivalent; retain exact lifetime/captive guards.
- [x] **P04-04 — Compile contextual and invocation parity.** Complete statically representable contextual, inherited, compound type, factory recipe, property/method, auto-bind and hook handling; ensure source-free construction and invocation do not rebuild full config runtime. Verify IMX-001 and IMX-002 against current release.
- [x] **P04-05 — Explicit static vs hybrid eligibility.** Precisely classify direct, compiled recipe, resolver and runtime island; strict mode rejects unsupported behavior at build, hybrid retains only required runtime data/handlers. Add report with actionable fallback reasons and graph paths; no silent semantic downgrade.
- [x] **P04-06 — Compact shared lifetime implementation.** Review dynamic Repository and production scope stores/access/invocation overlap; consolidate invariants and lifecycle helpers when measurable without putting general-purpose indirection on direct path. Keep distinct efficient representation only where justified.
- [x] **P04-07 — Lazy and tagged production path.** Preserve lazy-tag iterable scope checks and deterministic order; avoid eagerly materializing generated tag arrays/services unless intentionally requested. Test tagged pipeline, scope exit and mixed compiled/fallback tags.
- [x] **P04-08 — Native lazy-object evaluation.** PHP 8.4 provides native lazy objects, but InterMix enableLazyLoading currently means deferred binding resolution, not proxy objects. Assess opt-in native ghost/proxy use only for real expensive-construction workloads; test identity, initialization failure, lifetime, readonly/property, serialization and scope escape. Keep existing semantics unless separately approved; no generic proxy layer or default change based on synthetic gain.
- [x] **P04-09 — Compile/preload optimization.** Reduce redundant reflection, metadata copies, repeated scanning and code-generation churn; preload only declared/exposable eligible classes/recipes and selected environment. Compare graph build, compile, generated source size and first/steady execution.
- [x] **P04-10 — Artifact ABI and release-major decision.** Evaluate ABI 3 against format and execution semantics. Align the manifest writer and validator with the approved InterMix major. Test acceptance of freshly rebuilt artifacts and rejection of incompatible 11.3 artifacts across standard and trusted loaders, then document regeneration.
- [x] **P04-11 — Compiler acceptance matrix.** Assert strict/hybrid/dynamic/prevalidated/source-free parity across representative graph, cold/warm, invalid graphs, recursive and unsupported features; capture generated artifact bytes, class/type count and runtime path. No unverified compiler coverage claims.

#### P04 implementation evidence

| Ruling | Compiler and runtime decision |
| --- | --- |
| STRUCT-02/06/08 — planning owners | `DefinitionGraph` freezes normalized definitions and `EnvironmentBindingSnapshot` supplies selected bindings. `StaticRuntimePlanner` expands that graph and classifies directly emit-able plans. `StaticParameterPlanner` owns parameter slots, `StaticCompoundTypePlanner` chooses compound dependencies, and `StaticInjectPlanner`, `StaticPropertyPlanner` and `StaticMethodPlanner` preserve their respective injection metadata. `AutomaticClassCompiler` and `CompiledResolverGenerator` retain their independent fresh-class and resolver entry points. Contextual, compound-type, property and invocation tests cover these paths. |
| STRUCT-02/08 and CONFIG-04 — emission owners | `StaticRuntimeRenderer` assembles service methods. `StaticRuntimeDispatchRenderer` emits get/has, `StaticInvocationRenderer` emits invocation recipes, `StaticFreshInvocationRenderer` emits fresh calls, `StaticLifecycleHookRenderer` emits hook calls, and `StaticRuntimeIslandRenderer` emits mixed property and argument access. `StaticScopeAccessRenderer` now emits scoped guards alongside each service method and replaces the whole-file `StaticScopedConstructionGuard` pass. `StaticRuntimeGenerator` publishes the artifact using `StaticRuntimeArtifactMetadata` for identity and validation. |
| COMPAT-02 and CONFIG-04 — strict and hybrid | Strict compilation uses the same plan as emission and rejects required fallback before publication. Hybrid reports list fallback reasons for partially compiled definitions and scope hooks alongside skipped definitions. Both loading modes retain their trust checks. Manifest ABI 3 and release major 12 remain in force. IMX-001 and IMX-002 are covered by contextual parity, recipe preload and artifact validation tests. |
| STRUCT-06 and OPS-02 — lifetime and tags | `ProductionContainer`, `ProductionScopeStore`, `ProductionInvocationPlanner` and `ProductionFallbackState` preserve indexed scope slots, invocation and fallback ownership. Dynamic `Repository` and `ExecutionScopeStore` retain identifier lookup and dynamic construction. All emitted scoped service types use the same generated construction guard. Hybrid tag iteration checks scope before resolution and skips compiled IDs during fallback lookup. The null, seed, lifetime, carrier and scope-exit cases remain covered by the production and structured scope tests. |
| CORE-01 and PERF-06 — native lazy-object disposition | Existing consumers exercise deferred lookup, tagged iteration and explicit recipes. The reviewed workloads showed no need to substitute a ghost or proxy object for those contracts. This phase keeps the existing lazy policy. |
| PERF-03/06 and CONFIG-04 — scoped compilation | Five local PHP 8.5.4 pairs on an 800-entry strict scoped graph measured median compilation at 257.1 ms before and 49.8 ms after, with identical 1,508,957-byte emitted size. The repeated baseline compile control had a 10.62% paired median shift, so first-call and steady-state samples serve as diagnostics. Preload tests continue to cover explicit factory and autowire recipes and the selected environment. Hosted sustained acceptance remains in P11. |

### P05 — Structured scopes and Runwire 5 runtime bridge

Audit ExecutionContext, scope stores, concurrent construction, captured context, RunwireIntegration and tests.

- [x] **P05-01 — Execution carrier selection.** Review root, PHP Fiber, Swoole/OpenSwoole active and Runwire task carriers; select stable host capability safely once where possible, distinguish active execution dynamically. No coroutine/global-hook assumptions, no identity collision across recycled carriers.
- [x] **P05-02 — Owner versus borrower lifetime.** Unify dynamic and production scope transition/state invariants; explicit scoped seeds, capture only active owner, attach only separate carrier, reject stale/foreign/closed context, nested ownership and same-carrier misuse. Preserve host joins child work; verify IMX-003.
- [x] **P05-03 — Concurrent scoped/shared construction.** Ensure one valid service per intended scope/singleton under simultaneous child lookup, no partial publication, self/cross dependency cycle or deadlock; use bounded guards/coordination, fail closed where safe wait unsupported. Test race, exception and recovery.
- [x] **P05-04 — Scope cleanup and faults.** Dispose exactly once for normal/error/cancel, owner and borrower cleanup, partial constructor/hook failures, reverse/defined hook order, exception precedence, repeated reset and active borrower rejection without stealing resources. Retain original failure with appropriate cleanup evidence.
- [x] **P05-05 — Bounded scope-state retention.** Measure and bound carrier maps, nested scopes, context capture and retained hooks/objects; release terminated carriers and scopes in persistent workers. Use weak lifetime ownership when appropriate; no tenant/request leakage.
- [x] **P05-06 — Runwire 5 request and task boundary.** Close gaps established in P01-03 using the existing bridge and public Runwire APIs. Preserve explicit contexts, runtime/request ownership, per-task and request cancellation/deadline, completed-request checks, capabilities, reserved seed IDs and validation before callback. Reuse validation only where `checkpoint()` and entry-point contracts agree.
- [x] **P05-07 — Structured child work propagation.** Verify TaskLocal inheritance and active current task in Runwire 5. Propagate same logical scope only across explicit child work, preserve context restoration across nested scopes/exception/cancel. Do not drive event loop, complete request, close borrowed scope or spawn implicitly.
- [x] **P05-08 — CacheLayer 4.3 context forwarding.** Exercise the explicit runtime argument from the existing bridge with an unbound CacheLayer, matching and conflicting worker bindings, and matching and conflicting active execution contexts. Preserve peer ownership and restoration across nesting, exceptions and cancellation. Verify that release acts only on a binding acquired by InterMix. Keep 4.2 consumer behavior in the compatibility ledger before relying on the 4.3 argument.
- [x] **P05-09 — Persistent runtime stress.** Verify FPM/standalone, persistent root/Fibers, real Swoole/OpenSwoole and Runwire coroutine modes, concurrent mixed DI/CacheLayer context and scope churn. Host owns lifecycle, no hidden runtime creation/process ownership.
- [x] **P05-10 — Foundation and future DBLayer readiness.** Reproduce IMX-004 RuntimeExecutionState as scoped input/service through dynamic/hybrid/source-free with real host context and cancellation, no singleton workaround. Deliver minimal documented enter/child/cleanup example for consumers; no Foundation or DBLayer code changes.

#### P05 implementation evidence

| Tasks | Decision and evidence | PHPForge rulings |
| --- | --- | --- |
| P05-01/02/05 | Fiber and native coroutine objects share one weak carrier identity registry. The dynamic and compiled stores retain distinct lookup layouts and enforce the same separate-carrier, owner/borrower and stale-handle rules. Structured-scope parity and stress tests cover repeated attach/detach, released carrier and logical-scope references, and restoration of the owning frame. | MEM-02, STRUCT-02, REQUEST-01 |
| P05-03/04 | Retained the fail-closed cold-construction reservation where a competing carrier cannot safely wait. Scope fixtures exercise contention, active borrower rejection before leave hooks, nested child failure/reset, LIFO cleanup, bounded compound failures and recovery. | DATA-06, REQUEST-01, OBS-01 |
| P05-06/07/08/10 | Runwire child TaskLocal data associates the captured handle with its request. Borrow rejects a different request even on the same runtime. Entry checks the host task before entering DI, preserves cancellation/deadline and CacheLayer forwarding, and does not drive the loop. A checkpoint can inspect a caller-owned task token using Runwire's supported cancellation API. Added dynamic, source-free and prevalidated cross-request regression coverage. | COMPAT-01, OPS-04, SEC-01 |
| P05-09 | Focused carrier and bridge suites exercise persistent reuse, churn, CacheLayer sharing, Runwire child work, Fiber and native Swoole/OpenSwoole lanes. The 30-minute full host qualification remains P11-07. | OPS-04, MEM-02, PERF-01 |

PHP 8.5.4 local diagnostic, five alternating pairs of 40,000 Fiber entry/seed/leave operations with a validated result. P03 median 305.0 ms, P05 median 274.5 ms. Timing varied across pairs and is separate from P11 qualification.

P05 passed the draft PR workflows on `51a26c07d0364e0ab2c21a895a40a3b596ce9a12` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52929956016), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52929956169), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52929955667) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52929949891).

### P06 — PSR-6 definition caching and CacheLayer 4.3

Audit ManagesDefinitionCache, BoundedValueInspector, graph identity and definition cache warmup.

- [x] **P06-01 — Explicit eligibility and trust.** Keep persistence opt-in per eligible immutable singleton scalar/null/bounded array factory result. No objects, closures, scoped resources, secret/request/tenant data or cyclic/over-budget values; guard cached malformed values and namespace identity.
- [x] **P06-02 — Canonical cache identity.** Freeze namespace + generation + graph/environment/definition semantics; review existing opaque key hashing, delimiter/tag ambiguity and numeric IDs. Prefer xxh128 for non-security cache identity where appropriate; include sufficient provenance, version key format and migration/expiry if changed.
- [x] **P06-03 — Bounded value and materialization.** Reuse one bounded inspector for value/metadata acceptance where semantics match; enforce depth, item count, relevant byte limits and recursion/reference handling, reject before excess persistence. Avoid duplicate array walks/copies or silent lossy serialization.
- [x] **P06-04 — PSR-6 cache hit/miss semantics.** Correctly distinguish miss/null/false/zero, cached payload validation, factory failure and failed write; getItems/saveDeferred/commit in bounded groups. PSR-6 arbitrary pools supported; no dependence on CacheLayer-specific export or coordination.
- [x] **P06-05 — Warmup and batch budget.** Bound warmup candidate count, keys and payload/work, stable report ordering; handle partial deferred write/commit and strict/fail-open semantics. Do not automatically warm all arbitrary factories or repeat costly materialization.
- [x] **P06-06 — Failure and concurrency policies.** Audit overlapping warmups/mutations/generations, cache outage and invalid values. Preserve explicit fail-open/strict policy without masking user factory or cancellation error; do not claim distributed fencing for generic PSR-6.
- [x] **P06-07 — CacheLayer 4.3 provider acceptance.** Exercise array, supported APCu, SQLite, tiered and applicable backend fixtures using actual PSR-6 contract; evaluate new bounded batch/request memo/freshness/fencing capabilities only if caller-owned use adds proven value and does not couple InterMix core. Test scoped forwarding and stale-generation isolation.
- [x] **P06-08 — Caching performance.** Compare no cache, in-process singleton, cold cache miss/hit, warmup, bounded bulk and persistent churn; avoid external cache on fast path unless explicitly configured/beneficial. Capture actual calls, hit/miss correctness, memory and RPM; keep independent PSR-6.

#### P06 implementation evidence

| Tasks | Decision and evidence | PHPForge rulings |
| --- | --- | --- |
| P06-01/02/03 | Explicit factory eligibility and caller-owned generation remain the trust and invalidation boundary. `imx12.` keys combine opaque namespace/generation and service/environment identities within the PSR-6 length limit. Shared bounded inspection checks hit and write values, rejecting references and strings beyond the aggregate budget. | DATA-01/02, SEC-01, COMPAT-01 |
| P06-04/05/06 | Warmup streams stable 128-key PSR-6 batches, validates the returned items and commits writes per batch. Valid null remains a hit. Shared failure policy preserves cancellation and PHP errors; strict failures propagate and fail-open keeps local resolution. A generic pool owns partial writes and offers no fencing guarantee. Tests cover batches, incomplete reads, cancellation, invalid data and provider policy. | DATA-06, MEM-02, OBS-01 |
| P06-07/08 | Retained independent CacheLayer provider and Runwire sharing lanes. PHP 8.5.4 local diagnostic used five alternating pairs of 4,096 CacheLayer memory entries and validated cold writes, warm hits and factory count. P05 median cold/warm 19.4/14.7 ms, P06 17.9/12.5 ms. Peak allocated bytes above the pre-warm baseline fell from 4,127,152 to 1,660,704. Existing PSR-6/no-cache component workloads and P11 sustained comparisons remain separate. | PERF-01/03, MEM-02, OPS-04 |

P06 passed the draft PR workflows on `611ec999139d0dfe2b6fbc761ae74a5ac681c479` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52930404670), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52930404837), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52930404180) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52930399521). Two PHP 8.4 Fiber budget failures preceded a successful unchanged rerun. Five local PHP 8.4.29 pairs against 11.3 did not reproduce the slowdown. The hosted observations remain part of P11 calibration evidence.

### P07 — Generated artifacts, deployment integrity and preload

Audit StaticRuntimeGenerator, StaticRuntimeArtifactMetadata, AtomicFileWriter, PreloadGenerator, compiled loaders.

- [x] **P07-01 — Artifact trust model.** Map graph/build identity, release/environment/PHP/ABI, digest and trusted expected metadata to activation. Distinguish xxh128 non-adversarial identity from cryptographic integrity/authentication; for untrusted tampering require trusted SHA3-256 digest or authenticated metadata when threat model warrants, never treat a fast checksum as authentication.
- [x] **P07-02 — Deterministic artifact build.** Validate normalized recipe and definition values with exact source/metadata bytes; verify stable graph/build IDs, environment and release changes, strict and hybrid parity. Reproduce IMX-002 independently and fix only live defects.
- [x] **P07-03 — Bound generated inputs and files.** Define explicit limits for input graphs, generated code, metadata, manifests and reads/inspection; validate canonical trusted path and file type before loading. Reject malformed, excessive, mismatched and unsupported artifacts without code execution.
- [x] **P07-04 — Atomic/staged publication.** Use existing AtomicFileWriter/staged build machinery, verify staged artifact plus manifest before activation, same-filesystem atomic switch; preserve prior complete valid build on failure, race and interruption, no unsafe overwrite or cross-release/global cleanup.
- [x] **P07-05 — Concurrent build identity and retention.** Use bounded hosted multi-process race/fault tests for same/different graph identity, readers and writers, partial staging and stale build GC. Explicit operator-owned directory assumptions; no hostile concurrent FS claim without evidence.
- [x] **P07-06 — Trusted prevalidated loader.** Keep explicit immutable deployment metadata path, validate exact expected identity and trust before include, no arbitrary path/config-driven executable generation. Avoid rehash/scan on hot service resolution once trusted artifact activated; document deployment boundary, no unsafe fast bypass.
- [x] **P07-07 — Preload and OPcache deployment.** Verify deterministic preloads of eligible autowire and recipe classes for selected environment; no unintended user code, no implicit preload/OPcache reset in requests. Test clean packaged loader, process restart, cold/warm and release switch.
- [x] **P07-08 — Artifact release migration.** Document ABI/version rules, rebuild artifacts/preloads, activate complete release atomically and rollback; prove corrupted, stale, wrong env/PHP/release/graph/ABI and invalid fallback requirements reject through independent hosted processes.

#### P07 implementation evidence

| Tasks | Decision and evidence | PHPForge rulings |
| --- | --- | --- |
| P07-01/03/06/08 | Retained xxh128 identity and checksum under the trusted immutable deployment contract. Documented authenticated SHA3-256 verification at deployment for transferred artifacts. Runtime and manifest file-size limits apply to both validated and prevalidated readers. Bound manifest parsing and graph identity traversal. Regressions reject oversized files without activating them and preserve ABI 3 / major 12. | CONFIG-04, SEC-01, DATA-02 |
| P07-02/04/05 | Canonical environment ordering yields identical generated PHP and build IDs for equivalent maps. The staged writer and loader share the manifest reader. Complete build directories and the previous active pointer are preserved across staging failure and concurrent publication. Existing hosted process race and rollback fixtures cover activation. Retention remains an operator action. | DATA-06, OPS-02, STRUCT-02 |
| P07-07 | Kept preload discovery limited to registered classes and eligible recipes. The targeted tests verify selection and deduplication, and a separate PHP 8.5.4 CLI process with OPcache preload enabled loaded the generated class before application bootstrap. Packaged activation and wider OPcache comparison remain hosted release gates. | OPS-04, COMPAT-01, PERF-01 |

PHP 8.5.4 diagnostic with CLI OPcache enabled and JIT disabled, five alternating pairs of a 1,000-entry build and 50 verified source-free activations. Median build time was 31.3 ms on P06 and 32.1 ms on P07. Median time for 50 activations was 348.1 ms and 368.0 ms, with substantial pair-to-pair variation. Emitted PHP was 640,931 bytes on both revisions.

P07 passed the draft PR workflows on `b6503a04d0a426396034f8d9d135cf01a6263ba1` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52931598937), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52931598830), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52931598403) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52931590965).

### P08 — Fence, Remix, MacroMix, serialization and helpers

Audit all non-DI production files; preserve cohesive capabilities without expanding into unrelated framework utilities.

- [x] **P08-01 — Fence registry and requirements.** Verify Single/Multi/Limit typed constants, concrete subclass isolation and keyed registry/limit/override correctness, bounded requirement cache, reset/release and construction failure. Consolidate repeated traits/helpers only where actual invariants remain; test reentry or concurrency assumptions explicitly.
- [x] **P08-02 — Fence performance and lifecycle.** Profile hot singleton/keyed retrieval, startup requirement checks and overrides; resolve immutable requirements once safely, no global cross-class state or unbounded user keys. Document supported process/carrier ownership.
- [x] **P08-03 — MacroMix registry and registration.** Audit per-class/inherited macro isolation, config/annotation/mixin registration, collisions, mutation/locking, callable ownership and removal; bound or explicitly lifecycle-own registries. Restrict registration to trusted code, no untrusted configurable arbitrary callable.
- [x] **P08-04 — Macro invocation and proxies.** Review repeated reflection/binding and proxy forwarding in MacroMix, ConditionalProxy, TapProxy, ConditionableTappable. Preserve callable visibility, return and fluent semantics; collapse wrappers/methods with no meaningful boundary and prove tests + representative cost.
- [x] **P08-05 — Functional helpers.** Review optional functions.php tap/when/pipe/measure/retry and related utility behavior; bounded retry count/time and correct exception propagation, no blocking wait on owned event loop where inappropriate. Avoid helpers duplicating existing native/package functionality unless documented consumers justify them; no new autoload-time work.
- [x] **P08-06 — Closure serialization trust and optional Opis.** Keep unsigned serialization explicitly trusted-only; signed HMAC-SHA3-256 verify before Opis decode, constant-time comparison and strict envelope parsing, key redaction and exact size limits. Do not treat signatures as making arbitrary third-party serialized code safe.
- [x] **P08-07 — Serializer limits and migration.** Review encoded/decoded allocation limits, malformed/trailing input, unsupported version, wrong key/tamper, max size and closure ownership across workers; reject rather than unsigned fallback. Preserve format or explicitly version/rotate with migration if justified.
- [x] **P08-08 — Utility regression and footprint gate.** Test packaged Opis-present/absent paths, traits/registries, fluent helpers and concurrency/worker retention; compare utility code count/size and hot operations before/after. Remove only unneeded internal symbols and approved superseded public paths.

#### P08 implementation evidence

| Tasks | Decision and evidence | PHPForge rulings |
| --- | --- | --- |
| P08-01/02 | Fence reserves keys during construction and counts reservations against the concrete class limit. Losing Fibers cannot publish duplicate instances or pass the limit. Failures release reservations. Removed duplicate requirement caches in favor of PHP's class and extension lookups. | DATA-06, MEM-02, STRUCT-02 |
| P08-03/04 | MacroMix keeps inherited registries and their mutation lock under the same declaring class. Reentrant locked mutation fails closed. Config, annotations and mixins share bulk registration, while method mixins retain receiver, visibility and reflected call semantics. Kept the two distinct fluent proxies and their return contracts. | COMPAT-01, STRUCT-02, REQUEST-01 |
| P08-05/08 | Retry stops on cancellation and preserves the callback failure when the next backoff cannot fit PHP's delay range. Focused utility tests exercise class isolation, contention, mixed receivers, fluent behavior and retry errors. The optional Opis profile and signed-envelope tests remain covered. | DATA-06, OPS-04, MEM-02 |

PHP 8.5.4, CLI OPcache enabled and JIT disabled, five alternating pairs. Median 500,000 validated hot Fence lookups took 51.4 ms on P07 and 50.5 ms on P08. Median 10,000 new keyed instances with class and extension requirements took 4.9 ms and 8.7 ms. Cold creation now reserves capacity until the constructor finishes.

P08 passed the draft PR workflows on `dcc5ad25a56783d15c1a261aa713f98bb35e86ae` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52932549335), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52932549016), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52932548214) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52932542899). The unchanged revision passed after timing failures changed lanes across attempts.

### P09 — Whole-source consolidation and measurable structural reduction

User explicitly requests consolidation/removal wherever possible. This phase owns every production file, with structural decisions made throughout relevant implementation phases.

- [x] **P09-01 — Record whole-source structural map.** Record all 109 baseline src files, each class/interface/enum/trait/function, visibility/API status, method counts, caller/callee edges, duplicate responsibilities, graph/compiler/fallback ownership and source/LOC/package size. Classify retain, merge into owner, inline/remove, simplify, or measured keep; every current/new file gets a disposition.
- [x] **P09-02 — DI graph and configuration consolidation.** Audit all ContainerBuilder/Container and internal configuration, Repository and Managers/Support types; remove redundant proxies, accessors and forwarding methods with real caller migration. Prefer direct cohesive methods, no unrelated merge or public BC break without approval.
- [x] **P09-03 — DI resolver and invoker consolidation.** Audit all Resolver/Concerns/Invoker and reflection helpers; collapse duplicate parameter/class/property/call dispatch, repeated metadata conversion and call hops where proven equivalent. Preserve type/callable semantics, trusted boundary validation and specialized measured fast paths.
- [x] **P09-04 — Compiler/planner/renderer consolidation.** Start with `StaticRuntimeRequirements::fallbackReasons()`, which has one tracked caller in `StaticRuntimeArtifactMetadata`. Try owning it as a private method there after checking downstream and generated references, plan type annotations, fallback IDs and deterministic manifests. `StaticRuntimeDispatchRenderer` also has one owner in `StaticRuntimeRenderer`. Evaluate moving its get/has emission only if the resulting renderer stays cohesive and within the active complexity limits. Compare emitted code and behavior for direct services, fallback, runtime self IDs and scoped/singleton lookups.
- [x] **P09-05 — Scope/runtime/fallback consolidation.** Compare all Internal scope state/access/maintenance and ProductionContainer, ConcurrentRepository/ConcurrentScopeConstruction/Lookup, RuntimeIslandResolver; eliminate truly duplicate state transitions or pointless wrappers, keep carrier/owner security boundaries.
- [x] **P09-06 — Integration, utility and support consolidation.** Review Integration, Exceptions, Fence, Internal, Remix, Serializer and functions.php end-to-end; remove unnecessary abstractions/obsolete internal methods or duplicate helpers, preserve documented public behavior, optional dependency and security boundaries.
- [x] **P09-07 — Unreachable legacy code removal.** Find unused private/protected/internal methods, dead branches, duplicate option paths, deprecated/version-locked compatibility shims and unreferenced types with real callsites/API/reflective/generated usage search. Remove only proven unreachable or approved superseded public contracts; update all generated templates, tests and docs.
- [x] **P09-08 — New type and method budget.** Require each new type/file/interface/method/public API to show meaningful independent benefit, no interface-per-class, no needless DTO/wrapper/manager/accessor, no mechanical splitting purely to reduce local complexity. Adopt SPL/native PHP only where semantics and measured throughput justify it.
- [x] **P09-09 — Verify every file and changed caller.** Review by cohesive owner. Reconcile each file disposition with direct callers, generated and reflective references, public docs and consumer usage. Verify architecture, API, static analysis and affected behavior. Keep a separate type when a supported contract, lifecycle or trust boundary requires it.
- [x] **P09-10 — Footprint comparison and final simplification gate.** Record changed source bytes, files, symbols, methods and relevant call hops per consolidation. Compare the final candidate with 11.3 (109 tracked production files / 769,905 blob bytes) using matched counting rules. Report LOC, package and generated artifact size, OPcache and RSS independently. Favor a net reduction and explain any increase with a demonstrated contract, safety, capability or performance need.

#### P09 implementation evidence

| Tasks | Decision and evidence | PHPForge rulings |
| --- | --- | --- |
| P09-01/06/09 | Inventory covers every production file in the 11.3 baseline and candidate. PHP AST inventory counts declared types, global functions and methods, including non-public methods. Direct type and method references were checked alongside generated source, test entry points and the downstream contract ledger. | EXEC-01/03, STRUCT-02, COMPAT-01 |
| P09-02/03/04/07/08 | The frozen graph takes the repository's sorted contextual snapshot directly. Finalization skips dependency planning when no service is scoped. One stateless dispatch owner emits native get/has and scope guards. Runtime-island emission no longer allocates stateless renderer instances per service. The checked hybrid fixture emitted byte-identical runtime and manifest files before and after consolidation. | STRUCT-01/02/08, PERF-03, TYPE-01 |
| P09-05 | Retained the dynamic and compiled scope stores, readonly captured handles and protected runtime access boundaries. They own different storage and publication rules. Retained generated protected extension points covered by boundary tests. | STRUCT-02, REQUEST-01, COMPAT-01 |
| P09-10 | Measured 109 → 105 tracked PHP files, 769,905 → 759,430 source bytes, 23,048 → 22,557 physical source lines, 113 → 109 declared types/functions and 1,093 → 1,078 methods. Matched Composer ZIP inputs measured 195,645 → 193,031 bytes. The 7,666-byte checked hybrid fixture stayed byte-identical. P11 owns final OPcache and RSS qualification. | PERF-01, MEM-02, STRUCT-08 |

The inventory lists method counts as baseline / candidate. “Retain contract” includes types without an internal marker and preserves their public and protected boundaries.

<details>
<summary>Production file inventory</summary>

| File under src | Contract disposition | Methods | File disposition |
| --- | --- | ---: | --- |
| `DI/Attribute/AttributeRegistry.php` | Retain contract | 6 / 6 | Retained |
| `DI/Attribute/AttributeResolution.php` | Retain contract | 0 / 0 | Retained |
| `DI/Attribute/AttributeResolverInterface.php` | Retain contract | 1 / 1 | Retained |
| `DI/Attribute/Inject.php` | Retain contract | 3 / 3 | Retained |
| `DI/Build/DefinitionGraph.php` | Internal | 39 / 43 | Revised in an owning batch |
| `DI/Build/EnvironmentBindingSnapshot.php` | Internal | 11 / – | Folded into the selected environment snapshot |
| `DI/Build/StaticCompoundTypePlanner.php` | Internal | 16 / 16 | Retained |
| `DI/Build/StaticFreshInvocationRenderer.php` | Internal | 9 / 9 | Revised in an owning batch |
| `DI/Build/StaticInjectPlanner.php` | Internal | 6 / 6 | Retained |
| `DI/Build/StaticInvocationRenderer.php` | Internal | 6 / 6 | Revised in an owning batch |
| `DI/Build/StaticLifecycleHookRenderer.php` | Internal | 5 / 5 | Revised in an owning batch |
| `DI/Build/StaticMethodPlanner.php` | Internal | 8 / 8 | Retained |
| `DI/Build/StaticParameterPlanner.php` | Internal | 13 / 12 | Revised in an owning batch |
| `DI/Build/StaticPropertyPlanner.php` | Internal | 9 / 9 | Retained |
| `DI/Build/StaticRuntimeArtifactMetadata.php` | Internal | 17 / 18 | Revised in an owning batch |
| `DI/Build/StaticRuntimeDispatchRenderer.php` | Internal | 3 / 7 | Revised in an owning batch |
| `DI/Build/StaticRuntimeGenerator.php` | Internal | 21 / 20 | Revised in an owning batch |
| `DI/Build/StaticRuntimeIslandRenderer.php` | Internal | 3 / 6 | Revised in an owning batch |
| `DI/Build/StaticRuntimePlanner.php` | Internal | 21 / 17 | Revised in an owning batch |
| `DI/Build/StaticRuntimeRenderer.php` | Internal | 23 / 22 | Revised in an owning batch |
| `DI/Build/StaticRuntimeRequirements.php` | Internal | 1 / – | Folded into manifest metadata |
| `DI/Build/StaticScopeAccessRenderer.php` | Internal | 3 / – | Folded into native dispatch emission |
| `DI/Build/StaticScopedConstructionGuard.php` | Internal | 1 / – | Replaced by per-constructor guard emission |
| `DI/Container.php` | Retain contract | 59 / 59 | Revised in an owning batch |
| `DI/ContainerBuilder.php` | Retain contract | 49 / 47 | Revised in an owning batch |
| `DI/Internal/BoundedValueInspector.php` | Internal | 4 / 5 | Revised in an owning batch |
| `DI/Internal/CapturedScopeContext.php` | Internal | 5 / 5 | Retained |
| `DI/Internal/ClassResolution.php` | Internal | 1 / 1 | Retained |
| `DI/Internal/ConfigurationContainer.php` | Internal | 46 / 46 | Retained |
| `DI/Internal/ContainerAccess.php` | Internal | 5 / 5 | Retained |
| `DI/Internal/ExecutionContext.php` | Internal | 4 / 4 | Revised in an owning batch |
| `DI/Internal/ExecutionScopeMaintenance.php` | Internal | 13 / 13 | Retained |
| `DI/Internal/ExecutionScopeState.php` | Internal | 0 / 0 | Retained |
| `DI/Internal/ExecutionScopeStore.php` | Internal | 31 / 31 | Retained |
| `DI/Internal/LogicalScopeState.php` | Internal | 3 / 3 | Retained |
| `DI/Internal/ProductionCapturedScopeContext.php` | Internal | 5 / 5 | Retained |
| `DI/Internal/ProductionContainerAccess.php` | Internal | 1 / 1 | Retained |
| `DI/Internal/ProductionExecutionScopeState.php` | Internal | 0 / 0 | Retained |
| `DI/Internal/ProductionFallbackState.php` | Internal | 4 / 4 | Retained |
| `DI/Internal/ProductionInvocationPlanner.php` | Internal | 6 / 6 | Retained |
| `DI/Internal/ProductionScopeStore.php` | Internal | 23 / 23 | Retained |
| `DI/Internal/RuntimeIslandResolver.php` | Internal | 4 / 4 | Retained |
| `DI/Internal/ScopeState.php` | Internal | 3 / 3 | Retained |
| `DI/Internal/ServiceId.php` | Internal | 1 / 1 | Retained |
| `DI/Invoker/CompiledCall.php` | Internal | 6 / 6 | Retained |
| `DI/Invoker/GenericCall.php` | Retain contract | 10 / 10 | Retained |
| `DI/Invoker/InjectedCall.php` | Retain contract | 6 / 6 | Revised in an owning batch |
| `DI/Managers/DefinitionManager.php` | Internal | 18 / 17 | Revised in an owning batch |
| `DI/Managers/InvocationManager.php` | Internal | 28 / 27 | Revised in an owning batch |
| `DI/Managers/ManagerProxy.php` | Retain contract | 10 / 10 | Revised in an owning batch |
| `DI/Managers/OptionsManager.php` | Internal | 13 / 13 | Retained |
| `DI/Managers/RegistrationManager.php` | Internal | 9 / 9 | Retained |
| `DI/ProductionContainer.php` | Retain contract | 60 / 60 | Revised in an owning batch |
| `DI/Resolver/ClassResolver.php` | Internal | 24 / 24 | Retained |
| `DI/Resolver/CompiledDefinitionResolver.php` | Internal | 1 / 1 | Retained |
| `DI/Resolver/Concerns/InvalidatesRepositoryState.php` | Internal | 6 / 6 | Retained |
| `DI/Resolver/Concerns/ManagesDefinitionCache.php` | Internal | 14 / 15 | Revised in an owning batch |
| `DI/Resolver/Concerns/ResolvesAssociativeParameters.php` | Retain contract | 13 / 14 | Revised in an owning batch |
| `DI/Resolver/Concerns/ResolvesMissingServices.php` | Internal | 4 / 4 | Retained |
| `DI/Resolver/Concerns/ResolvesNumericAndVariadicParameters.php` | Retain contract | 3 / 3 | Revised in an owning batch |
| `DI/Resolver/Concerns/ResolvesParameterAttributes.php` | Retain contract | 1 / 1 | Retained |
| `DI/Resolver/ConcurrentRepository.php` | Internal | 24 / 24 | Retained |
| `DI/Resolver/ConcurrentScopeConstruction.php` | Internal | 6 / 6 | Retained |
| `DI/Resolver/ConcurrentScopeLookup.php` | Internal | 5 / 5 | Retained |
| `DI/Resolver/DefinitionResolver.php` | Retain contract | 19 / 18 | Revised in an owning batch |
| `DI/Resolver/ParameterResolver.php` | Internal | 30 / 30 | Revised in an owning batch |
| `DI/Resolver/PropertyResolver.php` | Internal | 9 / 9 | Retained |
| `DI/Resolver/Repository.php` | Retain contract | 96 / 97 | Revised in an owning batch |
| `DI/Resolver/TracksResolutionAncestry.php` | Internal | 3 / 3 | Retained |
| `DI/RuntimeContainerInterface.php` | Retain contract | 7 / 7 | Retained |
| `DI/ScopeContext.php` | Retain contract | 0 / 0 | Retained |
| `DI/Support/AliasDefinition.php` | Internal | 1 / 1 | Retained |
| `DI/Support/AutomaticClassCompiler.php` | Internal | 9 / 9 | Retained |
| `DI/Support/AutowireDefinition.php` | Internal | 1 / 1 | Retained |
| `DI/Support/CompiledResolverGenerator.php` | Retain contract | 20 / 20 | Retained |
| `DI/Support/ContextualBindingBuilder.php` | Retain contract | 9 / 9 | Retained |
| `DI/Support/DebugTracer.php` | Retain contract | 18 / 18 | Retained |
| `DI/Support/DirectFactory.php` | Retain contract | 2 / 2 | Retained |
| `DI/Support/FactoryDefinition.php` | Retain contract | 8 / 8 | Retained |
| `DI/Support/InputDefinition.php` | Internal | 0 / 0 | Retained |
| `DI/Support/LifetimeEnum.php` | Retain contract | 0 / 0 | Retained |
| `DI/Support/PendingFactoryBinding.php` | Retain contract | 6 / 6 | Retained |
| `DI/Support/PreloadGenerator.php` | Retain contract | 1 / 1 | Retained |
| `DI/Support/RuntimeFactoryDefinition.php` | Internal | 2 / 2 | Retained |
| `DI/Support/ServiceProviderInterface.php` | Retain contract | 1 / 1 | Retained |
| `DI/Support/ServiceReference.php` | Retain contract | 1 / 1 | Retained |
| `DI/Support/TaggedPipeline.php` | Retain contract | 3 / 3 | Retained |
| `DI/Support/TraceEntry.php` | Retain contract | 2 / 2 | Retained |
| `DI/Support/TraceLevelEnum.php` | Retain contract | 0 / 0 | Retained |
| `DI/Support/ValueDefinition.php` | Internal | 1 / 1 | Revised in an owning batch |
| `Exceptions/ContainerException.php` | Retain contract | 0 / 0 | Retained |
| `Exceptions/LimitExceededException.php` | Retain contract | 0 / 0 | Retained |
| `Exceptions/NotFoundException.php` | Retain contract | 0 / 0 | Retained |
| `Exceptions/RequirementException.php` | Retain contract | 0 / 0 | Retained |
| `Exceptions/ScopeCleanupException.php` | Retain contract | 1 / 1 | Retained |
| `Fence/Fence.php` | Retain contract | 17 / 14 | Revised in an owning batch |
| `Fence/Limit.php` | Retain contract | 0 / 0 | Retained |
| `Fence/Multi.php` | Retain contract | 0 / 0 | Retained |
| `Fence/Single.php` | Retain contract | 0 / 0 | Retained |
| `Integration/Runwire/RunwireIntegration.php` | Retain contract | 17 / 17 | Revised in an owning batch |
| `Internal/AtomicFileWriter.php` | Internal | 1 / 1 | Retained |
| `Internal/ReflectionResource.php` | Retain contract | 17 / 16 | Revised in an owning batch |
| `Remix/ConditionableTappable.php` | Retain contract | 3 / 3 | Retained |
| `Remix/ConditionalProxy.php` | Retain contract | 8 / 8 | Revised in an owning batch |
| `Remix/MacroMix.php` | Retain contract | 16 / 17 | Revised in an owning batch |
| `Remix/TapProxy.php` | Retain contract | 2 / 2 | Revised in an owning batch |
| `Serializer/ClosureSerializer.php` | Retain contract | 5 / 5 | Retained |
| `Serializer/SignedClosureSerializer.php` | Retain contract | 4 / 4 | Retained |
| `functions.php` | Retain contract | 0 / 0 | Revised in an owning batch |

</details>

P09 passed the draft PR workflows on `d9cb0c7774738f241bb7a2661f3edd608d014059` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52971390782), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52971390733), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52971389902) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52971383844).

### P10 — Security, correctness and resource efficiency

Apply security throughout all earlier tasks; complete independent cross-cutting audit, including PHPForge 13 sections.

- [x] **P10-01 — Public input and boundary audit.** Validate service IDs, user-supplied arguments, callable names, attributes/resolver registration, graph metadata, tags, path/recipe/config and cache data at proper trust boundary. No dynamic untrusted code invocation or secret-leaking error reports.
- [x] **P10-02 — Lifecycle and cycle fault matrix.** Exercise alias/constructor/hook/attribute/factory cycles, reentrancy and incomplete construction; isolation under cancellation, child failure, nested scope and release; ensure bounded work and no poisoned singletons/scoped state.
- [x] **P10-03 — Persistent state and cross-tenant isolation.** Review all static caches/registries, scope maps, reflection, macro/fence state, tracing, artifact and cache key boundaries. Prove no request/user/tenant references retained, unbounded growth or mixed generation state; make cleanup/limits explicit.
- [x] **P10-04 — Hash and security review.** Use xxh128/xxh3 for appropriate non-security keys/digests, SHA3-256 for project cryptographic integrity/HMAC where suitable, constant-time comparison and secure random IDs only when required. Preserve protocol/serialization format requirements and threat model; no replacing authentication with noncrypto checksum.
- [x] **P10-05 — Tracing and diagnostics.** Bound DebugTracer entries, dependencies, active spans and context retained bytes; disabled fast path avoids trace allocations/call hops, redact sensitive fields and avoid arbitrary payload capture. Stable dropped-count/report semantics and no leakage.
- [x] **P10-06 — Failure and dependency audit.** Review dependency and install audit, optional integration failures, artifact/cache/decode trust and PHPForge analysis findings; fix root causes rather than skip/threshold widening. No broad source taint suppressions, undocumented runtime exceptions or secret logs.
- [x] **P10-07 — PHPForge 13-section audit evidence.** For all relevant rule families and every source group, complete actionable engineering checklist and exact-head QA/test/analyzer evidence; document reason for not-applicable or intentionally retained boundary, resolve blockers without sacrificing features.
- [x] **P10-08 — Security and correctness gate.** Run PHPForge QA, static/taint, CodeQL where configured, architecture/API, adversarial/fault regressions, docs and dependency checks; require no unresolved release-blocking security/ownership/complexity issues, review limitations and private disclosure procedure.

#### P10 audit evidence

| PHPForge group | Checked boundary and result |
| --- | --- |
| CORE and FLOW | Reviewed implementation ownership and retained compatibility boundaries against the phase ledger. Normal PHPForge tools and configured gate thresholds remain in force. |
| PERF and MEM | Tracer checks remain behind the disabled fast path. Active spans and entries retain bounded scalar snapshots. Oversized edges count as dropped. Existing weak carrier and reflection retention fixtures cover persistent reuse. |
| COMPAT and TYPE | Reviewed explicit recipe kinds, service IDs, literal presence, argument normalization, callable visibility, property attributes and generated ABI. Updated migration for bounded trace context. |
| STRUCT and REQUEST | Kept scope owners, borrowers, pooled caches, reflection islands and optional bridge ownership distinct. Cycle/failure regressions cover aliases, scope construction, reusable runtime state and captured handles. |
| SEC | Verified existing HMAC-SHA3-256 verification order and constant-time comparison against the serializer contract. xxh128 remains an opaque identity/checksum. MacroMix rejects symbolic lock paths. Display fields are bounded and credential-like context values are redacted. |
| DATA and CONFIG | Reviewed PSR-6 eligibility, failure policy, generation, package exclusions, checked file paths, artifact staging and optional dependencies. No database, network protocol or deployment ownership was added. |
| OBS and OPS | Trace bounds and value ownership are covered by retention tests. Host-owned task/cancellation, scope cleanup, immutable deployment and explicit private reporting remain documented. No HTTP protocol or worker implementation belongs to this library. |

The source, dependency and regression gate used normal commit hooks. Hosted verification requires the full QA, analysis, CodeQL, provider and package matrix on the committed candidate.

P10 passed the draft PR workflows on `f058d651d4e0ba35493834315c038eca364590a0` at [Release Validation](https://github.com/infocyph/InterMix/actions/runs/52971874396), [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/52971874373), [Swoole/OpenSwoole](https://github.com/infocyph/InterMix/actions/runs/52971873878) and [CodeQL](https://github.com/infocyph/InterMix/actions/runs/52971864428). The PHP 8.6 Fiber benchmark required an unchanged rerun. Recomputing the first attempt with the corrected paired comparator still failed that sample set.

### P11 — Performance profiling, A/A–A/B and integration qualification

Correctness/security first; compare against 11.3 on equivalent workloads and separately against raw/manual baseline where useful.

- [x] **P11-01 — Benchmark fixtures and result correctness.** Audit existing ReleaseRegression, HostAcceptance, HostAcceptanceCompare, ProductionRequestPathBench, CompiledRuntimeBench, StructuredScopeBench and manual controls; freeze comparable common workloads and validate exact returned value/identity/call counts. Include new features separately rather than mislabel unequal workloads as gains.
- [x] **P11-02 — Measure hot paths before optimization.** Profile steady get/has, singleton/scoped/transient/input, alias, make/invoke, typed binding, attributes/graph, tags, factory, compiled/fallback, reflection, cache hit/miss, scope and bridge. Optimize only dominant cost (allocations, lookup, copies, reflection, dispatch) while preserving semantics.
- [x] **P11-03 — Minimize cold setup and dispatch.** Measure composer/classmap load, cold build/strict compile/artifact activation, OPcache and first call versus warm; reuse immutable graph, early backend selection and stable lookup, skip unnecessary fallback/runtime construction; no eager optional work or runtime code generation.
- [ ] **P11-04 — A/A calibration.** Run immutable 11.3 against itself in repeated balanced pairs within the same GitHub Actions runner and session with matched settings. Check whether observed noise permits a decision at each frozen workload budget. If it cannot resolve the 2% critical-lane budget, keep the result inconclusive and rerun on a better-calibrated runner.
- [ ] **P11-05 — Matched dynamic vs compiled A/B.** Compare 11.3 and candidate dynamic, strict/source-free, hybrid, trusted-prevalidated cases with identical service graph/payload/work/host settings, repeat balanced >=5 pairs if feasible. Track valid operations/sec and end-to-end successful RPM at concurrency 1/8/32/64 and relevant modes; include correct negative/exception cases.
- [x] **P11-06 — Ecosystem integration acceptance.** Compare old qualified integration separately from actual new 5.0/4.3/5.5 combined consumer scenarios with matched behavior. Test Runwire context and CacheLayer PSR-6 providers, ArrayKit bounded input, DBLayer representative opt-in parameter binding; no changing versions mid comparison without labeling.
- [ ] **P11-07 — Persistent worker soak and carrier matrix.** Run real PHP 8.4/8.5/8.6 core, FPM/standalone and Fiber/Runwire, real supported Swoole/OpenSwoole PHP 8.5, optional absence; long enough (>=30 min representative persistent churn) to detect leaks, repeated cleanup, per-request state, bounded queues/memory and worker capacity.
- [x] **P11-08 — Artifact/cache/preload and utilities A/B.** Compare compilation/manifest and artifact bytes, bootstrap and memory; PSR-6 warm/cold/no cache and bulk; Fence/Remix/serialization where equivalent. Separate microbench diagnostic from full host RPM evidence.
- [ ] **P11-09 — Regressions and promotion budgets.** Compute medians and variance, default <=2% sustained valid RPM regression on stable critical equivalent lanes unless approved measured exception; preserve or tighten existing meaningful guardrails with per-workload tails/error/peak steady memory/no growth. Root-cause fix meaningful regressions, rerun affected evidence; never weaken checks to green.
- [ ] **P11-10 — Publish qualification evidence.** Capture exact baseline and full candidate SHA, dependency versions, PHP build/extensions/INI/OPcache, runner, concurrency/duration, correctness, errors/timeouts, p50/p95/p99, RPM, CPU/RSS/OPcache, resource slopes, source/count reductions and real package matrix. No global fastest/most secure claim absent actual independent comparable evidence.

#### P11 measurement and qualification evidence

- The release microbenchmark now evaluates the median of paired timing changes. Median raw timings remain in the report for diagnostics. A test verifies an isolated outlier and a regression present across most pairs. The 3% sequential, 5% Fiber and 2% sustained RPM ceilings remain in force.
- Sustained production runs load the strict artifact directly. The suite also exercises dynamic, hybrid and prevalidated paths against the same 11.3 workloads. Host samples include SAPI, extensions, integer width, JIT and OPcache metrics alongside correct RPM, latency, CPU and memory.
- Initial package diagnostic used the `f058d651d4e0ba35493834315c038eca364590a0` runtime. A Composer archive contained all 105 tracked production PHP files and excluded development material. An isolated no-dev install resolved dynamic and source-free services under `php -n`. A local PHP 8.5.4 FPM worker successfully served 200 source-free scoped requests through one worker.
- Phase-level performance diagnostics are recorded with their owning changes. Exact revision A/A–A/B, sustained RPM, provider matrix and persistent soaks determine the remaining P11 checks.

#### P11 sustained-host follow-up

The first exact sustained run on `c3c6d8b7d4c9776f3e4a884bbbd481a399efab54` passed all three 30-minute soaks with 153,417,824 successful requests, zero unexpected failures or wrong outputs, and roughly 0.9–1.2 MiB RSS growth. Multiple calibrated dynamic workloads exceeded the 2% RPM regression ceiling. Five matched PHP 8.4.29 local pairs reproduced the dynamic concurrency-8 slowdown with a 2.87% median regression to 11.3.

The follow-up avoids repeated type-group lookup, empty argument normalization and compound-candidate allocations when a parameter has one type. Compound compatibility and variadic/reference behavior retain their regressions. In a separate five-round PHP 8.4.29 diagnostic with balanced ordering, the revised path reduced median time per validated request by 8.16% relative to the prior candidate. The [first sustained run](https://github.com/infocyph/InterMix/actions/runs/52972766411) remains historical evidence. A/A, paired throughput, latency, and soak budgets still apply to the follow-up revision.

### P12 — Docs, migration, downstream handoff and release

Finish all tasks, close tracker and verify exact prospective release head; do not merge/tag/release automatically.

- [ ] **P12-01 — API and compatibility ledger.** Audit exact public API diff from 11.3 incl named args, interfaces/constants/properties, behavior/error, config defaults, optional versions, artifact format and approved removed symbols; reject unlisted breaking deltas. Confirm major/minor version with maintainer based on actual contract.
- [x] **P12-02 — Synchronize all documentation.** Update README, docs/index, release/upgrade notes, DI definitions/scopes/attributes/invocation/cache/compiler/preload/tracing, integrations, Fence, Remix, serializer, benchmarks and security. Verify runnable examples, exact supported versions and host limitations; run Sphinx -W.
- [x] **P12-03 — Migration and deployment instructions.** Explicit 11.3→candidate optional Runwire/CacheLayer upgrade, ArrayKit handoff (not required), API removals/replacements, PHP support, artifact/preload rebuild and trusted deployment rollback. Include code snippets validated via hosted package/fixture tests.
- [x] **P12-04 — Downstream readiness handoff.** Publish exact candidate integration matrix and DBLayer readiness notes for next DBLayer planning: consumer auto-bind, host scopes, CacheLayer/ArrayKit interfaces, Composer constraint changes, unresolved defects or fixture caveats. No DBLayer branch mutation/release or consumer code edits in this PR.
- [ ] **P12-05 — Review and exact-head QA.** Resolve all meaningful PHPForge QA, phpstan, Psalm, source/architecture/security, documentation and PR review comments. Verify current candidate, not older green run; preserve mandatory job coverage and approval of any scope/contract disposition.
- [ ] **P12-06 — Tracker audit and cleanup.** Reconcile all tasks, file dispositions, old feedback and benchmark/qual evidence; archive completed tracker and decision/limitation links in PR, remove development-only plan and temporary tooling after legitimate closure (retain durable fixtures). Report final source/method/type counts compared to 11.3.
- [ ] **P12-07 — Final release candidate certification.** After cleanup, run full mandatory QA/analysis and required provider/smokes, exact-head A/A–A/B/soak and packaged integration qualification on GitHub Actions. Any source/manifest/workflow change invalidates affected evidence. Record final run IDs/SHA in PR, no artificial tracker-only commit.
- [ ] **P12-08 — Maintainer release decision.** Only declare release-ready on verified exact head, documented migration, approved API/version decisions and green required checks. Keep draft until authorized; no auto-merge/tag/publish. Maintainer decides release; DBLayer work follows qualified InterMix publication.

## Initial decision register (open)

| ID | Decision and evidence required | Owner |
| --- | --- | --- |
| D01 | Version 12.0 vs compatible next version; exact supported PHP range incl proposed ^8.4, optional version floor, actual compatibility changes. | P00/P01/P12 |
| D02 | Canonical graph/invocation/lifetime contracts and approved legacy/internal removal, public signature and migration. | P02/P03/P04/P09 |
| D03 | Evidence for explicit composition enhancements, reusable invocation plan and opt-in native lazy objects; prefer reuse over a new type/framework. | P02/P03/P04 |
| D04 | Runwire 5 carrier/TaskLocal and CacheLayer 4.3 explicit borrowed runtime semantics vs owned global binding; supported host/extension matrix. | P01/P05/P06 |
| D05 | Cache bounded policies, opaque key format and old generation handling, PSR-6 portable fail-open/strict semantics. | P06 |
| D06 | Artifact ABI, build identity vs cryptographic integrity, trusted filesystem/deployment metadata, publication and rollback. | P04/P07 |
| D07 | Source consolidation: retain/merge/inline/remove for every type/file, public-removal signoff, before/after byte/symbol/method/call-depth and RPM evidence. | P09/P11 |
| D08 | Qualified benchmark noise and budgets, actual package/host matrix and DBLayer migration handoff. | P10/P11/P12 |

### Planning review evidence

| Ruling | Boundary and evidence | Status |
| --- | --- | --- |
| EXEC-01/03 and FLOW-04 — scope and active tooling | Plan-only review. `composer ic:doctor`, `composer ic:list-config` and `composer ic:active-config phpstan.neon.dist --parameter=cognitive_complexity --json` passed. PHPForge detected PHP 8.4/8.5/8.6 in the workflow and class/function cognitive-complexity limits of 80/12. | Verified for planning |
| CONFIG-02, COMPAT-01/02 and OPS-04 — optional host contract | Checked the Runwire 5.0 tag, its migration guide and manifest, the tagged context source, the installed Composer versions and the old fixture constraints. Exact 5.0 resolution and host behavior remain P01/P05 work. | Source reviewed; runtime and CI pending |
| STRUCT-02/03/08 and PERF-07 — consolidation and performance | `git ls-tree -r -l 11.3 src` yields 109 files and 769,905 blob bytes. Tracked reference search identified the two compiler candidates in P09-04. Consumer, generated and reflective references, per-change footprint and representative performance remain open. | Baseline verified; dispositions pending |
| CONFIG-04 and OPS-07/09 — immutable artifacts | The manifest generator and loader share `StaticRuntimeArtifactMetadata::INTERMIX_MAJOR`, currently 11. Final-major alignment, artifact rebuild and rollback are covered by P04/P07/P12. | Source reviewed; qualification pending |

Record subsequent evidence with its checked revision or link the exact-head workflow artifacts. Keep detailed security findings in the private disclosure channel.

### Implementation batch evidence

| Ruling | Candidate evidence and remaining qualification |
| --- | --- |
| COMPAT-01/02 and CONFIG-02 — packaged dependency boundaries | Runwire `^5.0` and CacheLayer `^4.3` are development constraints. The eight isolated PHP 8.5 consumers exercised core, Runwire 5.0, its 4.0.1 and 4.2 migration lanes, CacheLayer, the ArrayKit ecosystem, DBLayer 6.41.1 SQLite, and Opis. The core consumer also ran with `php -n`. CI exercises the exact 5.0/4.3 provider combination on PHP 8.4–8.6. |
| OPS-02/04 and DATA-06 — worker and provider ownership | Exact Runwire 5.0 passed the original 38 focused tests before bridge edits. The added regression reproduced missing borrowed CacheLayer context across dynamic, compiled and prevalidated modes. Fixed verification covers an unbound worker, matching nested contexts, conflicting runtimes and exception restoration. APCu-enabled CacheLayer tests covered 24 cases locally. |
| EXEC-03 and COMPAT-02 — ecosystem feedback | The `11.3` comparator passed 26 contextual, artifact, preload and scope tests for IMX-001–003. The candidate exercised the actual Foundation `RuntimeExecutionState` under Runwire in dynamic, strict compiled, prevalidated and hybrid modes for IMX-004. DBLayer's released converter loaded a SQLite row with identifier zero through scoped construction and invocation. |
| STRUCT-02/03/08 — source footprint | A PHP AST inventory compared 109 → 108 source files, 769,905 → 764,132 blob bytes, 23,048 → 22,853 lines, 108 → 107 named symbols, and 1,093 → 1,091 methods. It found no changed non-internal public or protected signatures. Artifact metadata now owns fallback detection and a shared manifest type. The dispatch renderer still owns entry-point emission independently from construction rendering. |
| CONFIG-04 and OPS-07/09 — artifact migration | The candidate keeps ABI 3, records manifest major 12, bounds identity traversal, and tests 11.x rejection in both loaders. Scope hook identifiers are kept out of fallback service IDs. Migration and rollback instructions are in `docs/upgrade-12.0.rst`. |
| PERF-03/07 — representative validation | Both revisions completed the local two-second dynamic, production and hybrid host workloads at concurrency 8 with zero wrong outputs and unexpected failures. Sustained A/A, A/B, resource budgets and 30-minute soaks require hosted evidence on the commit. The 2% threshold remains active. |

## Definition of done

- Every applicable task and source file disposition completed, every accepted capability qualified, no unapproved feature sacrifice, unresolved blocking failure or undisclosed API/security/lifecycle regression. Structural consolidation demonstrated with exact counts and measured behavior, not merely fewer files.
- Core installs standalone; release-approved actual Runwire 5, CacheLayer 4.3, ArrayKit 5.5 consumer and Opis integration proven with optional boundaries intact. DBLayer future auto-bind and ecosystem handoff documented; no downstream changes here.
- PHPForge rules, exact-head mandatory QA/analysis, independent applicable provider/host acceptance and comparative A/A–A/B/soak green; documented limitations are accurate. Report actual improvements/regressions, not unconditional market leadership.
- Archive completed tracker, decisions, release qualification artifacts and migration; remove temporary plan files only after legitimate implementation closure. Final release gates recorded in PR on cleanup SHA; any later edit invalidates relevant evidence.
- Maintainer alone authorizes version, merge and release. No auto-merge or publication.
