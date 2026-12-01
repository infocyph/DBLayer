# DBLayer production remediation tracker

PR #40; baseline c530bf861d29 (6.1.4). Release version pending compatibility assessment.
[Production feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/dblayer.md) · [PHPForge principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md)

## Current status — 2026-12-01

**Latest implementation batch:** B08b. **Release status:** not qualified. Historical entries below describe evidence available when their batches were committed; this section supersedes stale pending-status statements. A checked implementation entry means its changes are pushed, not that every targeted finding is eliminated or that release gates passed. Release gates remain separately tracked.

**Current checkpoint:** B07cf (`f601e87`) hosted PHP 8.6: PHPStan PASS, Psalm 18 errors (17 SQL, one SSRF), 485 other issues ([analysis](https://github.com/infocyph/DBLayer/actions/runs/46613015891/job/142522897553)); all six QA cells, clean install, benchmarks, docs and smoke passed. Release performance failed at concurrency 2 (+5.795% median matched-pair RPS regression versus 2%); concurrency 1/4 improved 13.325%/12.374%. Soak skipped after budget failure ([performance](https://github.com/infocyph/DBLayer/actions/runs/46613014867)). Prior B07bz full release qualification passed; latest head not qualified. B07cg removes duplicate payload normalization and redundant query-comment scalar normalization. Hosted verification pending; no budget change.

**Latest hosted checkpoint:** B07ci (`b2f012c`): PHPStan 1, Psalm 24 (17 SQL, one SSRF, six type/exception diagnostics), 483 other issues. All three analyzer jobs and all six QA cells failed (QA: Pint `ordered_class_elements` in AbstractSqlCompiler). Clean install, all three microbenchmarks, docs and downstream smoke passed. [Analysis](https://github.com/infocyph/DBLayer/actions/runs/46616175505/job/142533861424) · [QA](https://github.com/infocyph/DBLayer/actions/runs/46616175505/job/142533861254). B07cj targets these nonsecurity regressions; fresh hosted verification required.

**Latest hosted checkpoint:** B07cj (`cb9d93f`): PHPStan 0, Psalm 18 (17 SQL and one SSRF), 483 other issues; all six QA cells, clean install, all microbenchmarks, docs and smoke passed. [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46617191481/job/142537315987). B07ck separates predicate row validation from the value-returning generic normalization boundary; fresh hosted verification pending.

### Hosted evidence

| Implementation checkpoint | PHPStan | Psalm errors | Other Psalm issues | Evidence |
| --- | ---: | ---: | ---: | --- |
| B06o `71834b5` | 586 | 1087 | 889 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46457287312/job/141983802801) |
| B06p `ae25420` | 498 | 1082 | 793 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46464923927/job/142010974634) |
| B06r `c92f509` | 372 | 1078 | 727 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46466653323/job/142017666465) |
| B06t `aaed2e7` | 262 | 1063 | 645 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46467807087/job/142021797979) |
| B06v `445135f` | 158 | 1053 | 611 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46471424005/job/142034608521) |
| B06w `5d165d5` | 93 | 1045 | 587 | [PHP 8.6 job 142037671852](https://github.com/infocyph/DBLayer/actions/jobs/142037671852) |
| B06x `71b09d4` | 51 | 1034 | 578 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46472805484/job/142039468468) |
| B06y `f76637c` | 33 | 1017 | 571 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46474409208/job/142044670864) |
| B06z `4dab3e5` | 33 | 966 | 571 | [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/46474843870/job/142046703526) |

Latest verified reduction since B06o: PHPStan 549 (93.7%); Psalm errors 150. B07b: 37 PHPStan / 937 Psalm / 571 other issues, [analysis](https://github.com/infocyph/DBLayer/actions/runs/46476114699/job/142051232039). Counts are analyzer output, not a count of independently verified fixes.

- B06z documentation and downstream smoke succeeded; clean installation succeeded. Analysis, six functional QA cells, three microbenchmarks and [release performance](https://github.com/infocyph/DBLayer/actions/runs/46474843329) were running at the evidence snapshot.
- Last completed full functional QA: B06x, all six stable/lowest PHP 8.4/8.5/8.6 cells passed; clean install, benchmarks, docs and downstream smoke passed. B06y QA cancelled on supersession, not a pass or functional failure.
- Last confirmed full release-performance pass: [B06t](https://github.com/infocyph/DBLayer/actions/runs/46467806499). B06x release performance cancelled; B06z modifies runtime paths and requires fresh qualification. No budget change.

### Remaining gates / execution queue

- [ ] Retain PHPStan green (PHP 8.6 verified at B07bc; cumulative hosted matrix verification pending); retain intentional invalid-input and runtime contract tests; reduce QueryBuilder complexity without public API break.
- [ ] Finish Psalm in 50–100-site logical batches: independent type/operand/contract defects, then actual exception propagation; remeasure after every batch. Do not treat estimated targets as resolved.
- [ ] Resolve and qualify DBL-001 recursive CTE prefix/consumer migration, DBL-002 projection contract, DBL-003 native uncertain-commit/lease, proxy session/transaction and TLS evidence; DBL-004 native regression breadth; DBL-005 Foundation-owned issues remain outside scope.
- [ ] Complete PHPForge structural/reduction, hot-path and documentation audit.
- [ ] Latest-head hosted QA, analysis, security report, release performance and sustained-worker qualification; keep 2% limit and native five-driver coverage.
- [ ] External 334 database consumer tuples and integrated consumers; assess compatibility and release version. No automatic merge or release.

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

- [x] B06a: 53 explicit Override attributes at matching declarations in 14 files; baseline PHP 8.6 job 141957588186; no suppressions. Hosted QA/analyzer verification pending.

- [x] B06b: 46 additional explicit Override attributes in 12 files, same PHP 8.6 evidence; hosted verification pending.

- [x] B06c: document existing RepositoryQuery where/orderBy delegation and DB monitor facade; 51 baseline UndefinedMagicMethod sites targeted (39 + 9 + 3). Types reflect the actual returned objects; no runtime changes or gate suppression. Hosted analysis pending.

- [x] B06d: declare existing TableRepository static magic query methods against RepositoryQuery signatures, and known bound-user fixture attributes. Targeted baseline undefined magic method/property sites; no new runtime APIs or changes to policy. Static/instance delete and update remain dual dispatch and need separate analyzer treatment. Hosted verification pending.

- [x] B06e: 64 baseline missing-throws sites in query payload (24), signed cursor codec (22), and repository definition (18) addressed by precise exception contracts at direct throw and known local propagation boundaries. No logic/gate changes; cumulative analyzer verification pending.

- [x] B06f: 68 direct missing-throws sites targeted across security config, query internals, schema blueprint, migration runner and relation definition; 53 method contracts (including local propagation). No runtime changes or suppression. At c15aed2 PHP 8.5 analysis: PHPStan 772; Psalm 1197 (job 141968786798); documentation and downstream smoke succeeded. Further analysis and hosted regression pending.

- [x] B06g: QA at c15aed2 stopped on Pint in QueryBuilder (job 141968786765). Reordered qualifiedResultLabel into private method group and normalized multiline condition; no query behavior changes. Recheck hosted QA. PHP 8.6 analysis at c15aed2 also reported Psalm 1197.

- [x] B06h: 66 nullable-row diagnostic sites targeted in three repository regression suites using explicit PHPUnit array assertions before offsets (23 checks); existing expected values retained. At 34505c9 PHP 8.6: PHPStan 772, Psalm 1339; newly declared throws exposed propagation paths, so prioritize independent root causes and review propagation rather than blanket annotations. Hosted verification pending. FLOW-02/TYPE: strengthen, never weaken assertions.

- [x] B06i: 73 internal-access diagnostic sites targeted by placing two white-box library test suites in the existing Infocyph DBLayer test namespace and importing global exception classes. Internal production annotations and visibility unchanged; no external dependency internals bypassed. Hosted verification pending. At 34505c9 five QA jobs passed, sixth still running when checked.

- [x] B06j: register two declaration-only Linux harness classes in Composer development classmap for PHPStan symbol discovery (23 direct class.notFound sites plus cascades). Declare ext-filter as a runtime requirement for migration validation and ext-pcntl as a development/release-harness suggestion (16 extension diagnostics targeted). No production PCNTL dependency or analyzer scope change. CONFIG/COMPAT/FLOW-02; clean install, Composer normalization, QA and analysis pending.

- [x] B06k: close Blueprint's local SchemaException propagation graph: 56 observed sites across 46 methods, 64 direct/transitive method contracts. Reviewed call sites against the schema validation helpers; no runtime changes. Cross-class caller propagation and hosted results remain open. FLOW-02/TYPE.

- [x] B06l: correct global stdClass resolution in namespaced TableRepository dataset; QA at 1903909 failed Reference Integrity and Pest dataset discovery across six cells (job 141977176584). Existing dataset values retained. PHP 8.6 at 1903909: PHPStan 679, Psalm 1127 (job 141977176796); clean install, documentation, smoke and microbenchmarks passed. Hosted retest pending.

- [x] B06m: remaining 43 baseline nullable-array sites targeted in 11 tests; explicit row/type assertions for nullable expected values, null coalescing only for non-null expected scalar values so missing data still fails. Existing expectations retained. Shared PHPStan offsets also targeted; hosted evidence pending. FLOW-02/TYPE.

- [x] B06n: regression suite mixed/false resource and PDO results, numeric values, logger record contracts and actual row validation. Preserve database and logging assertions, add explicit failure checks before access; no analyzer changes. Remaining telemetry, rate-limit and event tracking findings handled separately. FLOW-02/TYPE/DATA-02/OBS. Hosted verification pending.

- [x] B06o: document exact telemetry snapshot/flush result envelope at implementation and facade boundaries; summary count/time types verified against count()/round() and ordered buffers. Remove redundant count coercions in two tests (preserve strict expected values). Cross-suite PHPStan mixed-offset improvements pending analysis; no telemetry runtime changes. OBS/TYPE/FLOW-02.

- [x] B06p: release-harness test boundary contracts: validate JSON file reads and array envelopes, validate PostgreSQL process environment, type valid comparator fixtures and assert numeric comparison operands. Four test suites plus existing test bootstrap; retain malformed-evidence cases, expected results and performance budgets. Baseline 71834b5: PHPStan 586, Psalm 1087 on all three runtimes; six QA jobs passed; release-performance failed throughput at concurrency 1/2 and p95 at concurrency 2 (job 141983681014). Target 62 mixed-offset diagnostic sites plus related boundary diagnostics, hosted verification pending. FLOW-02/TYPE/PERF.

- [x] B06q: validate nested relation arrays and numeric aggregate values at test boundaries, narrow repository fixture type, use void constraints, and fail explicitly for unknown mutation cases. Two relation test suites; preserve all expected values and rejection cases. At ae25420 B06p PHP 8.6 hosted analysis: PHPStan 498 (down 88), Psalm 1082 (down 5), 793 other Psalm issues; all six QA jobs, clean install, benchmarks, docs and downstream smoke passed. Job 142010974634. B06q verification pending. FLOW-02/TYPE.

- [x] B06r: validate observability and database-monitor result boundaries, replace magic Pest property chains with equivalent explicit offset expectations, preserve all snapshot/flush checks and require valid span envelopes. Align DB queryShapeReport PHPDoc with Telemetry's existing shape contract. Three test suites and one facade PHPDoc; no runtime behavior or gate changes. Target approximately 50 related analyzer sites from job 142010974634, cumulative B06q/r hosted verification pending. OBS/TYPE/FLOW-02.

- [x] B06s: type stream fixture tuple and explicit transaction callback inputs; assert streamed rows, native numeric values, and reflected PDO option arrays before access; retain strict transaction-state and lock assertions. Target 62 of 65 PHPStan sites across four suites (job 142017666465); remaining invalid-configuration dataset typing separate. At c92f509 analysis PHPStan 372, Psalm 1078, 727 other Psalm issues; clean install, microbenchmarks, docs and downstream smoke passed, QA/performance pending when checked. No production or detector changes. FLOW-02/TYPE/DATA/OPS. Hosted verification pending.

- [x] B06t: target 54 related PHPStan sites from job 142017666465 across migration status/lock identity, InterMix runtime binding and repository evolution suites. Assert real row/consumer/JSON boundaries, type scoped callbacks and known fixture properties, preserve relation/mutation and binding assertions. No production behavior or gate changes. Cumulative hosted verification pending. FLOW-02/TYPE/DATA.

- [x] B06u: target 51 baseline PHPStan sites across filtering example/parity and advanced query regression suites; use void builder callbacks, validate external filter types, cover disabled filters, require numeric results before conversion and validate decoded example output. Preserve native SQL and expected output assertions. At aaed2e7: PHPStan 262, Psalm 1063, 645 other Psalm issues (job 142021797979); all six QA cells, clean install, microbenchmarks, documentation, downstream smoke and release performance passed (run 46467806499). No runtime library or gate changes. Hosted verification pending. FLOW-02/TYPE/SEC.

- [x] B06v: address approximately 52 baseline PHPStan diagnostic sites in repository mapping, streaming, relation loading, cast and pooled replica tests. Assert real row/object/aggregate types, preserve DTO and result assertions, retain negative class-name case and redundant API type-contract tests for separate review. No production runtime or gate changes. Hosted verification pending. FLOW-02/TYPE/DATA/OPS.

- [x] B06w: target 65 baseline PHPStan findings across shared fixture discovery, replication endpoint normalization, pool/lease/stream/lock tests and native database regression boundaries. Preserve independent PDO connectivity probe, fail on invalid result types and retain all expected values. At 445135f: PHPStan 158, Psalm 1053, 611 other Psalm issues (job 142034608521); docs, smoke, clean install and three microbenchmarks passed, QA/performance pending when checked. Test-only changes and no suppression; hosted verification pending. FLOW-02/TYPE/DATA/OPS.

- [x] B06x: target approximately 45–50 PHPStan sites in executable examples, cache tests, repository contract tests, transaction state assertions, query callbacks, and schema grammar validation. Preserve example outputs and runtime API type checks, retain intentional invalid-resolver and invalid-config tests for separate contract review. No production runtime changes; TableRepository upsert magic-method PHPDoc aligned to column list. Hosted verification pending. B06v six QA jobs subsequently passed. FLOW-02/TYPE/SEC.

- [x] B06y: continue PHPStan fixture and exception contracts and adjacent Psalm findings; validate string-keyed configuration without discarding values, consolidate native PDO probing, type coroutine results and event payloads, remove duplicate assertions only where equivalent explicit checks already exist. At 71b09d4: PHPStan 51, Psalm 1034, 578 other Psalm issues (job 142039468468), all six QA cells, docs, smoke, clean install and microbenchmarks passed. Intentional negative tests, runtime type assertions and QueryBuilder complexity remain open for separate review. No detector modifications. Hosted verification pending. FLOW-02/TYPE/OPS.

- [x] B06z: normalize numeric operand types for health checks, percentile interpolation, telemetry, executor timing, monitoring and profiler; remove proven redundant internal casts and test count casts; preserve public boundary coercions, all assertions, output formats and performance thresholds. Target 50 baseline Psalm diagnostic locations or related expressions, hosted verification pending. FLOW-02/TYPE/OBS/PERF.

- [x] B07a: release CLI parsing rejects invalid/repeated numeric options and explicit getenv/false handling; retain performance budgets and workload defaults. Namespace actual white-box Runwire/stream tests in existing test namespace, preserve provider identity, clarify typed coroutine results and event accumulation. Target approximately 65 baseline PHPStan/Psalm sites; B06z PHPStan 33, Psalm 966 (51 fewer), clean install and benchmarks passed; QA cancelled on supersession. New hosted evidence pending. FLOW-02/TYPE/OPS/PERF.

- [x] B07b: document the precise QueryBuilder validation and payload-construction exception contracts. Reviewed 69 reported MissingThrowsDocblock sites against direct throw expressions and validation/helper calls; propagate QueryException through existing convenience aliases and aggregate entry point, and LogicException through the four payload mutation constructors. 61 declarations updated; no runtime changes or blanket Throwable annotations. Cross-class caller propagation and hosted verification remain open. FLOW-02/TYPE.

- [x] B07c: recover overnight QA: five explicit string casts conflict with RemoveConcatAutocastRector in three production files; use equivalent sprintf formatting, preserve trace ID inputs and existing thresholds. Correct stream void callback bodies, coroutine identifier narrowing and typed event collection. At d3916f6: PHPStan 37, Psalm 937, 571 other issues (job 142051232039); release performance passed (46476113966), docs/smoke/clean install/benchmarks passed; all six QA cells failed Rector after Pest passed (job 142051232342). This is a small regression-recovery batch, not a 50–100-site remediation claim. Hosted verification pending.

- [x] B07d: document 57 baseline MissingThrowsDocblock sites across migration runner (15), schema grammar (13), column compiler (9), schema manager (8) and relation factory (12), plus verified local callers. 47 method declarations updated. Preserve actual migration callback/cleanup Throwable propagation; explicit schema and relation exceptions only elsewhere. No runtime behavior or quality gate changes. Hosted verification pending.

- [x] B07e: review 77 benchmark MissingThrowsDocblock sites (DBLayerBench 63, DBLayerCompilerBench 14), document explicit database/schema/payload exceptions at benchmark entry points and actual local setup/wrapper propagation (43 declarations); Throwable retained only where transaction/lazy dependency contracts propagate it. Fix remaining stream cancellation callback void contract without changing assertion. At 234c9a9: PHPStan 27, Psalm 935, 571 other issues ([analysis](https://github.com/infocyph/DBLayer/actions/runs/46562262387/job/142352828679)); clean install, docs, smoke, benchmarks green, QA/performance pending at snapshot. No workload, budget or analyzer changes. Hosted verification pending. FLOW-02/TYPE/PERF.

- [x] B07f: review 90 reported exception sites across release soak (42), host workload (31) and comparator (17); document direct CLI, workload correctness, evidence parsing, coroutine and validation exceptions and actual local propagation (34 declarations). Preserve uncaught failure semantics, exact workload and comparison budgets; no runtime changes. Hosted verification pending. FLOW-02/TYPE/PERF/OPS.

## Rule evidence

EXEC-01/02/03: scope DBLayer only; preserve public API, query authorization, native semantics and regression thresholds. CORE-01/FLOW-02: fix root causes without suppressions. DATA-01/02, OPS-01/02/05: uncertain transaction cleanup and resource state; verify synthetic and native failures, durable effects, no replay and lease isolation. COMPAT-01: PHPForge defaults and 8.6 standalone workflows. STRUCT-01/03/05/11, PERF-01/03/07: pending full source/measurement review. All other applicable rule families pending detailed audit. No merge, release or external repository edits authorized.

- [x] B07g: target all 26 B07f PHPStan findings. Preserve runtime type assertions via a shared test boundary and preserve deliberately malformed input tests through reflection invocation. Move cohesive pluck/qualified-label behavior to existing QueryBuilderResults (no new production types or intended behavior change). Hosted complexity, analysis, formatting, QA and performance verification pending.

- [x] B07h: 65 B07g exception propagation sites across 43 existing repository, keyset and table-repository method contracts. Exact reported exceptions only; no catches, suppressions, or runtime changes. Hosted verification pending; newly exposed callers remain in queue.

- [x] B07h-fix: correct Pint ordered_class_elements in QueryBuilderResults, as reported by all six B07g QA cells. Method body unchanged. Hosted rerun pending.

- [x] B07i: 67 B07g exception propagation sites across 48 connection, pooling, Runwire and transaction method contracts. Exact reported exceptions only; no runtime or retry-policy changes. Hosted verification pending.

- [x] B07j: 70 B07g exception propagation sites across 51 facade, executor, builder compilation and relation method contracts. Exact reported exceptions only; no runtime changes. Hosted verification pending.

- [x] B07k: 86 reported exception sites across 62 repository, model binding and mutation method declarations; also document the explicit RecordNotFoundException thrown by fromBoundValue, and the QueryException propagated by upsert, restoring the two dead-catch contracts without removing the regression checks. Exact types only; no runtime changes. Hosted verification pending.

- [x] B07l: focused non-exception correction: remove invalid Fiber generic annotation, correct nullable compiler class contract, explicit float operands for timing and pool statistics, and remove two redundant sample-size casts from normalized health configuration. Nine reported findings targeted (including two Fiber and two compiler diagnostics). Preserve externally supplied pool/payload/callback normalization pending contract review. No budget changes. Hosted verification pending.

- [x] B07m: 66 B07j reported exception sites across 42 connection configuration, native transaction, streaming, Runwire binding, replica selection and connection operation method declarations. Preserve retry, cancellation, transaction and resource lifecycle behavior. Exact exception propagation only; no runtime edits in this batch. Hosted verification pending.

- [x] B07n: 72 B07j reported exception sites across 38 relation loading, filtering, aggregation, through-relation and one-of-many method declarations. Preserve actual query, connection and argument exception propagation; no relation or scope changes. Hosted verification pending.

- [x] B07o: 88 reported repository mutation/model/read exception sites across 50 method contracts; restore PHPStan-specific Fiber generic arity without changing Psalm's distinct native Fiber signature or runtime behavior. CORE-01/TYPE/COMPAT: preserve public signatures, actual exception propagation and transaction/tenant semantics. FLOW-02: no suppression or scanner changes. PERF-01: 2% gate unchanged; previous performance failure explicitly tracked. Hosted verification pending.

- [x] B07p: 62 additional exception sites across 36 relation, cache, keyset, driver and event contracts; 19 non-exception diagnostic targets (explicit numeric operands, strict listener condition, variadic callback types, redundant local annotations and always-throwing driver method documentation). Preserve native signatures and semantics; no scanner, dependency, retry, cache identity or budget changes. CORE-01/TYPE/COMPAT/SEC: exact runtime contracts. FLOW-02: hosted verification pending; PERF-01: matched workload gate unchanged.

- [x] B07q: 68 exception propagation sites across 46 facade, migration ledger, query executor, builder and result method contracts. Actual reported exception types only, including the operation-level boundaries of upsert and streaming. CORE-01/TYPE/COMPAT/DATA: preserve public signatures, cache invalidation, transaction and query behavior; no runtime changes. FLOW-02: no exemptions or broadened scanner exclusions. PERF-01: prior 3.63% concurrency-1 regression remains open; no budget changes. Hosted verification pending.

- [x] B07r: 89 exception sites across 45 relation projection, pruning, SQL Server binding/compiler and schema method contracts, from verified B07o hosted diagnostics. No runtime changes or contract weakening. CORE-01/TYPE/COMPAT/DATA: preserve scope, native driver behavior and explicit failure semantics; FLOW-02: no suppression; PERF-01: keep matched budget and record prior failure. B07o PHPStan green all three versions; Psalm 875. Hosted verification of B07r pending.

- [x] B07s: 88 reported exception sites across 53 connection, streaming, query and repository method contracts; 13 non-exception diagnostic targets. Align Collection annotations with actual non-generic ArrayKit 5.4.0 declaration; LazyCollection key type matches explicit nonnegative counter; document validated nonempty cursor/replica/regex preconditions and distinct Fiber analyzer signatures. CORE-01/TYPE/COMPAT: preserve runtime behavior, API and failure semantics. FLOW-02: no suppression. PERF-01: no benchmark or budget changes. Hosted verification pending; do not claim reduction from target counts.

- [x] B07t: restore explicit TransactionException propagation through manager and connection; preserve uncertain-COMMIT regression catch and cleanup assertions. Correct reported QA failures: remove redundant Collection return tags, incompatible never PHPDoc tags (native signatures unchanged), redundant string cast and temporary variable. Exact source contracts and hosted Rector evidence used; no suppression, runtime policy, workload or budget changes. Hosted verification pending; remaining Pint details to be rechecked.

- [x] B07u: review 90 B07t reported exception propagation sites across 38 existing method contracts in connection, streaming, configuration and transaction subsystems. Explicit exceptions from the reported call expressions only; callback/driver failure boundaries preserve their actual Throwable propagation. No runtime, retry, pool, transaction, analyzer or performance-policy changes. Hosted verification pending; newly exposed caller contracts remain in queue.

- [x] B07v: review 79 B07t reported exception sites across 42 query builder, result, repository and executor method contracts. Exact reported exceptions at the inspected call expressions; preserve query/cache invalidation, transaction and streaming behavior. No runtime changes or analyzer overrides. Hosted verification pending.

- [x] B07w: review 80 B07t reported exception sites across 52 relation loaders, repository queries, aggregate/filter/mutation and through-relation contracts. Document the reported exceptions from inspected call sites; no runtime or quality-gate changes. Hosted verification pending.

- [x] B07x: inspect 74 B07t reported exception sites across 26 lifecycle and DBLayer benchmark methods. Document the reported exceptions from inspected operations without changing benchmark workload, fixtures, execution or thresholds. Hosted verification pending.

- [x] B07y: review 62 B07t reported exception sites across 21 hosted release workload, resource measurement, readiness barrier and Runwire soak methods. Document exact reported exceptions from inspected operations; preserve all assertions, process barriers, measurement and performance budgets. Hosted verification pending.

- [x] B07z: review 61 B07t reported exception sites across 34 schema, migration, seed, compiler and SQL binding methods. Document exceptions from inspected direct throws and call sites; preserve driver behavior, migrations, SQL security and cache invalidation. Hosted verification pending.

- [x] B07aa: document six exact exception types in each of the two named relation integration fixture helpers, covering 74 reported B07z call sites. Test schemas, data, expectations, negative controls and all runtime behavior remain unchanged. Hosted verification pending.

- [x] B07ab: document exact reported exception boundaries in 10 named prefix, seeder and repository relation fixture methods (62 B07z diagnostic sites). Leave nested anonymous fixture methods for separate inspection; preserve all assertions and runtime behavior. Hosted verification pending.

- [x] B07ac: reviewed 84 B07ab exception sites across 52 existing query builder, join, query result and repository methods; document exact reported call-site exceptions. No runtime changes, suppressions, or performance budget changes. Hosted verification pending.

- [x] B07ad: review 76 B07ab exception sites across 38 existing schema, migration, facade, connection, transaction, streaming and table mutation method contracts. Preserve callback and native operation exception propagation, public signatures and runtime behavior. No runtime, analyzer or performance budget changes. Hosted verification pending.

- [x] B07ae: review 59 B07ab exception sites across 24 existing benchmark and release harness method contracts. Preserve exact workloads, resource checks, process synchronization, failure handling and matched comparison budgets. No runtime or quality-gate changes. Hosted verification pending.

- [x] B07af: review 98 B07ab exception sites across 15 named seeder overrides, relation declarations, Runwire and statement cleanup fixture helpers. Retain all assertions and negative controls; no runtime or gate changes. Hosted verification pending.

- [x] B07ag: review 63 B07ab exception sites across 14 existing connection, keyset, container binding, migration and workflow fixture contracts, including shared Pest helpers. Preserve fixture behavior, strict input validation, and all assertions. No runtime or gate changes. Hosted verification pending.

- [x] B07ah: review 54 B07ab exception sites across 37 repository relation, query executor, model and retry operation contracts. No runtime, API, retry policy or benchmark changes; preserve exact reported exceptions. Hosted verification pending.

- [x] B07ai: 36 additional baseline exception sites across 11 fixture and process helper contracts; merge 8 duplicate relation override PHPDoc blocks from B07af, preserving return shapes and exception contracts (36 previously targeted sites, not counted twice). No runtime or test assertion changes. Hosted verification pending.

- [x] B07aj: target 34 independent B07ag diagnostic sites across 12 regression suites: explicit nullable-result boundaries, numeric time operands, reflection callback return contracts, JSON encoding assertions, strict cleanup checks and Fiber resume assertions. Preserve all expected values and deliberate malformed-payload tests; no production runtime or gate changes. Smaller coherent corrective batch; hosted verification pending.

- [x] B07ak: review 85 B07ai exception sites across 45 existing executor, fluent repository and repository result/mutation contracts. Document actual propagated security, cancellation, connection and callback/driver exceptions at the inspected call boundaries; no runtime or gate changes. Hosted verification pending.

- [x] B07al: review 72 B07ai exception sites across 33 benchmark and release worker method contracts. Preserve all workload behavior, native checks, measurement configuration and budget enforcement. No runtime or gate changes. Hosted verification pending.

- [x] B07am: review 62 B07ai exception sites across 31 schema, migration, query builder and repository mutation/reload contracts. Preserve all execution semantics and error propagation; no runtime or gate changes. Hosted verification pending.

- [x] B07an: review 54 B07ai exception sites across 43 facade, native transaction, connection and relation loading/filtering contracts. No runtime behavior, retry, query scope or gate changes; preserve precise validation failures and error propagation. Hosted verification pending.

- [x] B07ao: review 58 B07an exception diagnostic sites across 33 query builder, result and repository query contracts; document exact propagated exceptions at inspected calls, including security, cancellation and callback/driver failure boundaries. Restore explicit PDOStatement assertions and numeric result validation in SQLite timeout regression, preserving expected values (both PHPStan failures targeted). CORE-01/TYPE/DATA/FLOW-02: no runtime API, policy, assertion or gate weakening. Hosted verification pending.

- [x] B07ap: review 54 B07an exception diagnostic sites across 44 existing repository, relation loader/filter/aggregation and mutation contracts. Exact reported call-site exceptions only; preserve query scope, public APIs, relation semantics and callback failures. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07aq: review 75 B07ap exception diagnostic sites across 36 repository, fluent query and table mutation method contracts. Exact reported security, cancellation, connection and callback/driver propagation only; retain public API, query scope and mutation semantics. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07ar: review 64 B07ap exception diagnostic sites across 28 existing benchmark, runtime lifecycle and migration ledger methods. Record reported propagated exceptions; preserve migration behavior, benchmark workload and measurements. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07as: review 68 B07ap exception diagnostic sites across 9 integration fixture and migration/seeder override contracts. Preserve test execution, assertions, fixtures and public behavior; document reported exceptions only. CORE-01/TYPE/DATA/FLOW-02: no suppression or gate changes. Hosted verification pending.

- [x] B07at: review 58 B07ap exception diagnostic sites across 30 query execution, keyset pagination, result and relation-loading contracts. Document exact propagated exceptions; preserve query scope, cache and cursor semantics. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07au: review 51 B07ap exception diagnostic sites across 17 existing repository, keyset, migration and shared test-fixture contracts. Document precise reported exceptions at inspected calls and preserve existing return shapes, fixtures, assertions and negative controls. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07av: review 50 B07ap exception diagnostic sites across 25 relation/aggregate/lifecycle and executable example method contracts. Document exact reported propagated exceptions and direct validation throws; deduplicate identical exception types per method. Preserve example behavior, relation semantics, assertions and lifecycle callbacks. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07aw: review 50 B07ap exception diagnostic sites across 36 connection, driver, security, monitoring, transaction, cache identity and release workload method contracts. Document precise reported validation and execution exceptions at inspected sites; preserve lifecycle, retry, TLS, security, cache and measurement semantics. CORE-01/TYPE/DATA/SEC/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07ax: review remaining 63 B07ap MissingThrowsDocblock sites across 55 existing driver, event, schema, migration, repository, release harness and test fixture contracts. Preserve all direct failure semantics, public signatures and deliberate uncertain-COMMIT negative controls. CORE-01/TYPE/DATA/SEC/FLOW-02: no runtime or gate changes. All 479 exception diagnostic sites from B07ap now targeted across B07aq–B07ax, not claimed resolved. Fresh hosted analysis required before continuing; independent type and security findings remain open.

- [x] B07ay: review 67 B07ax exception sites across 14 existing mutation facade and table repository contracts. Restore precise exceptions for TableQueryRepository::updateOrCreate from the inspected first/create/update/find/parent call paths; retain facade exceptions and target both PHPStan unused-throws regressions at their cause. Preserve all mutation semantics and public signatures. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07az: review 68 B07ax exception sites across 32 existing native driver monitor and scalar helper contracts. Record precise connection and argument exceptions propagated by the inspected query/serverVersion calls, preserving monitoring SQL, driver behavior and result shapes. CORE-01/TYPE/DATA/OBS/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07ba: review 67 B07ax exception sites across 40 existing repository query, pagination, mutation, model and lifecycle contracts. Record exact propagated validation, security, cancellation and callback/driver failures at inspected call sites. Preserve public signatures, scope, callbacks, transaction ordering and all runtime behavior. CORE-01/TYPE/DATA/FLOW-02: no gate changes. Hosted verification pending.

- [x] B07bb: review 50 B07ax exception sites across 35 existing schema dialect, column/compiler and native driver validation contracts. Record exact schema identifier and configuration validation exceptions and unsupported operation failures; preserve all SQL, TLS, configuration behavior and public signatures. CORE-01/TYPE/DATA/SEC/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07bc: review 53 B07ax exception sites across 26 existing query builder, relation selection/aggregation/filtering and benchmark contracts. Record precise reported propagated exceptions; preserve query scope, cache behavior, benchmark workload, measurements and all public signatures. CORE-01/TYPE/DATA/FLOW-02: no runtime or gate changes. Hosted verification pending.

- [x] B07bd: review 52 B07bc exception diagnostic sites across 25 repository read, mutation, pagination and through-relation contracts. Record exact propagated exceptions at inspected calls; preserve public signatures, scope, assertions and runtime behavior. CORE-01/TYPE/DATA/FLOW-02: no runtime or quality-gate changes. Hosted verification pending.

- [x] B07be: review 50 B07bc exception diagnostic sites across 24 existing monitor, schema, driver, relation, migration and query contracts. Record exact propagated exceptions at inspected calls; preserve SQL, driver validation, query scope, migration ordering and runtime behavior. CORE-01/TYPE/DATA/SEC/FLOW-02: no runtime or quality-gate changes. Hosted verification pending.

- [x] B07bf: review remaining 44 B07bc MissingThrowsDocblock diagnostic sites across 34 existing runtime, repository, driver, fixture and benchmark contracts. Record precise propagated exceptions at inspected calls. Address six independent reported type/contract diagnostic instances: redundant native wait-status check (two reports), two redundant example casts, explicit aggregate result array assertion, and redundant example-parity connection annotation. Preserve public signatures, SQL, workload semantics, all assertions and quality gates. CORE-01/TYPE/DATA/SEC/FLOW-02: no suppression or gate relaxation. All 146 B07bc exception diagnostic instances targeted across B07bd–B07bf; do not count these as resolved until fresh hosted analysis completes.

- [x] B07bg: immediate correction for B07bf release-evidence PHPStan regression (two mixed native wait-status arguments). Preserve the original fail-closed worker exit classification by validating the mixed PCNTL output at a private typed boundary, rather than weakening either analyzer or assuming an invalid status is successful. No workload, thresholds, public contracts or gate changes. Smaller corrective commit justified by the observed failing release preflight; fresh hosted verification pending.

- [x] B07bh: review all 78 B07bf MissingThrowsDocblock diagnostic instances across 44 existing connection, migration, query, repository, relation, schema and logging contracts. Record exact propagated exceptions at inspected calls; preserve all public signatures, SQL, behavior and quality gates. CORE-01/TYPE/DATA/SEC/FLOW-02: no runtime or gate changes. Cumulative hosted verification pending.

- [x] B07bi: correct five blank lines separating method docblocks from declarations in SchemaGrammar, the exact Pint failure at B07bh. No behavior, contract, test or gate changes. Hosted verification pending.

- [x] B07bj: review all 51 B07bh MissingThrowsDocblock diagnostic instances across 29 existing method contracts in 14 files, using inspected call sites and exact propagated exception types. Preserve runtime behavior, public signatures, query scope and quality gates. Hosted verification pending.

- [x] B07bk: address all 37 newly exposed B07bj exception diagnostic instances across 20 method contracts in 13 files. Exact inspected call-site propagation, no runtime or gate changes. Smaller coherent exception batch because only 37 remain in the baseline category. Hosted verification pending.

- [x] B07bl: correct independent production type contracts: public API markers on facade/builder/result processor and record-not-found exception; consistent existing constructor contracts; ring buffer storage shape; normalize reflection callback to Closure; append group/binding lists; exact never returns for unsupported operations; one conversion for Stringable cache binding; validate regex pattern and seeder list at real boundaries; explicit JSON failure handling. Retain public method call semantics and quality gates. No blanket suppression. Hosted verification pending.

- [x] B07bm: independent regression and example contracts: use InterMix 11.3 public productionPrevalidated API (published tag inspected); namespace four actual white-box suites and preserve native lifecycle assertions; retain fiber suspension/resume and context isolation checks; infer populated WeakMap; precise throwing resolver and callback types; reuse symlink-safe fixture cleanup; guard DSN offsets; retain memory probe allocation; explicit cursor/tempfile assertions; use both example connections. All existing scenarios remain. No suppression or gate changes. Hosted verification pending; remaining security and analyzer categories require separate source-to-sink and API review.

- [x] B07bn: address 26 current exception diagnostics across 17 declarations, five PHPStan regressions (between binding tuple, DSN parsing, fiber context type), and three adjacent Psalm reports (unsupported explain closure and binding test closure). Preserve expected exception behavior and assertions; no gate changes. Hosted verification pending.

- [x] B07bo: correct lifecycle callback registration with precise signatures and direct typed buckets, remove unused private executor wrappers (remaining observed statement path retained), clarify native server version and array key types, remove redundant casts on documented inputs, preserve list projection, strengthen provider transition assertion and replace weak statement-cache hash with SHA-256 (cache identity affects execution). Target approximately 20 B07bm diagnostic sites. Hosted analysis, native regressions and performance verification pending; 2% gate unchanged.

- [x] B07bp: constrain release harness project/autoload paths to the actual checkout and matched baseline, restrict JSON reads/writes to release evidence or named integration-test temporary paths, reject wrappers and redirected files, validate output before starting measured work, and add remote-path and symlink rejection controls. Relation example emits CLI output explicitly. Targets seven CLI file/include/SSRF and two example output findings at B07bm; no taint suppressions or escape claims, no workload/budget changes. Hosted analysis and QA pending; SQL and callable taint findings remain open.

- [x] B07bq: correct list shape at existing-index projection without copying, separate native string and precise Psalm binding bucket contracts, extract approved-directory policy from release evidence validation to reduce cognitive complexity. Preserve existing paths, symlink/JSON checks, query behavior and gates. Hosted verification pending.

- [x] B07br: document 10 B07bp exception diagnostic instances across repository stream/projection and release comparator methods; replace DSN delimiter checks and explode offsets with checked separator positions (four Psalm findings) while retaining existing parsing semantics. Preserve runtime conversion at external retry callback boundary pending contract review. No gate changes. Hosted verification pending.

- [x] B08a (DBL-001): preserve inherited virtual CTE names while compiling child payloads and exclude all in-scope virtual tables from physical prefix mapping. Existing child save/restore and root finally cleanup retain scope isolation. Extend existing five-driver tenant/depth/binding/raw-rejection regression with prefix off/on and verify subsequent physical-name compilation. No raw SQL policy or performance budget changes. Hosted verification pending; external consumer migration remains open.

- [x] B08a-fix: remove redundant native string PHPDoc tag per exact Rector output, retain precise Psalm literal union and normalize docblock order; add blank line before compiler try block per Pint. No runtime or gate changes. Hosted verification pending.

- [x] B07bs: document six observed propagated security/callback exceptions in nested relation and unbuffered stream contracts. Identify externally accessible EventSubscriber (Events::subscribe signature), existing public exception classes, and PHPBench attribute-discovered benchmark entry classes as API rather than deleting them for unused-class diagnostics. Preserve runtime behavior and benchmark execution; no suppression or gate changes. Target 12 reported diagnostic instances; hosted verification pending.

- [x] B07bt: add direct behavioral regression coverage for exposed facade batch dispatch (ordered mutation/read effects and unsupported operation rejection), executor statement execution/failure logging, driver deadlock classifier message/native metadata controls, and explicit profiler measurement/reset semantics. Existing reachable private helpers and profiler state retained rather than deleting them for dead-code reports. Target 11 reachability diagnostics; hosted verification pending. No gate changes.

- [x] B10a: use insertion order of the existing prepared-statement map as LRU state, move a cache hit to the tail by unset/reinsert, evict its first key on overflow. Remove parallel LRU property and linear scan/copy per hit; preserve SHA-256 identity, per-PDO buckets, active-cursor protection and bound size. Add A/B/A/C regression demonstrating retained A statement identity and eviction order. Measured release budget remains unchanged; hosted qualification pending.

- [x] B07bu: simplify the only observed executor operation to its actual void callback contract (unused result, unnecessary closures removed); reflect the runtime-coerced retry callback return as mixed, preserving the public bool decision; use inferred typed WeakMap fixture and named JSON cast fixture with declared attribute. Target five B07bt diagnostics without bypassing magic method assertions or weakening native wait-status checks. Hosted verification pending.

- [x] B07bv: correct callable/data ambiguity at two real boundaries. QueryBuilder::where treats every string as a column, not a function name, while retaining non-string callable nested scopes and explicit whereNested. Security rate_limit_callback accepts Closure/invokable objects only, rejecting string/array descriptors at config validation and execution. Regression tests cover function-named column and rejected descriptors; existing distributed Closure test remains. Document compatibility change and explicit trusted Closure::fromCallable migration. Targets two callable taint sinks; hosted verification pending. No suppression or gate changes.

- [x] B07bw: use analyzer-specific WeakMap generic for the one PHPStan fixture regression; reject non-identifier table prefix syntax at connection configuration and runtime compiler boundaries before changing state, with negative and retained-prefix regression. This addresses an actual SQL identifier injection risk in compiler branches that return expressions unchanged. Compatibility change: prefixes must consist of ASCII letters, digits and underscores (or empty). No blanket taint escapes, suppression or gate changes; fresh hosted verification pending.

- [x] B07bx: load Composer from the fixed selected baseline/candidate checkout at process launch, assert its canonical path was loaded before any measurement, and remove dynamic require expressions from both harnesses. Update all inspected workflow and integration launchers and add a missing-autoloader negative regression. Model the existing canonical evidence-file validator as the precise file/SSRF sanitization boundary (no SQL or general taint escapes); remote paths, unrelated directories and symlinks remain rejected. Document prefix compatibility from B07bw. Target seven release tooling diagnostics, with fresh hosted verification pending. No changes to workloads, acceptance budgets or analysis configuration.

- [x] B07by: remove the two B07bx taint directives rejected by the unchanged scanner; retain the real path restrictions and explicit autoloader verification. Complete PHPStan Fiber generic with unknown type projections and document existing instance delete/update alongside static repository contracts using Psalm-specific method declarations. Targets one PHPStan and five magic-method findings; hosted verification pending. File taint may reappear; no quality configuration changes or gate exemptions.

- [x] B07bz: route strings consistently to raw SQL validation in FROM/JOIN subqueries and CTEs, and require object callables at nested WHERE execution. Reject function-name strings without dispatching PHP code; preserve structured builder and closure paths. Add raw-deny negative controls and a valid closure query; document callback descriptor migration. This is a runtime security correction at the input boundary, not a claim that Psalm's propagated callable diagnostic is eliminated. Hosted verification pending; no gate changes.

- [x] B07ca: use a signature-compatible named callback that throws if dispatched in the negative nested WHERE test; assert the exact rejection message. Use a WeakMap keyed by object identity (no analyzer-dependent Fiber generic arity) and a shared strict native wait-status assertion returning int without coercion. Target three nonsecurity Psalm diagnostics and one PHPStan finding. All B07bz magic-method and callable taint findings were absent in hosted evidence. No gate changes.

- [x] B07cb: return the actual anchored-regex-validated identifier and prefix from their runtime validation boundaries; preserve the existing public Blueprint::assertIdentifier void contract, remove redundant bracket escaping after strict validation, and ensure connection/config/compiler prefix storage uses the checked value. Whole qualified identifier grammar remains equivalent to per-segment validation. Add positive and negative schema identifier regressions. Targets SQL taint routes through schema names and prefixes without suppressions or global SQL trust; hosted evidence pending. No hot-query validation added, no gate changes.

- [x] B07cc: reconstruct evidence paths from fixed approved checkout roots or the canonical system temporary root and strictly validated leaf names rather than returning the caller-derived directory. Preserve file type and symlink rejection and add invalid-filename controls. Targets five remaining release-tooling taint diagnostics without suppression or detector changes. Hosted verification pending.

- [x] B07cd: retain fail-on-dispatch negative callback, use its actual builder type in the diagnostic, document propagated RuntimeException, and assert successful canonical directory resolution in evidence regression. Targets three Psalm findings plus PHPCS unused-parameter warning; hosted verification pending. No production, gate or performance-budget changes.

- [x] B07ce: validate the final SQL observability comment against an anchored safe-character grammar after truncation; fail closed by dropping invalid metadata, not the original SQL. Preserve original keyed payload arrays after strict key validation rather than copying every field through a mixed-value normalizer, and read raw WHERE syntax from its explicit key. Add regression ensuring hostile bound data remains bound and legitimate raw syntax remains separate. Targets the two remaining SQL taint families (12 diagnostic instances). No taint directives, detector exemptions or budget changes; hosted verification pending.

- [x] B07cf: separate the release evidence filename stem from its fixed .json extension and require a strictly alphanumeric/underscore/hyphen stem, excluding dots and path delimiters from caller-controlled filename segments. Approved roots, canonicalization, symlink and regular-file checks remain unchanged; all workflow evidence names satisfy the narrower grammar. Extend invalid-filename regression and remove the unused import left by B07ce. Targets five file/SSRF diagnostics; hosted verification pending. No suppression or gate changes.

- [x] B07cg: remove duplicate constructor-bound normalization from QueryPayload::with (constructor retains validation and canonicalization), preserve list-validated bindings using copy-on-write, and consume already-normalized nonempty comment context directly instead of repeating scalar normalization. Preserve nullable override semantics, public payload fields, raw provenance and final comment grammar. Target actual hot-path overhead; no measured performance claim until hosted evidence. No threshold/gate changes.

- [x] B07ch: consolidate builder and JoinClause operator vocabularies in QueryPayload, select fixed SQL tokens via constant lookup, retain the narrower JoinClause vocabulary, and validate WHERE/HAVING/JOIN operators even for directly constructed payloads. Use explicit WHERE field reads rather than dynamic keys. Add direct-compiler hostile-operator regressions. Direct structured payload operators must be canonical supported tokens; builder normalization remains unchanged. Targets the operator-related taint route and actual bypass of builder validation. Hosted verification pending; no suppression, gate or threshold changes.

- [x] B07ci: pin the comparison reader to the literal local file:// wrapper after canonical evidence-path validation. The validated absolute path cannot select a network protocol; existing remote-path and symlink negative controls and successful comparison regressions remain in force. Targets the sole remaining SSRF report. Hosted verification pending; no scanner or threshold changes.

- [x] B07cj: directly validate bindings with array_is_list at the return boundary (no copy), record exact comparison-operator exceptions in WHERE/JOIN helpers, type the reflection negative-control callback, and restore alphabetical private-method ordering in AbstractSqlCompiler. Targets one PHPStan and six Psalm nonsecurity diagnostics plus the observed Pint failure; no gate changes, runtime contract weakening, or release qualification. Hosted verification pending.

- [x] B07ck: separate predicate row validation from the data-returning generic map normalization used by insert/update values and joins. Shared void key assertion checks every key before returning the original row; no change to public payload fields, bindings, raw provenance, exceptions or SQL semantics. Existing hostile bound-data and malformed-map controls retained. Targets the shared normalization edge in the 11 bound-value SQL taint traces; no taint escape or detector changes. Hosted verification pending.

- [x] B07cl: reconstruct the optional truncated observability comment exclusively from a fixed literal alphabet, rejecting any byte outside it without altering the original SQL. Preserves the prior accepted alphabet, comment length, scalar normalization and disabled-comment fast path; avoids a redundant second regex validation. Targets six metadata-to-SQL taint traces. No analyzer exemptions. The optional comment path now performs a bounded byte loop; measure before accepting performance. Hosted verification pending.

- [x] B07cm: resolve existing evidence files via native realpath after the approved-directory, filename, regular-file and symlink checks, require exact equality to the approved absolute path, and read the resulting canonical local file rather than manufacturing a URI. Preserves write-path validation, CLI contracts and all remote-path/symlink negative controls; targets the remaining comparator SSRF diagnostic with no exemptions. Hosted verification pending.

- [x] B08b (DBL-003): distinguish callback/begin failures from commit-phase failures in managed transactions. Never replay a callback once commit starts; attempt existing rollback cleanup, discard the native handle for uncertain top-level commit even when rollback reports success, preserve primary failure and existing after-commit semantics. Added retryable-message successful-rollback negative control and a native SQLite commit-then-response-loss simulation checking exactly one durable row, no after-commit effect and detached handle. Document conservative commit-phase retry policy. Native network interruption and lease/topology certification remain open. Hosted verification pending.
