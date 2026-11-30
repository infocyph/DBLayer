# DBLayer production remediation tracker

PR #40; baseline c530bf861d29 (6.1.4). Release version pending compatibility assessment.
[Production feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/dblayer.md) · [PHPForge principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md)

## Execution ledger

- [x] B00: remove PHP matrix override, standalone workflows use PHP 8.6 (04f2f68). Downstream smoke passed; cumulative CI pending.
- [ ] B01: DBL-003 uncertain COMMIT cleanup: guard native transaction inspection and rollback, discard handle, preserve primary/rollback exception; synthetic failure regression added. Hosted CI and native fault/lease evidence pending.
- [ ] B02: DBL-002 qualified single-source projection implemented; exact labels preserved; joins/unions/computed projections require explicit aliases. Five-driver native comparison regression and docs added; hosted CI pending.
- [ ] B03: DBL-001 existing structured withRecursive/unionAll/joinComplexAs path covered by a five-driver tenant/depth/binding regression and raw heuristic negative control; documented safe usage. Hosted execution and consumer migration pending; prefix scope needs separate review.
- [ ] B04: PostgreSQL proxy compatibility: explicit boolean schema_startup=false omits startup search_path only for default public schema, preserving TLS and rejecting custom schema/invalid driver options. DSN regression and docs added; native PgBouncer role/search_path and isolation tests pending. MySQL SHOW via select() is a consumer contract mismatch; native peer trust still requires verification.
- [ ] B05: dependency floors ArrayKit ^5.4, CacheLayer ^4.2, InterMix ^11.3, optional Runwire ^4.0.1 (published tags checked); key runtime interfaces inspected; docs and workflow concurrency/manual dispatch updated; hosted stable/lowest and native integration verification pending. Optional Runwire 3 support is not claimed; release compatibility decision pending.
- [ ] B06+: PHPStan/Psalm queues (50–100 per logical commit, deduplicated); no gate weakening.
- [ ] Structural/hot-path audit, docs, five-driver regressions, persistent-worker and release performance (2% limit).
- [ ] External 334 database consumer tuples; no claim of qualification from library CI alone.

- [ ] B06a: 53 explicit Override attributes at matching declarations in 14 files; baseline PHP 8.6 job 141957588186; no suppressions. Hosted QA/analyzer verification pending.

- [ ] B06b: 46 additional explicit Override attributes in 12 files, same PHP 8.6 evidence; hosted verification pending.

- [ ] B06c: document existing RepositoryQuery where/orderBy delegation and DB monitor facade; 51 baseline UndefinedMagicMethod sites targeted (39 + 9 + 3). Types reflect the actual returned objects; no runtime changes or gate suppression. Hosted analysis pending.

- [ ] B06d: declare existing TableRepository static magic query methods against RepositoryQuery signatures, and known bound-user fixture attributes. Targeted baseline undefined magic method/property sites; no new runtime APIs or changes to policy. Static/instance delete and update remain dual dispatch and need separate analyzer treatment. Hosted verification pending.

- [ ] B06e: 64 baseline missing-throws sites in query payload (24), signed cursor codec (22), and repository definition (18) addressed by precise exception contracts at direct throw and known local propagation boundaries. No logic/gate changes; cumulative analyzer verification pending.

- [ ] B06f: 68 direct missing-throws sites targeted across security config, query internals, schema blueprint, migration runner and relation definition; 53 method contracts (including local propagation). No runtime changes or suppression. At c15aed2 PHP 8.5 analysis: PHPStan 772; Psalm 1197 (job 141968786798); documentation and downstream smoke succeeded. Further analysis and hosted regression pending.

- [ ] B06g: QA at c15aed2 stopped on Pint in QueryBuilder (job 141968786765). Reordered qualifiedResultLabel into private method group and normalized multiline condition; no query behavior changes. Recheck hosted QA. PHP 8.6 analysis at c15aed2 also reported Psalm 1197.

- [ ] B06h: 66 nullable-row diagnostic sites targeted in three repository regression suites using explicit PHPUnit array assertions before offsets (23 checks); existing expected values retained. At 34505c9 PHP 8.6: PHPStan 772, Psalm 1339; newly declared throws exposed propagation paths, so prioritize independent root causes and review propagation rather than blanket annotations. Hosted verification pending. FLOW-02/TYPE: strengthen, never weaken assertions.

- [ ] B06i: 73 internal-access diagnostic sites targeted by placing two white-box library test suites in the existing Infocyph DBLayer test namespace and importing global exception classes. Internal production annotations and visibility unchanged; no external dependency internals bypassed. Hosted verification pending. At 34505c9 five QA jobs passed, sixth still running when checked.

- [ ] B06j: register two declaration-only Linux harness classes in Composer development classmap for PHPStan symbol discovery (23 direct class.notFound sites plus cascades). Declare ext-filter as a runtime requirement for migration validation and ext-pcntl as a development/release-harness suggestion (16 extension diagnostics targeted). No production PCNTL dependency or analyzer scope change. CONFIG/COMPAT/FLOW-02; clean install, Composer normalization, QA and analysis pending.

- [ ] B06k: close Blueprint's local SchemaException propagation graph: 56 observed sites across 46 methods, 64 direct/transitive method contracts. Reviewed call sites against the schema validation helpers; no runtime changes. Cross-class caller propagation and hosted results remain open. FLOW-02/TYPE.

- [ ] B06l: correct global stdClass resolution in namespaced TableRepository dataset; QA at 1903909 failed Reference Integrity and Pest dataset discovery across six cells (job 141977176584). Existing dataset values retained. PHP 8.6 at 1903909: PHPStan 679, Psalm 1127 (job 141977176796); clean install, documentation, smoke and microbenchmarks passed. Hosted retest pending.

- [ ] B06m: remaining 43 baseline nullable-array sites targeted in 11 tests; explicit row/type assertions for nullable expected values, null coalescing only for non-null expected scalar values so missing data still fails. Existing expectations retained. Shared PHPStan offsets also targeted; hosted evidence pending. FLOW-02/TYPE.

- [ ] B06n: regression suite mixed/false resource and PDO results, numeric values, logger record contracts and actual row validation. Preserve database and logging assertions, add explicit failure checks before access; no analyzer changes. Remaining telemetry, rate-limit and event tracking findings handled separately. FLOW-02/TYPE/DATA-02/OBS. Hosted verification pending.

- [ ] B06o: document exact telemetry snapshot/flush result envelope at implementation and facade boundaries; summary count/time types verified against count()/round() and ordered buffers. Remove redundant count coercions in two tests (preserve strict expected values). Cross-suite PHPStan mixed-offset improvements pending analysis; no telemetry runtime changes. OBS/TYPE/FLOW-02.

- [ ] B06p: release-harness test boundary contracts: validate JSON file reads and array envelopes, validate PostgreSQL process environment, type valid comparator fixtures and assert numeric comparison operands. Four test suites plus existing test bootstrap; retain malformed-evidence cases, expected results and performance budgets. Baseline 71834b5: PHPStan 586, Psalm 1087 on all three runtimes; six QA jobs passed; release-performance failed throughput at concurrency 1/2 and p95 at concurrency 2 (job 141983681014). Target 62 mixed-offset diagnostic sites plus related boundary diagnostics, hosted verification pending. FLOW-02/TYPE/PERF.

- [ ] B06q: validate nested relation arrays and numeric aggregate values at test boundaries, narrow repository fixture type, use void constraints, and fail explicitly for unknown mutation cases. Two relation test suites; preserve all expected values and rejection cases. At ae25420 B06p PHP 8.6 hosted analysis: PHPStan 498 (down 88), Psalm 1082 (down 5), 793 other Psalm issues; all six QA jobs, clean install, benchmarks, docs and downstream smoke passed. Job 142010974634. B06q verification pending. FLOW-02/TYPE.

- [ ] B06r: validate observability and database-monitor result boundaries, replace magic Pest property chains with equivalent explicit offset expectations, preserve all snapshot/flush checks and require valid span envelopes. Align DB queryShapeReport PHPDoc with Telemetry's existing shape contract. Three test suites and one facade PHPDoc; no runtime behavior or gate changes. Target approximately 50 related analyzer sites from job 142010974634, cumulative B06q/r hosted verification pending. OBS/TYPE/FLOW-02.

- [ ] B06s: type stream fixture tuple and explicit transaction callback inputs; assert streamed rows, native numeric values, and reflected PDO option arrays before access; retain strict transaction-state and lock assertions. Target 62 of 65 PHPStan sites across four suites (job 142017666465); remaining invalid-configuration dataset typing separate. At c92f509 analysis PHPStan 372, Psalm 1078, 727 other Psalm issues; clean install, microbenchmarks, docs and downstream smoke passed, QA/performance pending when checked. No production or detector changes. FLOW-02/TYPE/DATA/OPS. Hosted verification pending.

- [ ] B06t: target 54 related PHPStan sites from job 142017666465 across migration status/lock identity, InterMix runtime binding and repository evolution suites. Assert real row/consumer/JSON boundaries, type scoped callbacks and known fixture properties, preserve relation/mutation and binding assertions. No production behavior or gate changes. Cumulative hosted verification pending. FLOW-02/TYPE/DATA.

- [ ] B06u: target 51 baseline PHPStan sites across filtering example/parity and advanced query regression suites; use void builder callbacks, validate external filter types, cover disabled filters, require numeric results before conversion and validate decoded example output. Preserve native SQL and expected output assertions. At aaed2e7: PHPStan 262, Psalm 1063, 645 other Psalm issues (job 142021797979); all six QA cells, clean install, microbenchmarks, documentation, downstream smoke and release performance passed (run 46467806499). No runtime library or gate changes. Hosted verification pending. FLOW-02/TYPE/SEC.

- [ ] B06v: address approximately 52 baseline PHPStan diagnostic sites in repository mapping, streaming, relation loading, cast and pooled replica tests. Assert real row/object/aggregate types, preserve DTO and result assertions, retain negative class-name case and redundant API type-contract tests for separate review. No production runtime or gate changes. Hosted verification pending. FLOW-02/TYPE/DATA/OPS.

- [ ] B06w: target 65 baseline PHPStan findings across shared fixture discovery, replication endpoint normalization, pool/lease/stream/lock tests and native database regression boundaries. Preserve independent PDO connectivity probe, fail on invalid result types and retain all expected values. At 445135f: PHPStan 158, Psalm 1053, 611 other Psalm issues (job 142034608521); docs, smoke, clean install and three microbenchmarks passed, QA/performance pending when checked. Test-only changes and no suppression; hosted verification pending. FLOW-02/TYPE/DATA/OPS.

- [ ] B06x: target approximately 45–50 PHPStan sites in executable examples, cache tests, repository contract tests, transaction state assertions, query callbacks, and schema grammar validation. Preserve example outputs and runtime API type checks, retain intentional invalid-resolver and invalid-config tests for separate contract review. No production runtime changes; TableRepository upsert magic-method PHPDoc aligned to column list. Hosted verification pending. B06v six QA jobs subsequently passed. FLOW-02/TYPE/SEC.

- [ ] B06y: continue PHPStan fixture and exception contracts and adjacent Psalm findings; validate string-keyed configuration without discarding values, consolidate native PDO probing, type coroutine results and event payloads, remove duplicate assertions only where equivalent explicit checks already exist. At 71b09d4: PHPStan 51, Psalm 1034, 578 other Psalm issues (job 142039468468), all six QA cells, docs, smoke, clean install and microbenchmarks passed. Intentional negative tests, runtime type assertions and QueryBuilder complexity remain open for separate review. No detector modifications. Hosted verification pending. FLOW-02/TYPE/OPS.

- [ ] B06z: normalize numeric operand types for health checks, percentile interpolation, telemetry, executor timing, monitoring and profiler; remove proven redundant internal casts and test count casts; preserve public boundary coercions, all assertions, output formats and performance thresholds. Target 50 baseline Psalm diagnostic locations or related expressions, hosted verification pending. FLOW-02/TYPE/OBS/PERF.

## Rule evidence

EXEC-01/02/03: scope DBLayer only; preserve public API, query authorization, native semantics and regression thresholds. CORE-01/FLOW-02: fix root causes without suppressions. DATA-01/02, OPS-01/02/05: uncertain transaction cleanup and resource state; verify synthetic and native failures, durable effects, no replay and lease isolation. COMPAT-01: PHPForge defaults and 8.6 standalone workflows. STRUCT-01/03/05/11, PERF-01/03/07: pending full source/measurement review. All other applicable rule families pending detailed audit. No merge, release or external repository edits authorized.
