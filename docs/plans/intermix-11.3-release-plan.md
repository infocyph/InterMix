---
orphan: true
---

# InterMix 11.3 candidate — engineering and experiment follow-up

Baseline: 4ddb59961a0076f182378412fbc4ff5031e1f5af (11.2.1). Source: [experiment feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/intermix.md), [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), [failed CI](https://github.com/infocyph/InterMix/actions/runs/44989611500).

No release or merge until verified. One logical batch per commit; hosted checks only; preserve public contracts, no detector weakening or suppressions. Review all 13 rule families (CORE, FLOW, PERF, COMPAT, TYPE, STRUCT, REQUEST, MEM, SEC, DATA, OBS, CONFIG, OPS); evidence pending unless explicitly recorded.

- [ ] A — dependencies and PHP matrix (changes staged in first commit; compatibility/CI pending).
- [ ] B — Initial named contextual and environment override changes plus focused parity tests committed; hosted verification, inherited/compound parameter and graph identity review pending.
- [ ] C — Object-backed preload discovery and preactivation artifact validation implemented; regression tests added, hosted verification and concurrent publication review pending.
- [ ] D — IMX-005 caller-owned closure reflection retention removed; dynamic/production weak-reference regression added. Hosted validation and IMX-003/004 scope integration still pending.
- [ ] E — IMX-006 PHPStan/Psalm source, tests and benchmarks; triage false positives without weakening gates.
- [ ] F — IMX-011 structural review and Fence/Remix/serialization/cache/invocation audit; only justified consolidation.
- [ ] G — IMX-009/010 Runwire and CacheLayer compatibility; Foundation integration; experiment fixture corrections tracked separately (SHA-256 vs xxh128 and same-carrier borrow); published-package rerun pending.
- [ ] H — IMX-008 Fiber regression, IMX-012 PHP version consistency, full hosted matrix, docs and release acceptance.
  - [ ] Restore automatic pull-request Release Validation after QA and both analyzers pass; run full release qualification on the final candidate before merge or publication.

Baseline failures: 2,571 Psalm diagnostics per PHP version, PHPStan red, PHP 8.6 caller-owned closure weak-reference failure, PHP 8.4 isolated Fiber +5.42% against 5% budget. No findings marked resolved without verification.

Batch A worker evidence: [Swoole matrix](https://github.com/infocyph/InterMix/actions/runs/46160982701) 5/6 passed; PHP 8.6 Swoole 6.3.0 fails native compilation (removed Zend APIs), before InterMix tests. OpenSwoole 8.6 passed. Historical baseline; native PHP 8.6 extension qualification is deferred by explicit user direction.

Cross-batch review: compilation can publish hybrid artifacts without an attached fallback; candidate validation must not reject legitimate hybrid builds. Runtime loaders retain all fallback checks. Existing hybrid regression remains mandatory.

Hosted QA on 49d6017 exposed two malformed parameter planner files from replacement-string interpolation in the earlier edit and an unlisted Sphinx tracker. Restored both files from the baseline and reapplied the intended changes literally. Both native coroutine extension matrices are explicitly limited to PHP 8.5 by request; PHP 8.6 remains in the core QA/analysis/acceptance matrices. Reverification required.

Native extension matrix correction: Swoole and OpenSwoole both qualify on PHP 8.5 only. PHP 8.6 native extension compatibility remains unverified and is not claimed as supported. No carrier assertions removed. Documentation passed on c896f1e; core PHP 8.5 and 8.6 release regression passed, PHP 8.4 release regression failed budget. Latest-head hosted verification pending.

PHP 8.5 lowest and stable hosted QA on c896f1e: Pest passed; Pint failed only on ParameterResolver method ordering. Reordered private method, made compound type inference honor the effective autowire implementation, and unified environment discovery validation. PHP 8.4 release regression isolated Fiber +11.18% (limit 5%); investigate, no threshold changes.

Batch E initial analyzer correction: 69 source override contracts explicitly annotated from 976ee5c hosted Psalm diagnostics; duplicate benchmark fixture class names isolated. No analysis suppression or baseline added. Hosted verification required; remaining diagnostics not closed. Experiment fixture correction is tracked in [experiment PR #2](https://github.com/infocyph/infbyte-app-experiment/pull/2).

PHP 8.6 memory evidence: 607 passed / 1 failed (original stateless closure test), including all repeated captured-object retention assertions. PHP 8.6 introduced engine-level stateless closure caching (https://wiki.php.net/rfc/closure-optimizations; https://www.php.net/releases/8.6/en.php). Use a capturing caller-owned closure in the original weak-reference regression, preserving the unconditional collection assertion and existing stateless invocation coverage. Reflection retention correction remains; fresh hosted validation pending.

Batch E compiler type contracts: canonical service-plan shape now records optional method parameter names and static dispatch, with explicit PHPStan/Psalm aliases and shared imports in planners/renderers. This avoids divergent plan schemas; hosted analyzer verification pending.

Compiler plan import follow-up plus nullable ownership guards in singleton construction and Runwire scope forwarding. Preserves existing ownership conditions. No broad analyzer workarounds.

6ddd401 hosted evidence: native PHP 8.5 extension matrix, Pest across supported PHP versions, all three release regression jobs, benchmarks and documentation passed. Comment policy/Pint and analyzers remain red. Compiler alias failure traced to Psalm class-string<object> restriction, direct PHPDoc aliases need array shapes for comment-policy compatibility. Corrected native type annotations, unused imports, test narrowing, and nullsafe findings. No suppression or analyzer exclusions. Experiment PR #2 remains separate. Fresh CI required.

Hosted e487f68: native extension tests, all release regressions, benchmarks, documentation and Pest passed; one PHPDoc signature mismatch in StaticFreshInvocationRenderer (corrected in ea5f4d5). Both analyzers remain red: 2,449 Psalm findings, 506 production. Batch E compiler pass adds exact reported escaping exception types to compiler methods and corrects factory/invocation plan imports. Fresh hosted validation required.

Batch E container/internal pass: documented escaping exceptions on the container, builder and scope lifecycle methods using the e487f68 analyzer findings. No scope guard changes; verification pending.

Batch E invocation/resolution pass: documented exact escaping exceptions on invokers, managers, production container and class/scope resolvers, based on e487f68 analyzer evidence. No runtime semantics changed. Hosted QA pending.

Batch E resolver/support pass: documented exact reported escaping exceptions on definition, parameter and property resolution and recipe/configuration support classes; hosted verification pending.

Batch E utility/integration pass: documented escaping exceptions on Fence, Runwire integration, file publication, reflection, Remix and closure serialization. All production files with MissingThrowsDocblock from the e487f68 snapshot have been addressed once; propagation and annotation correctness require fresh hosted validation.

Batch F targeted hardening: remove recursive array visitor closure overhead; validate callable array shape before indexing; guard reflection-cache eviction and bound fallback dispatch; explicit nullable scope handling and macro closure types; strict preload/scan checks. Native extension and performance coverage unchanged. Hosted verification pending.

QA-only phase (user direction): temporarily remove the automatic `pull_request` trigger from `.github/workflows/release-validation.yml` on this PR branch. Keep all release-validation jobs, matrices, budgets, manual dispatch and reusable workflow entry point intact. Security & Standards and Swoole/OpenSwoole checks continue normally. Restore the original pull-request trigger for `main`, `master`, `develop`, `development` after QA and PHPStan/Psalm are green; full Release Validation remains a mandatory release gate. Previously queued release runs may still execute unless cancelled separately.

Hosted 73abf18: native PHP 8.5 scope matrix passed, all Pest jobs passed; QA red on one redundant doc tag and two Rector changes. PHP 8.4 isolated Fiber +5.55% (limit 5%), 8.5/8.6 pass. Psalm 2,447 findings, 288 production MissingThrowsDocblock after propagation; PHPStan remains red. This batch removes the redundant tag, restores reference-safe array_all visitor (Rector's arrow-function suggestion would capture counters by value), reduces environment seed complexity and replaces bound private fallback closure with a protected method via the package-internal access class. Macro private dispatch uses self; public dispatch remains late-static. Hosted verification required.

Batch E fixture overrides (first group): explicitly mark reported actual overrides in benchmark, container test and fixture classes. PHP validates the contracts natively; no analyzer configuration or assertions changed. Fresh verification pending.

Batch E fixture overrides (second group): remaining integration and regression test overrides from 73abf18 annotated (98 total across both groups). Runtime tests unchanged; verification pending.

Batch E closure typing (first group): 48 simple arrow-closure return contracts in container tests, based on exact hosted diagnostics. Nontrivial/multiline closures and ambiguous lines deferred for manual review; test bodies and expectations retained.

Batch E closure typing (second group): 50 simple arrow return contracts in scope, input and static runtime tests. Nontrivial closures remain for manual review; no assertion or fixture behavior changed.

Batch E closure typing (third group): 13 simple arrow return contracts in integration, regression and Remix tests (across all three groups, 111 of 123 test closure diagnostics addressed if all compile; 12 block or ambiguous closures remain for manual review). Fresh hosted verification required.

Batch E compiler/runtime type follow-up: use canonical service-plan shape for cycle traversal, check compound class/interface existence before compatibility checks, use native intersection reflection member list, type lazy tagged resolvers. Environment helper order normalized. Fresh hosted validation pending.

Batch E package-internal test organization (first group): namespace seven focused legacy tests under Infocyph\\InterMix\\Tests\\Container. Package-owned white-box tests belong in the package namespace; public runtime boundaries and @internal markers remain unchanged. Existing fixture imports and test expressions retained. Confirm hosted Pest and analyzers before applying broader namespace migration.

Hosted `a686c93`: [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/46165383505) failed (six QA jobs, three analysis jobs, PHP 8.5 isolated Fiber +9.41% vs 5% budget). PHP 8.6 Pest: 605 passed, three failed due to missing global stdClass imports after test namespace migration; reference integrity reports those same references. Pint flags EnvironmentBindingSnapshot. Corrected the imports and formatting in this recovery commit; no tests or gates weakened. Psalm reports 2,062 errors (398 source, 1,315 tests, 341 benchmarks, eight unmatched by path extraction); PHPStan also fails. Native PHP 8.5 scope matrix passed. Fresh hosted verification pending.

Remaining audit evidence register (EXEC-01/03; no completion claim): CORE/FLOW/TYPE — preserve API and internal ownership, fix analyzer diagnostics and verify both gates; PERF — retain existing 10.1.1 historical budget and add a separate 11.2.1 comparison before attributing regressions; COMPAT/CONFIG — check dependency releases, native PHP 8.5 exception and generated preload; STRUCT/REQUEST — compare dynamic and compiled parameter precedence, inherited/compound types, environment dependency reachability, factory and invocation paths; MEM/OPS — verify scope ownership, reflection retention, cleanup and persistent soak; SEC — verify artifact publication, immutable deployment trust and signed closure size contract; DATA/OBS — verify PSR-6 failures, Runwire/CacheLayer forwarding and bounded diagnostics. All remain pending where not explicitly verified. External experiment PR #2 remains open; no downstream finding closed until consumer evidence exists. Inventory: 113 production PHP files (94 DI), unchanged from 11.2.1; structural review is evidence-driven, not a file-count quota.

Hosted a7fada1: [QA and analysis](https://github.com/infocyph/InterMix/actions/runs/46166071153): six QA jobs, documentation, clean install, all ordinary benchmarks and native PHP 8.5 compatibility green; all three analysis jobs red (Psalm 2,059 diagnostics on PHP 8.6). PHP 8.6 isolated Fiber +11.84% (5% limit); 8.4/8.5 passed. Batch E production exception propagation pass: 80 distinct escaping exception annotations on compiler/container/scope/invoker contracts across 15 files, matched against fresh hosted diagnostics. No code semantics, visibility or detector changes. 3 sites without adjacent docs deferred. Verification pending; no batch closed.

Batch E resolver and manager exception propagation pass: 114 distinct escaping exception annotations across 15 source files, using the a7fada1 hosted diagnostics and disjoint source paths from 88621e0. 15 methods without adjacent docs deferred for explicit review. No public visibility, runtime behavior, detector or assertion changes. Hosted verification pending; earlier queued runs may be superseded by the combined candidate.

Batch E support and integration exception propagation pass: 27 distinct escaping exception annotations across 10 files, using a7fada1 hosted diagnostics on paths untouched by the preceding two propagation commits. This covers compiler support, Fence, Runwire, Remix and serializers. Existing native signatures, visibility and behavior retained. All three propagation commits require combined hosted verification; prior deferred methods remain open.

Batch F reflection and compound-type path review (CORE-01, TYPE-01, STRUCT, MEM): general reflection dispatch now accepts interfaces consistently with the existing class-reflection API; malformed callable arrays remain rejected, and validated callable elements are passed directly without relying on inferred array shape. Dynamic intersection members use the native ReflectionIntersectionType::getTypes() result instead of rebuilding it through a redundant per-member type check. Added regression assertions for interface dispatch and malformed callable arrays. Existing closure retention and cache bounds unchanged; hosted verification pending.

Hosted `6c1073b`: [Security & Standards](https://github.com/infocyph/InterMix/actions/runs/46166600910) — all six QA jobs, all three historical regression jobs, all ordinary benchmarks, documentation and clean install passed; [native carrier compatibility](https://github.com/infocyph/InterMix/actions/runs/46166600573) passed. PHPStan reports 1,000+ findings (display capped); Psalm PHP 8.6 reports 2,179 (276 source, 1,339 tests, 556 benchmarks, eight unmatched). Batch E/F type-boundary correction: represent the guaranteed native intersection member list accurately without per-member hot-path filtering; simplify callable union (all PHP callable forms are strings, arrays or objects), guard bounded cache eviction, preserve nullable singleton construction ownership, and explicitly narrow filesystem iterator/source reads in architecture tests. Existing public callable inputs and assertions retained. No detector changes. Hosted verification pending; Fence late-static construction remains for a separate public-contract review.

Hosted `34464a0`: [QA/analysis](https://github.com/infocyph/InterMix/actions/runs/46167254648) — six QA jobs, all historical regression jobs, ordinary benchmarks, documentation, clean install and native carrier jobs passed. PHPStan no longer reports the intersection return-shape errors, but callable union/eviction and nullable ownership changes exposed other analyzer findings; PHP 8.6 Psalm total 2,181 (277 source, 1,340 tests, 556 benchmarks, eight unmatched). Batch E correction retains the original accepted callable union, explicitly separates the object dispatch, records the non-empty eviction-key invariant and tracks the actual singleton owner object rather than a correlated boolean. Six focused white-box test files moved into the package-owned namespace with global PHP class imports checked; fixture identifiers are local to their files on the baseline, all assertions retained. No visibility/gate changes. Native runtime semantics and analyzer behavior require fresh hosted verification.
