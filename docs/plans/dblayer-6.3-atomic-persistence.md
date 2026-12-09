# DBLayer 6.3 — atomic persistence and mutation contracts

**Status:** Five-engine restricted claim implementation complete; targeted engineering source review and remediation checkpoint reached, final exact-head deterministic QA and release performance pending. **Proposed target:** 6.3.0 (additive public API; reassess version with maintainer if a breaking contract is unavoidable). Base: main at f722867d9a680ab72fe4fc3ccd4c098fa5a6ceb2; latest published release: 6.2. No release authorization.

## 1. Motivation and evidence

Foundation PR [#24](https://github.com/infocyph/Foundation/pull/24), batches [EP07q](https://github.com/infocyph/Foundation/commit/4699c3fe3f95a2de485a7b33d04471bf93a43b40) and [EP08j](https://github.com/infocyph/Foundation/commit/6ffa6551bfe2d4cb17ac079fa43db0e25b8cbf3e), exposed a cross-driver atomic insert-if-absent gap. PostgreSQL duplicate inserts can abort the owning transaction before a follow-up SELECT; catching all failures and querying for the ID can also misclassify unrelated errors. Foundation's candidate uses PostgreSQL-specific native upsertReturning for four OAuth stores; this is not yet cross-driver acceptance. Refresh-token create/rotation and other dialects remain open. DBLayer should own the portable mechanism, not OAuth or other application policy.

Read before implementation:
- [Existing 6.2 tracker](dblayer-production-remediation.md), existing migration/release docs and all current source/tests/workflows.
- [Production feedback](https://github.com/infocyph/infbyte-app-experiment/tree/main/feedbacks), especially dblayer, foundation, omnibus, cachelayer, otp. Audit every relevant feedback against latest published dependencies; do not assume old reports still reproduce.
- [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), inspected blob c1f68be02b22a4d3377b7be91f563b12e7f68955; recheck at implementation start and pin the reviewed revision.

Confirmed source observations at base:
- QueryBuilder::insert() is a successful-execution API, not a conflict claim API.
- Executor::insertIgnore() uses affected rows, but MySQL-family INSERT IGNORE and SQLite INSERT OR IGNORE suppress more than the requested unique conflict. PostgreSQL advertises no insertIgnore support.
- Executor::upsert() reports successful execution even with no changed rows. upsertReturning() may return native changed rows or fetch existing rows by unique keys after fallback; neither contract universally proves insertion.
- PostgreSQL/SQLite compiler supports conflict-targeted DO NOTHING. SQLite currently advertises supportsReturning=false; do not mistake static capability for all supported SQLite versions.
- MySQL-family compiler requires nonempty update list; no-op update affected rows may depend on client FOUND_ROWS. SQL Server compiler currently uses MERGE WITH (HOLDLOCK); verify actual output and isolation behavior rather than infer correctness.
- ConnectionException::queryFailed and QueryException::executionFailed flatten driver failure details. Executor wrapping can lose native structured cause; inspect full retry/event/cache lifecycle before changing exception contracts.

## 2. Scope and invariants

P1: portable atomic insert-if-absent; structured constraint classification; expected conflict must leave caller-owned transactions usable.
P2: consistent explicit mutation outcome semantics and version-aware native RETURNING capability detection. Preserve documented legacy method contracts; clarify rather than silently change semantics. No new ORM, generic distributed lock service, application schema, consumer feature implementation, or redundant query pipeline.

Proposed additive API on existing QueryBuilder:

~~~php
public function insertIfAbsent(array $values, array $uniqueBy): bool;
~~~

PHPDoc: array<string,mixed> single row; nonempty list<string> uniqueBy. Exactly one candidate row; empty/bulk input, invalid identifiers, missing conflict columns or unsupported target rejected explicitly before execution. Normalize values through existing pipeline; bind all data; validate identifiers using existing canonical mechanisms. Target must resolve to an actual unique key (primary or unique constraint/index), with documented support for composite keys, collation, NULL, quoted/schema-qualified identifiers and engine-specific partial/expression/filtered indexes. Reject ambiguous/unsupported targets rather than guessing. Determine precise target matching strategy in B01 (column order, equivalent indexes, constraints vs index names).

- true iff the candidate row was inserted in the current transaction; not a promise that an outer transaction will commit.
- false iff the specified unique conflict is the reason insertion did not occur; existing row and its timestamps/metadata remain unchanged. No no-op UPDATE, replacement, or hidden write to existing row.
- Propagate unrelated errors (other unique constraint, FK, NOT NULL, CHECK, length/type/data truncation, permission, connection, timeout, cancellation, deadlock/serialization, invalid schema/configuration). Do not infer duplicate from SQLSTATE class 23 alone, generic SQLSTATE 23000, arbitrary error text, or row presence after unrelated error. Define/test simultaneous multiple violations according to native semantics; if target cannot be classified reliably, fail closed, never claim successful insertion or duplicate.
- Atomic against independent connections/processes. Unique constraint is final arbiter. No select-then-insert race, global/advisory lock as default, broad ignore, or found-rows dependence. No extra normal-path round trips without demonstrated need.
- Expected conflict does not abort or commit caller-owned transaction; preserve nesting, savepoint ownership, rollback, read/write routing, connection pinning and state. Never silently retry transaction ownership, reconnect mid-transaction or replay an ambiguous write. No promise of usability after fatal engine-level abort (e.g. deadlock/connection loss); propagate it and document recovery.
- Maintain cache invalidation after actual writes and transaction-aware commit policy, telemetry, events, security validation, cancellation/deadline and optional Runwire integration. Expected conflict is an ordinary outcome, not a swallowed genuine failure. No secrets or bound values added to diagnostic output.
- Keep architecture lightweight: use QueryBuilder, Executor, compiler/payload, existing DriverResult, Connection and transaction manager. Add only indispensable types; consolidate shared dialect logic. No new wrappers for each consumer.

## 3. Dialect strategy and acceptance

| Engine | Candidate implementation | Mandatory proof |
|---|---|---|
| PostgreSQL | Targeted ON CONFLICT (columns) DO NOTHING, native RETURNING or verified affected rows | Exact target; duplicate inside outer/nested transaction; unrelated failure propagation and no post-error SELECT |
| SQLite | Targeted ON CONFLICT (columns) DO NOTHING with reliable affected count; optional RETURNING only after capability verification | Existing supported SQLite version floor, foreign-key enforcement, row-count behavior, no OR IGNORE; real concurrent file-backed writers |
| MySQL | Strict INSERT with native duplicate code and reliable target identity; savepoint only where required | Neither INSERT IGNORE nor ON DUPLICATE KEY UPDATE self-assignment; FOUND_ROWS on/off identical; multiple unique keys and strict/non-strict SQL modes tested; reject or explicitly handle configurations that can silently coerce invalid data |
| MariaDB | Same strict strategy, sharing only verified MySQL-family logic | Separate native engine/version matrix; no assumption that MariaDB RETURNING or constraint metadata matches MySQL |
| SQL Server | Concurrency-safe conditional insert with validated target and native inserted-row detection; evaluate existing HOLDLOCK MERGE vs INSERT under suitable range locks | Native output/row count, unique index, concurrency and locking, trigger behavior, XACT_ABORT and transaction ownership; no reliance on generic SQLSTATE or unsafe check-then-insert |

B01/B02 must resolve how MySQL/MariaDB identify the exact conflict target with native code 1062 and trusted metadata; native codes alone cannot distinguish all unique constraints. If server/driver cannot provide a reliable mapping, reject that configuration/target or propagate the ambiguity. Do not use localized message parsing as sole truth. Validate SQL Server duplicate codes 2601/2627 and transaction state; PostgreSQL 23505; SQLite extended constraint codes and PDO variability. These codes are starting points, not universal classifiers. No supported-driver claim until real integration proves it. If some supported combinations cannot meet the contract, report blocker and seek approval for explicit capability restriction, API design revision, or version change.

## 4. Structured failures and mutation contracts

- Audit QueryException, ConnectionException, DBException, native PDO errorInfo, previous exception chaining, Executor::runCompiledObserved, ConnectionInternals retry/recovery, Transaction and TransactionManager. Preserve existing public exception compatibility; prefer a typed classification/reason plus safe native SQLSTATE, vendor code, constraint identifier when known, retryability and original cause as appropriate. Do not expose raw native detail in logs/serialized output; review redaction of exception chains and existing fingerprint behavior.
- Distinguish unique violation, other integrity violation, invalid data, retryable serialization/deadlock, transport, timeout/cancellation and unknown. Unknown is not duplicate; do not broaden taint escapes or suppress analysis. Never classify application observer/cancellation errors as SQL duplicates.
- Preserve legacy insert(), insertIgnore(), upsert(), insertReturning(), upsertReturning() behavior and signatures; document success vs affected vs returned rows and fallback read semantics. If an explicit mutation outcome is required, reuse/extend DriverResult or narrowly add an additive API with proven semantics; no class proliferation or speculative API. Specify empty/no-op/bulk behavior and transaction boundaries. Review cache invalidation and event result shape.
- Model capabilities by operation, not a global RETURNING flag alone: native INSERT/UPSERT/UPDATE/DELETE returning or OUTPUT, driver/version restrictions and emulation. Cache safe capability detection per physical connection/config identity; reconnect invalidates appropriate state; no version probe on every hot-path call; native vs emulated behavior explicit, unsupported paths fail rather than invent results. Do not switch existing fallback behavior silently; prove backward compatibility or defer to separately approved version.
- Nested savepoints are native transaction-manager responsibility; don't create nested transactions on every successful claim if unnecessary. Where required, release/rollback only owned savepoint; preserve outer writes; verify SQL Server restrictions and rollback failures. Expected duplicate and genuine failure paths must not obscure original error or leave stale connection/cache state.

## 5. Historical ecosystem inventory (out of scope for this PR)

Historical context only: maintainer narrowed this PR to DBLayer. No additional consumer audit, handoff, or migration is required here. DBLayer PR must not edit these repositories.

| Consumer | Audit scope | Handoff acceptance |
|---|---|---|
| Foundation | Epicrypt access status, JWT replay, authorization code, OAuth authorization, refresh-token issuance/rotation, PAT, role/permission assignments, other insert-then-catch/check patterns | Replace EP08j driver branches with native claim where compatible; preserve persisted SHA-256 keys, identity and revocation semantics, subject serialization and rotation atomicity; no removal of policy locks needed for multi-row invariants; prove PostgreSQL/MySQL/SQLite and all advertised support. Coordinate with PR #24. |
| Omnibus | Durable messaging, inbox/outbox, idempotency, deduplication, delivery claims and retries if DBLayer-backed | Preserve delivery, acknowledgement, fencing, leases and crash/rollback semantics; distinguish expected duplicate from backend failure. Do not replace richer transaction protocols with a one-row claim. |
| CacheLayer | Existing SQL-backed atomic cache/state paths, if present | Atomic add semantics including expiry and compare-and-set; preserve TTL and lock ownership; no reverse mandatory dependency (DBLayer already requires CacheLayer). If DBLayer use would create a cycle, keep native implementation or optional caller-side integration and record no-change rationale. |
| OTP | DB-backed replay/one-time-consumption stores if present, including indirect CacheLayer adapters | Exactly-once claim, expiry window, rollback and failure behavior; maintain atomic cache contract, no new mandatory DBLayer dependency just for hypothetical reuse. |

The focused inventory in B06c is historical evidence. Existing installed-package smoke remains a DBLayer release gate; further external repository work is out of scope.

## 6. Rolling execution tracker

One logical batch = one commit, including tracker updates and tests. Use Bxxa/b subdivisions for independent sets; no empty or artificial batches. For analyzer queues target 50+ findings per batch where available, 50–100 files/items for broad inventory sweeps when coherent. Fix all applicable issues in touched files; record smaller batches when correctness requires. Continue through actionable work without stopping after each commit, but investigate new failures before piling on incompatible changes. Record commit/run/job references, baseline, changes, rule IDs, open counts, and acceptance state. No false green or completed claims from superseded CI.

| Batch | Deliverable | Acceptance | Status |
|---|---|---|---|
| B01 | Full DBLayer tree/source/test/workflow audit; dependencies first; capture 6.2/main baseline; PHPForge register; freeze contract and target validation | Verified published tags, source references, all dialect floors and compatibility risks; no unsupported assumptions | Source inventory complete; targeted semantic review and documented retention decisions; final diff/QA pending |
| B02 | Structured driver failure classification and preservation through existing query/retry/event/transaction pipeline | Safe typed diagnostics, unknown fails closed, no secrets, legacy compatibility; unit plus native driver tests | Verified at 0023717; final HEAD pending |
| B03a | QueryBuilder API and existing payload/compiler/Executor path; PostgreSQL | Atomic insert/duplicate, targeted conflict, outer transaction; no second lookup | Native matrix passed at 0023717; final HEAD pending |
| B03b | SQLite | Native targeted no-op and affected rows; concurrent file database, no ignored CHECK/FK/NOT NULL failures | Native matrix passed at 0023717; restricted schema contract |
| B03c | MySQL/MariaDB | Exact native duplicate classification and strict failure semantics, FOUND_ROWS/SQL mode matrix; no broad ignore/update | Native matrix passed at 0023717; restricted sole-key contract |
| B03d | SQL Server | Verified concurrency-safe target detection, native output and transaction state | Native matrix passed at 0023717; final HEAD pending; restricted integer keys |
| B04 | Transaction ownership, savepoints, cache, retry/cancel, read/write routing and lifecycle | Native nested transaction matrix; prior/later writes, rollback and genuine failures preserved; no ambiguous retry | Lifecycle and native regression QA passed at 0023717; final HEAD pending |
| B05a | Explicit mutation result and legacy compatibility audit | Existing API behavior and fallback semantics verified; additive result changes only if justified | Verified at 693cfe5; additive outcome contract |
| B05b | Version/operation-aware capability detection | Native vs emulated returning documented/tested, cache identity/reconnect; no hot-path discovery | Verified at 693cfe5; operation-aware discovery |
| B06 | Cross-engine DBLayer regression, concurrency and edge cases | Independent processes, all eligible engines, no broad skips | All six QA cells passed at 0023717; final HEAD pending |
| B07a–m | Full 13-section PHPForge source sweep; targeted fixes and mandatory QA | Each rule disposition backed by evidence, no blanket compliance; analyzers/security/QA green at final head | Source remediation checkpoint reached — 101 rule decisions recorded, final QA/performance evidence pending; no exhaustive formal certification |
| B08 | Deferred performance, release qualification, docs/migration notes and cleanup | Unchanged budgets, matched baseline evidence, docs/smoke/native transport, exact-head green; owner approval before merge/tag/release | Partial — matched performance and final exact-head qualification pending |
| B09 | Published artifact verification (after explicit release authorization) | Actual DBLayer package installation after authorized publication; external migrations out of scope | Deferred |

B07 covers all PHPForge sections: scope/decision rules, tooling/workflow, performance measurement, compatibility/contracts, types/control flow, structure/abstraction, request/data/serialization, collections/memory, security/identity, database/cache/services, events/observability, dependencies/config/loading, runtime/deployment. Execution checkpoints apply throughout. At B01 copy individual rule IDs into a disposition register with evidence, applicability and priority. A partial inspection is not completion; explicitly justify N/A and deferred cases, preserve all security gates and fail-closed behavior. Prefer less code and fewer indirections over a new parallel abstraction; measure before claiming speedup.

## 7. Test and acceptance matrix

All execution via GitHub Actions on ubuntu-latest; PHP 8.4, 8.5, 8.6 (including lowest/stable where configured). Use native services already wired into Security & Standards: MySQL, MariaDB, PostgreSQL, SQL Server, SQLite; existing service topology and native transport tests retained. Verify workflow matrix/trigger and concurrency cancellation; avoid redundant push+PR jobs and don't re-add redundant php_versions input. If infrastructure prevents a mandatory cell, record the failure and resolve it; no silent skips. During source sweep defer expensive benchmark/soak/extended qualification if appropriate, keep QA, analysis, essential native regression, audit/security active. Re-enable full release qualification after sweep closure. Do not change workflows in this plan-only commit.

Required tests:
- First/duplicate claim with same and different payload, exact existing row unchanged, composite and alternate unique keys, quoted identifiers, ambiguous/missing target, null/collation semantics, malformed/empty/bulk input.
- Independent concurrent clients claiming same key: one true, others false, one stored row; unrelated keys not unnecessarily serialized; concurrent rollback permits later claim; bounded barriers/timeouts and deterministic assertions, no sleep-based proof alone.
- Outer transaction with writes before/after duplicate, commit and rollback; nested savepoint ownership; caller transaction cannot be implicitly committed; expected conflict leaves it usable on supported configuration. Unrelated failures, genuine abort, rollback failure and cancellation remain visible.
- Other unique constraint, FK, CHECK, NOT NULL, truncation/type, permissions, trigger side-effects/raised errors; connection/timeout/deadlock/serialization and unknown/native code absence. No broad ignore or false duplicate result.
- FOUND_ROWS true/false, strict/non-strict MySQL-family configs, native driver versions, SQL Server XACT_ABORT and SQLite extended error variations. Test actual connection options, not only SQL strings.
- Native vs fallback returning and old contracts: affected counts, no-op update, returning row shapes, empty/bulk and grouped fetch, auto-generated IDs, rollback cache invalidation, observer semantics, telemetry, replicas and Runwire cancellation.
- Native output must not be trusted solely from mock tests; compiler unit tests + real engines mandatory. No vendor modifications or disabling checks.

Release qualification: compare against published 6.2 under matched PHP/dependency profile, hardware/runner, dataset, concurrency, warmup and workloads. Retain existing release-performance thresholds and evidence protocol; inspect current config (prior 6.2 tracker used 2% RPS regression gate, existing p95/RSS/soak budgets, seven paired runs). Add targeted claim benchmarks: uncontended inserts, duplicate hot path, contended key, ordinary legacy mutations (throughput, p50/p95/p99, round trips, allocations/RSS, error rates and lock contention). Report regressions with evidence; no threshold relaxation or asymmetric dependency installation to claim pass.

## 8. Release gates and cleanup

- [ ] All B01–B08 applicable work completed with evidence; no unresolved P1 or accepted-but-untracked P2. Any outstanding supported-driver gap explicitly dispositioned with maintainer.
- [ ] Dependencies aligned with latest compatible published releases (including Runwire 4.1.1 or newer verified at start); optional host integrations remain optional. No unapproved PHP floor increase; Composer lowest and stable clean install; lockfile policy retained.
- [ ] Full exact-head Security & Standards QA/analysis/audit/security, native transport, docs, downstream smoke, release performance/soak green; zero actionable PHPStan/Psalm diagnostics and unresolved review threads; no blanket suppressions, vendor hacks, skipped regressions or weakened gates.
- [ ] Document public API, constraint and failure semantics, supported dialect/version matrix, compatibility and migration examples; clarify old methods. Update README and existing Sphinx/upgrade docs consistently; no duplicate docs or unnecessary wrappers. Version derived from tag, not hardcoded composer metadata.
- [ ] Reconcile tracker, retain necessary evidence, remove transient plan/test artifacts only at approved release cleanup; ensure archive/export ignores appropriate development files.
- [ ] Maintainer approves final version, merge, tag and publication separately. No automatic merge/release. Verify published distribution afterward; external consumer work is excluded.

## 9. Batch log

- B00 (this commit): confirmed main/release, inspected mutation paths, compiler capabilities and prior 6.2 tracker/workflow configuration; created proposed plan and draft branch. No implementation, dependency update, workflow edit, test execution, or consumer repository change. All implementation and acceptance checkboxes remain open. Source observations are not a completed full-code audit or reproduced native-engine failure. Proposed API/6.3 target subject to B01 compatibility and exact-target feasibility.

### B01a — published dependency baseline and engineering inventory

- Latest release tags verified 2026-12-09: ArrayKit 5.4.0, CacheLayer 4.2, InterMix 11.3, Runwire 4.1.1. Raise optional/dev Runwire floor to ^4.1.1 and synchronize suggestion; other floors already aligned. PHP ^8.4 unchanged. PHPForge dev-main remains intentional.
- Complete recursive repository tree inventoried, not truncated: 349 blobs; 169 source files; 72 test files. Source distribution: src/Repository 26, src/Driver 24, src/Query 22, src/Connection 19, src/Schema 15, src/Support 12, src/Exceptions 11, src/Events 8, src/Migration 8, src/Monitoring 8, src/Pagination 6, src/Security 5, src/Concerns 2, src/Transaction 2, src/DB.php 1. Per-file semantic audit not yet complete.
- B00 hosted baseline: Security & Standards 48271909222: six QA, clean install, preparation and three benchmarks passed, three analysis lanes failed (PHPStan 1 on pluck; Psalm taint and other diagnostics); release/security report conditionally skipped. Native transport 48271908754, docs 48271908670 and downstream smoke 48271908776 passed. Release performance 48271908832 failed at evidence tooling analysis (six PHPStan mixed diagnostics, no workload evidence). Do not attribute baseline failures to new feature or weaken gates.
- B01b will address baseline diagnostics, B01c will inspect mutation/transaction contracts, consumer inventory and native target feasibility. Full rule register below tracks individual review status; all unverified pending evidence.

| Rule | Disposition | Evidence |
|---|---|---|
| EXEC-01 | Documented | B00/B01a plan and pinned principles; scope and preserved contracts explicit |
| EXEC-02 | Applied | Rolling batch log, scope correction B01k, hosted checkpoint B04l; latest changes pending |
| EXEC-03 | Pending | Final diff and exact-head verification not complete |
| CORE-01 | Reviewed in release scope | Existing query pipeline reused; fail-closed eligibility, no parallel write path; final performance and maintainer acceptance required |
| CORE-02 | Reviewed in release scope | Framework-neutral library, optional Runwire, Composer contracts and host-only qualification; source and QA policy retained |
| FLOW-01 | Verified at 0023717 | Security & Standards all QA/analyzer/benchmark jobs passed; final rerun required |
| FLOW-02 | Verified at 693cfe5 | B01b–t root-cause remediation, zero-skip scanner and review threads cleared; no gate weakening |
| FLOW-03 | Applied | GitHub Actions-only iteration, bounded connector inspections; targeted source review complete, final gates pending |
| FLOW-04 | Applied | PHPForge CI analyzer/quality tools remain authoritative |
| FLOW-05 | Applied | Git tree and hosted Composer/QA evidence; no local runs per maintainer |
| FLOW-06 | Applied | Full production inventory (169 files) and targeted source/caller inspections; final release verification pending |
| FLOW-07 | Applied | Hosted failing job diagnostics with exact IDs and bounded output |
| FLOW-08 | Applied | Existing DriverResult/DBException/compiler and release harness reused; dedicated CLI worker only for native isolation |
| FLOW-09 | Applied | Native evidence for dialect capability, concurrency and failure behavior rather than inference |
| FLOW-10 | Pending final verification | Full hosted matrix passed at 693cfe5; changed HEAD needs rerun |
| FLOW-11 | Applied | Batch log records scope, evidence, limitations and unresolved work |
| FLOW-12 | Pending final verification | No weakened checks; final deterministic QA, performance and documented retention limits remain explicit |
| PERF-01 | Verified at 6ff1c37 | Matched host workload and 349401 successful requests over 300.0046s soak; changed HEAD pending |
| PERF-02 | Pending final qualification | Bounded statement/config/cache reuse, exact findMany keys and operation-local DTO reflection in B07c.1; measure final candidate |
| PERF-03 | Verified at 6ff1c37 | Matched seven-pair comparisons and candidate claim workload passed; final HEAD pending |
| PERF-04 | Pending final qualification | Host evidence includes runtime/native client, extensions, RSS, CPU, latency and per-trial comparison; final artifact inspection required |
| PERF-05 | Pending final qualification | SQLite microbenchmarks and PostgreSQL matched/candidate host workload; catalog accounting distinguishes logical queries; no cross-engine RPM claim for unmeasured engines |
| PERF-06 | Pending final qualification | B08e.1 forwarding, B07h.1 exact keys/single clock read, B07f.4 digests, B07c.1 reflection/normalization, B07d.1 copy removal; no unmeasured speedup claim |
| PERF-07 | Verified at 6ff1c37 | All matched gates and 300-second soak passed; final HEAD pending |
| COMPAT-01 | Verified at 0023717 | PHP 8.4/8.5/8.6 lowest/stable QA; native services and clean install; final HEAD pending |
| COMPAT-02 | Reviewed with compatibility decisions | Named parameters and public entry points retained; explicitly documented cache namespace rotation, JSON null correction, monitor state and seed context lifetime; SeedContext retains readonly connection but its private callback must be closeable |
| COMPAT-03 | Verified at 0023717 | Pint, PHPCS and syntax passed; final HEAD pending |
| COMPAT-04 | Reviewed in release scope | Changed contracts documented with regression tests and PHPDoc; Sphinx passed at 4fe9fc7; final docs run required |
| COMPAT-05 | Reviewed in release scope | PSR-3 is the only required PSR interface package; PER style pinned by PHPForge; no speculative PSR-7/15/18/11 dependencies |
| TYPE-01 | Reviewed in release scope | 169/169 production PHP files declare strict types; integer pagination, identifiers, JSON null, exact row keys and numeric extrema addressed; final native and analyzer matrix required |
| TYPE-02 | Reviewed in release scope | Monitor state publication/live sibling state, typed seed execution/cleanup and failure boundaries reviewed; retain clear existing driver-specific branches rather than rewrite by convention |
| STRUCT-01 | Reviewed in release scope | 169-file inventory plus targeted ownership/decision review; shared paginator methods and typed seed execution; large facade/compiler responsibilities retained as existing public API |
| STRUCT-02 | Reviewed in release scope | Removed duplicate normalization/list/binding methods and shared paginator and numeric logic; no new production type for claim or cleanup |
| STRUCT-03 | Reviewed inventory | 169 production paths; five driver/compiler and schema families, repository relation strategies, migration and monitoring contracts; no blanket file-count reduction |
| STRUCT-04 | Applied within claim scope | No new production type for claims; dedicated test worker required for ODBC process isolation |
| STRUCT-05 | Reviewed with retention decisions | Shared ArrayNormalizer replaces duplicate methods; retain public facade/query/compiler methods, driver/cast extension interfaces and distinct lifecycle bridges; no API removal solely to lower counts |
| STRUCT-06 | Reviewed with retention decisions | Read small types and reviewed larger declaration inventory; keep typed exceptions, events, leases, driver/dialect implementations, migration/cast contracts and result shapes with independent purpose |
| STRUCT-07 | Reviewed in release scope | Inline pure private copy/delegation paths; keep live monitor helper as reentrancy invariant and typed seed manifest helper as explicit lifetime/typing boundary |
| STRUCT-08 | Reviewed in release scope | Shared offset metadata and exact numeric extrema comparator; separate success/failure bridges and relation strategies retain differing payload/failure/join responsibilities |
| STRUCT-09 | Applied within claim scope | Reuse existing DriverResult and DBException metadata rather than parallel result classes |
| STRUCT-10 | Reviewed with retention decisions | One atomic claim API and existing result/exception models; retain documented legacy facade and repository aliases for backward compatibility |
| STRUCT-11 | Reviewed in release scope | B07b/c/d/e consolidate duplicate metadata, normalization, list copying, cast normalization and numeric comparison; retain named ownership, native driver and public convenience contracts |
| STRUCT-12 | Reviewed small-type inventory | 50 files below 1800 bytes read; distinct events, exception types, dialects and extension contracts justified; no size-only removal |
| STRUCT-13 | Reviewed structural trigger | 169 files, 50 below 1800 bytes; audited small types individually; further consolidation justified by ownership and semantic duplication, not size |
| STRUCT-14 | Reviewed in release scope | Driver/compiler, event subscriber, migration/seeder, cast and paginator interfaces represent real substitution/extension contracts; no single-implementation interface introduced |
| STRUCT-15 | Not applicable to claim scope | No container introduced; optional InterMix binding is explicit; broader facade/container review pending |
| STRUCT-16 | Reviewed in release scope | QueryType, SqlOrigin, SecurityMode are closed sets; claim bool and existing error metadata avoid artificial enum/result classes |
| STRUCT-17 | Reviewed targeted inventory | 169 production source declarations retrieved and screened; Composer PSR-4 mapping and prior hosted reference integrity; no runtime source generation found in targeted scan |
| REQUEST-01 | Reviewed in release scope | Native claim eligibility I/O is necessary; no unsafe metadata cache; normal repository allowlist lookup and reflection reuse, no new per-query layer |
| REQUEST-02 | Reviewed in release scope | Explicit opt-in query cache and relation loading, bounded statement memo; necessary claim preflights documented, actual workload still required |
| REQUEST-03 | Not applicable | DBLayer is a persistence library, not an HTTP message, server handler or middleware provider; no PSR-7/15/17 boundary introduced |
| REQUEST-04 | Reviewed in release scope | Cursor size/depth bounds, JsonObjectCast and legacy JSON casts decode once, valid null vs malformed fallback B07g.2/B01aa; database-owned payload limits retain existing configuration semantics |
| REQUEST-05 | Reviewed in release scope | Existing streaming/cursor/chunk APIs and relation batches retained; no full materialization in claim path; whole-result DTO/repository APIs intentionally materialize requested results |
| MEM-01 | Reviewed in release scope | Exact typed row keys, keyed relation maps, redundant list reindexing removed; monitor snapshot keys intentional for reentrant mutation and cannot be replaced by stale by-value iteration |
| MEM-02 | Reviewed in release scope | Native array_is_list, array_values only where reindex needed, array_key_first and PHP 8.4-compatible helpers; no 8.5-only runtime dependency |
| MEM-03 | Reviewed with retention decisions | Existing native bounded arrays, ring buffers, weak PDO caches, small bounded event queue/diagnostics; retain bounded 100/1000 event shifts rather than speculative SPL conversion |
| MEM-04 | Reviewed with retention decisions | Existing map/list/ring buffer representations match inspected operations; no specialized collection replacement or benchmark-less conversion |
| MEM-05 | Reviewed in release scope | Live sibling monitor ordering and exact relation extrema corrected; statement LRU and pool idle ownership retained, no priority-queue substitution |
| MEM-06 | Not triggered by new collection types | No SPL or specialized collection substitution in this batch; representative performance checks retained |
| MEM-07 | Reviewed in release scope | Reuse reflection per mapping operation, one cast normalization, exact lookup, remove redundant copy helpers; preserve separate logical traversals when semantics differ |
| MEM-08 | Reviewed targeted scan | Nine by-reference loops in repository projection files all immediately unset loop variable; no additional hits in scanned remaining source groups |
| MEM-09 | Reviewed in release scope | Stream cursor cleanup, bounded buffers, explicit result materialization; seed execution releases recursive callback before commit/rollback observer callbacks |
| SEC-01 | Reviewed in release scope | Fail-closed native eligibility, identifier validation, SQL fragment and rate-limit redaction, sensitive driver/config/cursor arguments; final security matrix required |
| SEC-02 | Applied within reviewed scope | Existing HMAC-SHA256, hash_equals, random_bytes, rate limiting and native eligibility retained; compatible SHA3/xxh128 selection; no security relaxation for RPM |
| SEC-03 | Reviewed with retention decisions | Monotonic local limiter/lease clock; one wall-clock read for absolute deadline; preserve existing public wall-clock deadline semantics |
| SEC-04 | Applied in reviewed hash scope | B07f.4 SHA3-256 for compatible correctness identities, xxh128 for private telemetry; preserve persistent/protocol identities; hosted benchmark pending |
| SEC-05 | Reviewed with compatibility decisions | xxh128 observational IDs, exact in-memory row keys; persisted schema and invalidation suffixes retained to avoid cross-version identity break |
| SEC-06 | Reviewed with compatibility decisions | SHA3-256 for versioned result/statement identity; preserve migration lock, dependency and signed cursor SHA-256 contracts; no change to caller-selected public hashing defaults |
| SEC-07 | Reviewed in release scope | Cryptographic cache result scope includes dependency deployment identity; v4 cold-start namespace; mixed-version cutover documented; final cache regression required |
| SEC-08 | Reviewed with compatibility decisions | HMAC-SHA256 fixed cursor protocol, hash_equals, minimum 32-byte key and sensitive parameter annotations; signature format retained |
| SEC-09 | Not applicable to OTP/password protocols | DBLayer does not implement OTP or password verification; Security::generateToken uses random_bytes and token comparison uses hash_equals |
| SEC-10 | Not applicable to OTP/password protocols | No new cryptographic protocol; actual host workload measures selected digest impact, standalone hash benchmark not performed |
| DATA-01 | Reviewed in release scope | Native claims reuse connection/driver/compiler pipeline; exact schema preflight documented; relation extrema and JSON boundary fixed; legacy mutation contracts retained |
| DATA-02 | Verified at 693cfe5 | Five native drivers and PDO outcomes; latest integrity changes pending |
| DATA-03 | Reviewed in release scope | Non-replayable claims, retry/timeout/Runwire cancellation and transaction ownership; native contention and independent worker tests; no unbounded new concurrency |
| DATA-04 | Reviewed in release scope | ConnectionConfig, DriverRegistry and caller-configured CacheLayer resources; no new hard-coded deployment topology |
| DATA-05 | Not applicable | No outbound HTTP client boundary in reviewed DBLayer runtime |
| DATA-06 | Reviewed in release scope | Commit-aware invalidation, known claim result, cache scope and v4 cutover; shared dependency keys preserved, no unsafe TTL catalog cache |
| DATA-07 | Reviewed with retention decisions | Intentional CacheLayer interface integration and explicit query cache result contract; no parallel PSR-6/16 adapter or new cache package |
| OBS-01 | Reviewed in release scope | Existing typed synchronous events, callback failure isolation and reentrant monitor state; separate known outcome and after-commit semantics; no new event abstraction |
| OBS-02 | Reviewed with retention decisions | SQL injection/rate-limit error redaction and sensitive stack arguments; failed-query diagnostics default redaction; opt-in raw query/profiler payloads remain compatibility-sensitive and must be treated as privileged diagnostic data |
| OBS-03 | Compatibility retention | Legacy opt-in file logger is documented public behavior; PSR-3 injection exists. Removing default file routing/dual sink would change contract; defer redesign to separately approved release, do not claim full stream-only compliance |
| OBS-04 | Reviewed with retention decisions | PSR-3 caller-provided backend, structured message/context, opt-in legacy file sink; no mandatory concrete PSR implementation; existing redacted failure context retained rather than pass potentially sensitive native Throwable |
| CONFIG-01 | Verified at 693cfe5 | Composer PSR-4 src and explicit dev classmap, clean install/smoke |
| CONFIG-02 | Verified at 693cfe5 | Aligned dependency floors, PHP ^8.4, optional host packages, clean install |
| CONFIG-03 | Reviewed in release scope | Only psr/log interface required; optional InterMix/Runwire and intentional ArrayKit/CacheLayer dependencies; no speculative PSR interfaces |
| CONFIG-04 | Reviewed in release scope | Configuration normalization and memoized replica descriptors at construction; operation-local DTO reflection reuse; no runtime source/config regeneration found in targeted scan |
| CONFIG-05 | Reviewed in release scope | Sensitive config/driver inputs, safe export, externally supplied credentials and explicit configuration; no guarantee against arbitrary caller dumps; final security/clean install required |
| CONFIG-06 | Reviewed targeted inventory | Composer immutable autoloadable files; no eval/runtime code generation in inspected production scan; legacy opt-in file logger writes data, not PHP source |
| OPS-01 | Verified host evidence at 6ff1c37 | 300s Runwire soak passed; runtime/SAPI choice remains host-owned; changed HEAD pending |
| OPS-02 | Reviewed in release scope | Independent native claim processes, bounded local caches, pool runtime reset and seed scope cleanup; process-local limiter explicitly not distributed; final soak required |
| OPS-03 | Not applicable to library | DBLayer connects to configured database endpoints; it does not listen on a service port or manage HTTP health endpoints; hosting remains caller-owned |
| OPS-04 | Host-owned / reviewed boundary | Bounded DB pool and native contention; optional Runwire integration; process topology and horizontal scaling owned by host, not persistence library |
| OPS-05 | Reviewed in release scope | Pool lease ownership, active cursor/transaction rejection, binding finally restoration, migration lock cleanup and seed context close; process signals/acknowledgement host-owned |
| OPS-06 | Host-owned / pending qualification | No memory-limit overrides in production inventory; bounded buffers/pool; final RSS evidence; deployment memory and worker density host-owned |
| OPS-07 | Pending | Export exclusions inspected, no release authorized |
| OPS-08 | Applied | Git commit-pinned baseline/candidate evidence, revision checks and retained artifacts; release not yet authorized |
| OPS-09 | Reviewed in release scope | Build/test/qualification separated from runtime; export exclusions inspected; actual package publication and application activation owner-controlled |
| OPS-10 | Host-owned | Production OPcache capacity and warm-up belong to the application deployment; no DBLayer runtime OPcache mutation proposed; workload environment evidence remains required |
| OPS-11 | Pending final qualification | Hosted native PHP 8.4–8.6 matrix, dependency modes, matched PostgreSQL workload and Runwire soak; not a certification of downstream production deployments |
| OPS-12 | Reviewed in release scope | Explicit migration/seed runners, destructive authorization and ownership checkpoints; seed execution scope closes before commit; administrative deployment remains caller-owned |

### B01b — baseline non-taint diagnostics

- PHP 8.6 baseline analysis job 148191734497: PHPStan 1; Psalm 10 blocking (7 TaintedSql, 2 TaintedCallable, 1 InvalidOperand), 451 other issues. Remove redundant pluck key fallback (key non-null at that branch); use unary numeric conversion for single-related-row aggregate, retaining integer/float and numeric-string arithmetic semantics. Fix release evidence seeding loop type inference with bounded ranges; same 2,000 rows, same 100-row batches, no measured workload or thresholds changed. Release tooling job 148191633950 had six mixed diagnostics at nested loop lines 339–348. No suppressions. Taint findings remain open for source/sink-specific investigation (not presumed exploitable or false positive); exact-head hosted results pending. TYPE-01/02, FLOW-02 partial.

### B02a — preserve structured native driver diagnostics

- Native PDO failure metadata was flattened at Connection::recoverFromExecutionFailure, then again at Executor::runCompiledObserved/raw/observed wrappers. Add nullable nativeSqlState()/nativeDriverCode() on existing DBException; preserve metadata through ConnectionException and QueryException factories without changing prior arguments or messages. Validate code format, do not copy errorInfo[2] or introduce raw PDO exception chaining. Unknown remains null; SQLSTATE 23000 alone is not unique classification. Real SQLite raw and builder duplicate regression plus non-native error test. Existing transaction exception previous chains remain intact; exact target classification, observer vs native failure boundaries, native driver coverage, and rollback state remain B02/B04 work. TYPE-01, DATA-01/02, SEC-01, OBS-02 partial. Hosted QA pending.

### B03a–b (initial native claim path) — PostgreSQL and SQLite

- Add QueryBuilder/Executor::insertIfAbsent using the existing structured insert payload and dialect-specific targeted UPSERT DO NOTHING; return true/false from single-row affected count, invalidate builder cache only after insert. Validate row keys, nonempty target, presence and duplicates; let native engine infer the matching unique constraint. Unsupported engines fail explicitly at this stage. No extra production type, parallel SQL compiler, pre-read, or broad ignore. Tests cover duplicate within owning transaction, unchanged existing payload, later insert, other unique/CHECK/non-unique-target errors and malformed input. Existing mutation contracts unchanged.
- This is initial implementation, not full native acceptance: independently concurrent connections, compound keys, triggers that deliberately suppress insert, SQLite count_changes, PostgreSQL target/index semantics, rollback/cache/pretend and custom observer behavior still require B04/B06 review. Zero native affected rows is only a reliable duplicate indicator on tables/configurations without insert-suppressing triggers; exact-target contract for those configurations is unresolved, not a universal guarantee. MySQL/MariaDB and SQL Server remain unsupported explicitly until B03c/d prove reliable semantics. B01 full inventory/semantic audit and B02 classification remain open. Hosted verification pending; no workflow or policy change.

### B02b — conservative native uniqueness classification and retry boundary

- Add DBException::isNativeUniqueViolation(driver) for proven native state/code combinations: PostgreSQL 23505; MySQL/MariaDB 23000/1062; SQLite 23000/1555 or 2067; SQL Server 23000/2601 or 2627. Generic SQLite 19, generic class 23, nonunique constraints and unknown engines are not classified as unique. This identifies violation category, never exact constraint target; no diagnostic-string parsing. Synthetic metadata matrix tests across five engines, unknown and unrelated failures. Native per-engine tests and target identity are still required.
- Move successful-operation accounting and affected-row normalization outside native PDO retry catch, so post-execution failure cannot trigger query replay via custom policy. Genuine native query retry path unchanged. Review remaining observer/transaction failure paths in B04. No suppression or gate change; hosted verification pending.

### B01c — resolve first analyzer regression batch

- Prior head `169aba1` hosted [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48274322325): all six QA cells, clean install and benchmarks passed; all three analysis lanes failed. PHP 8.6 Psalm 10 errors (five type findings and remaining taint findings), 455 informational issues. Preserve gates and address remaining taint flows separately.
- Make pluck's unused unkeyed label non-null; annotate deliberately mixed native metadata before runtime narrowing; validate claim row keys without copying mixed values. No analyzer suppressions. Hosted verification pending. B01 semantic inventory remains open.

### B04a — non-replayable atomic claim execution

- Thread an execution-local retry permission through the existing compiled INSERT, Runwire binding and native recovery pipeline. Claims bypass custom retry policies even outside transactions; legacy query behavior remains unchanged. No mutable per-connection retry override or extra query. Reject pretend claims rather than produce a simulated duplicate. Add SQLite regression for custom-policy bypass and pretend mode. Acknowledgement-loss, observer/cache handling and native transaction matrix remain open; hosted verification pending. PERF/COMPAT/DB/OPS partial.

### B02c — centralize structured native classifiers

- Move unique-violation code mapping to existing DriverProfile; retain DBException public accessor. Consume structured wrapped metadata before legacy transaction message hints, so a known uniqueness error with misleading text cannot become a retryable transaction conflict. Preserve legacy unstructured fallback; observer provenance and sanitization still require separate acceptance. Add wrapped serialization and misleading unique-message regressions. Hosted verification pending; B02 remains open.

### B03e — repository policy boundary

- Audit discovered RepositoryQuery::__call executes the underlying builder method before rejecting a non-fluent return. Explicitly block new insertIfAbsent before execution; make existing blocked mutation names case-insensitive to match PHP method dispatch. Add no-write regression including case variant with a foreign tenant. Consumers wanting raw atomic claims must use an explicit builder boundary; repository-aware claims are out of scope until policy semantics are proven. Hosted verification pending.
- Hosted B01c (`b9672bf`) [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/48276095800/job/148206230607): PHPStan PASS, Psalm 9 security findings (7 SQL, 2 callable); 451 other informational issues. No reported type errors remain at that checkpoint. Trace review ongoing; no source/sink suppression. Superseded CI is not qualification.

### B02d — atomic claim diagnostic boundary

- Make the new execution-local flag explicitly identify atomic INSERT claims (unreleased API), reject misuse on other query types, and redact native failure text at the connection wrapping boundary while retaining SQLSTATE/vendor code and fingerprint. Legacy native error messages remain unchanged pending compatibility/security review. Add a SQLite trigger-generated secret diagnostic regression. This does not claim global log/event payload redaction or observer provenance completion. Hosted verification pending.

### B01d — hosted QA and type/complexity regressions

- `6d4ae58` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48277341780): six QA lanes failed Pint only (Pest passed), three analysis lanes failed. PHP 8.6 PHPStan 3 (Connection class complexity, claim function complexity, classifier return type); Psalm 11 (9 taint, 2 closure return types). Docs, native transport, downstream smoke and clean install passed.
- Move compiled result normalization into existing ConnectionResultNormalization concern; isolate claim input validation in existing ExecutorInternals; order classifier methods and normalize mixed native metadata at typed boundaries rather than redundant annotations. Correct regression closure return types. No new files, no behavior/gate changes; hosted verification pending. Remaining nine taint flows still open.

### B07f.1 — repository fluent dispatch hardening

- Introduce a literal canonical allowlist of current in-place QueryBuilder fluent methods at the existing repository dispatch boundary, validate replay as well as initial dispatch. Non-fluent methods (including direct __call of otherwise explicitly exposed terminals and private/constructor methods) now fail before execution; raw()/builder() remains the explicit bypass. Preserve case-insensitive fluent calls and normal replay. Add regression proving no terminal mutation occurs and fluent replay succeeds. Targets two reported callable taint paths; hosted acceptance pending. Compatibility decision: rejected terminal calls previously could execute before throwing; this side effect is intentionally removed. No taint suppression.

### B07i.1 — structured mutation identifier boundary

- Reviewed SQL taint trace from database-derived repository keys through upsertUpdate and MariaDB compiler into nested SQL. QueryPayload previously normalized uniqueBy/upsertUpdate as merely nonempty strings; dialect identifier wrappers can pass expression-like strings through. Validate both lists as canonical plain qualified identifiers during existing normalization, before compilation across all dialects. No extra query or second validation pass. Explicit raw SQL remains separate; no new taint escape. Regression rejects expression/operator fragments in either field. Hosted verification pending; other SQL paths remain open.

### B04b — native nested atomic claim acceptance

- Extend real PostgreSQL/SQLite matrix with composite unique target, duplicate inside a caller-owned nested savepoint, inner insert rollback, reuse of rolled-back key, preservation of earlier/later writes and independent tenant key, outer rollback and transaction-level checks. No runtime changes, skips or artificial fallback. This is test coverage only until hosted passes; concurrent-process and trigger suppression cases remain open.

### B01e — hosted follow-up callback contract

- Superseded B01d analysis [PHP 8.5](https://github.com/infocyph/DBLayer/actions/runs/48278384304/job/148214172668) reduced PHPStan to one test-only pretend callback contract error and Psalm to nine security findings (before B07f.1/B07i.1). Align callback to actual Connection argument and void return; type new payload test closure. No changes to production behavior or analyzer settings. Exact-head QA pending.

### B01f / B07i.2 — validated SQL identifier contract

- Hosted checkpoint `81cc66c`: all six QA lanes, clean install, benchmark jobs, docs, transport and downstream smoke passed; PHPStan one QueryPayload class complexity finding, Psalm seven SQL taint findings (callable findings resolved). [Analysis](https://github.com/infocyph/DBLayer/actions/runs/48279152603/job/148217004103).
- Use the existing validatedIdentifier boundary for the two mutation lists without a conditional in generic string normalization. Declare its actual runtime allowlist as a SQL-specific taint sanitizer (not an issue suppression, baseline, or raw SQL trust marker). Existing malicious identifier regressions cover the rejected expression syntax. Binding values, raw fragments and arbitrary SQL remain tainted. Hosted verification pending.
- [Release workload](https://github.com/infocyph/DBLayer/actions/runs/48279152114) ran and failed its unchanged 2% gate: median matched-pair successful-RPS regression 10.43% at concurrency 1 and 3.91% at concurrency 4; concurrency 2 improved 56.12%. Investigate matched evidence before attributing to code; B08 remains open.

### B03b.1 — strict SQLite schema-level conflict policy

- Give atomic claims their own internal insert payload mode and compiler hook rather than overloading legacy UPSERT. PostgreSQL reuses targeted DO NOTHING; SQLite emits INSERT OR ABORT with targeted ON CONFLICT DO NOTHING, so unrelated schema-level IGNORE/REPLACE policies do not silently coerce or suppress ordinary constraint errors. Other compilers fail closed. Legacy INSERT/UPSERT/IGNORE compilation unchanged. Add SQLite schema policy regression. Trigger suppression and count_changes still unresolved; hosted verification pending.

### B05b.1 — static targeted conflict capability and immutable metadata reuse

- Distinguish targeted INSERT conflict syntax from broad INSERT IGNORE/UPSERT using additive driver capability (default false for custom implementations). Built-in PostgreSQL/SQLite opt in; other engines remain false. Executor dispatches through capability rather than driver-name list. Immutable declared capability instances are reused per built-in driver (registry already caches driver objects); existing with-methods preserve the new flag. No server query, runtime capability discovery or global mutable session cache added. This flag describes compiler support only, not proof of trigger-safe exact outcome or server-version compatibility. Real version/operation-aware RETURNING acceptance remains B05b. Hosted verification pending.

### B04c / B03b.2 — snapshot native claim outcomes before observers

- Route atomic compiled INSERT through existing execution lifecycle with an integer outcome captured directly from its native statement before query recorder/executed observers, and no retry. Existing native error wrapping, budget/security, write routing and transaction/cache guard remain shared. Legacy typed execution no longer carries the claim flag through unrelated calls.
- SQLite count_changes result sets are consumed using fixed numeric fetch mode and strict single-row count shape; no extra SQL, and telemetry receives normalized affected count. Unexpected result sets fail explicitly. Add SQLite count_changes test with nondefault fetch mode. This does not resolve deliberate trigger suppression or observer exceptions after a committed mutation; hosted verification pending.

### B07i.3 — SQL Server SHOWPLAN binding boundary

- Intermediate hosted analysis on `9fe5892`: PHPStan zero; Psalm two SQL taint findings, both through SQL Server SHOWPLAN interpolator (production direct-query sink and PDO test double). [Analysis](https://github.com/infocyph/DBLayer/actions/runs/48282770678/job/148229701168).
- Validate normalized named binding keys and reject duplicates; verify PDO quote output is exactly one quoted SQL literal (including optional Unicode prefix, doubled quotes, no NUL). Model these actual runtime validation boundaries with SQL-only taint escape annotations, not blanket interpolation or sink suppressions. Preserve nested T-SQL block comments so placeholders within comments cannot be interpreted as executable substitutions. Add nested-comment, duplicate/invalid key and unsafe quote-output tests. Full raw SQL remains tainted. Hosted verification pending.

### B01g — restore zero-skip policy and fix hosted QA

- `5c6ecb4` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48283436356): Psalm passed, PHPStan one test-only unused return union; all six QA jobs failed skip scanner (three taint-escape annotations), Pint method order and PHPCS unused test arguments. Pest passed. Docs, transport, downstream smoke and release performance passed, with unchanged performance gate.
- Remove all three newly introduced taint-escape annotations; keep actual runtime validation and regressions. No scanner allowlist, suppression or exemption. Correct compiler method order and quote-double signature/unused parameters. The previous green Psalm result depended on sanitizer annotations disallowed by this repository's scanner; taint reappearance is expected until a policy-compliant solution is verified. Hosted verification pending.

### B04d — register claim cache invalidation before observers

- Snapshot automatic cache dependency tags before executing the builder mutation; thread them through the existing atomic compiled lifecycle. After proven native insertion (integer 1), register commit-deferred invalidation or perform it for autocommit before recorder/executed observers, outside the PDO retry catch. Duplicate outcome performs no invalidation. No extra query or cache work on cache-disabled claims. Legacy mutation APIs unchanged. Add cached read from executed observer regression. Event listeners already isolate their own failures via Events diagnostics; recorder/commit failure and ambiguous acknowledgement handling still require acceptance. Hosted verification pending.

### B03c.1 — native MySQL-family exact-target evidence

- Add native engine matrix probe with a primary key and unrelated unique key: both conflicts expose SQLSTATE 23000/native code 1062, so classifying either as a requested-target duplicate would be unsafe. MySQL additionally probes GET DIAGNOSTICS constraint/table identity on the same native PDO handle immediately after failure. MySQL 8.4 manual explicitly documents those fields as empty for nonsignal conditions: https://dev.mysql.com/doc/refman/8.4/en/diagnostics-area.html. MariaDB evidence is kept separate; no assumption its diagnostics match MySQL.
- Keep both driver capability flags false. Do not use message parsing, INSERT IGNORE, no-op update or post-error existence check as proof. Evaluate schema-proven single-unique-key/no-trigger strict InnoDB restriction or an explicitly revised locking contract only after native evidence and review; do not enable unsupported multi-unique targets. Hosted verification pending. B03c remains open.

### B03d.1 — SQL Server conditional insert native probe

- Test native single-statement INSERT SELECT WHERE NOT EXISTS with UPDLOCK/HOLDLOCK on a real unique key and OUTPUT inserted.id: insertion, duplicate, subsequent write inside caller-owned transaction and unrelated unique violation. This is characterization only, not a production capability enablement. Validate key/index metadata, nullable/collation semantics, trigger/IGNORE_DUP_KEY behavior, XACT_ABORT, and concurrent independent sessions before selecting implementation. Same-handle MySQL diagnostics read fixed to avoid session-local variable lookup on a read replica. Hosted verification pending.

### B01h — clean hosted analysis checkpoint

- `357bd4d` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48288901697): all three analysis lanes passed (PHPStan, Psalm, Composer audit); all six QA lanes failed solely on AbstractSqlCompiler class attribute separation (extra blank line). Skip directive scanner, Pest, PHPCS, Rector and remaining QA checks passed. Docs, downstream and native transport passed. Remove the extra blank line. No detector configuration or suppression change. Exact-head verification pending.

### B06a — independent native handles and bounded claim contention

- Add real PostgreSQL and file-backed SQLite tests using separate connections and native lock timeout. An uncommitted winning row forces a same-key contender to throw (not false); after commit the contender gets false, after rollback the contender gets true. Verify owner transaction remains active, contender has no managed transaction and persisted row values reflect the correct owner. No sleeps, no automatic retry, no skips. This establishes bounded two-handle contention, not concurrent-process winner election. Hosted verification pending.

### B03d.2 — compile SQL Server conditional claim candidate

- Following the passing B03d.1 native probe, add conditional INSERT SELECT from the canonical one-row VALUES payload, OUTPUT inserted key, and UPDLOCK/HOLDLOCK target predicate. Reuse parsed INSERT shape with existing MERGE compiler; each input binds once, composite key and nullable equality expressed explicitly. Add compiler regression for SQL, bindings and disabled capability. This is deliberately not enabled at runtime: actual unique index identity, conversion/collation parity, filtered/disabled/IGNORE_DUP_KEY indexes, trigger effects, native output consumption, XACT_ABORT and concurrent acceptance remain prerequisites. No change to legacy MERGE semantics. Hosted verification pending.

### B06b — barrier-synchronized independent process acceptance

- Reuse existing Linux release harness readiness barrier and worker-reaping utilities (no new process subsystem/dependency). Three forked workers initialize independent PostgreSQL or file-backed SQLite handles before a common release, each claims the same key with a distinct value. Assert one true, two false, one persisted row and winning value. Native statement/lock and process alarm bound execution, with child exit and test-owned path cleanup. No sleep-based scheduling assumption or skips; hosted acceptance pending. B06 remains open for other engines and further fault cases.

### B03d.3 — qualify generated SQL Server conditional INSERT

- Replace the handwritten B03d.1 SQL in the existing native integration probe with the B03d.2 compiler output, retaining all insertion, no-update conflict, caller transaction continuation and unrelated duplicate assertions. Execute the generated binding order directly on the primary PDO until production eligibility/outcome handling is implemented. This checks the real candidate SQL without prematurely enabling the capability. Hosted verification pending.

### B04e — preserve native write accounting before cache work

- Record native query/write statistics and sticky-primary state before registering or performing successful claim cache invalidation, while retaining invalidation before the recorder/executed observer and outside the retry catch. This preserves write-routing state if a cache callback fails after actual insertion; no extra cache work for duplicates or disabled caching. Add warm shared-cache regression for duplicate, rollback and commit. A failed cache invalidation can still leave cache entries stale and must be surfaced; recovery contract remains open. Hosted verification pending.

### B02e — native metadata precedence at generic wrapping boundaries

- Apply structured metadata precedence to raw PDOException with populated errorInfo as well as DBLayer wrappers; misleading diagnostic text cannot promote native integrity failures to retryable transactions. Generic DBException::fromThrowable now preserves already-supported safe state/vendor metadata for PDO or DBLayer exception inputs while maintaining its legacy previous-exception/message contract. Add synthetic native duplicate containing a deadlock string and generic wrapping regression. Legacy unstructured message hints remain for compatibility; global diagnostic redaction and observer provenance remain open. Hosted verification pending.

### B05a.1 — validate low-level claim payload shape

- Enforce single row, nonempty distinct present conflict columns, unqualified row keys and absence of update/returning overrides in the existing shared MutationCompiler boundary. Direct QueryPayload/driver compiler users can no longer bypass the new claim shape contract. Existing legacy mutation modes unchanged. Add three-dialect direct-payload regressions. This validates shape, not actual native unique index identity. Hosted verification pending.

### B05a.2 — document candidate mutation and capability boundaries

- Update public query builder and capability documentation to distinguish an inserted row in the current transaction from durable commit, a duplicate from native failure, and native targeted syntax from actual schema/engine eligibility. Explicitly mark trigger ambiguity and unsupported engines; candidate is not production-migration-ready. No claim of full B05 completion. Hosted docs verification pending.

### B01i — hosted failures and worker diagnostics

- `1696b55` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48291605972): PHPStan passed, Psalm six MissingThrowsDocblock findings, QA failed on new SQLite process contention test (2 of 3 children failed, 1164 tests passed in PHP 8.6 stable). PostgreSQL process election, bounded contention, compiled SQL Server probe, cache regression and all other QA tools passed in that cell. Docs/transport/downstream passed; performance was in progress at inspection.
- Correct exception documentation at actual escaping boundaries and preserve child exception diagnostics in test-owned files for failed process assertions. Do not relax winner count or retry the test. SQLite connection startup currently resets busy_timeout to zero despite PDO ATTR_TIMEOUT; correct that in B04f. Hosted verification pending.

### B04f — preserve SQLite native lock-wait baseline

- SQLiteDriver previously overwrote PDO's configured busy_timeout with zero on every new handle and on request reset when no query timeout was active. Preserve the native initial value per PDO via WeakMap, apply an explicit query budget when set, and restore the initial value when cleared/reset. Weak keys do not retain closed handles; baseline read occurs once per native handle, not per query. Add native test for explicit PDO timeout, override, clear and runtime reuse. No changes to other drivers or claim retry behavior. Expected to resolve B06b SQLite child contention failures; verify through hosted tests with diagnostics, not assumption. B04 remains open.

### B04g — carry claim provenance in immutable compiled queries

- Preserve atomic claim mode on CompiledQuery itself rather than relying on a separate caller-supplied retry flag across public runCompiled, Executor and Runwire binding. Built-in compiler sets it only for claim INSERT payload; legacy constructors default false. Direct compiled execution now retains no-replay and pretend restrictions, and rejects disabled driver capability (including the SQL Server candidate). Low-level raw SQL remains an explicit separate API. Add direct compiled custom retry policy regression and compiler metadata assertion. No new source type. Hosted verification pending.

### B04h — unify claim provenance and cache dependency

- Replace the unreleased boolean compiled claim flag with nullable logical claim-table metadata (null for all legacy compiled queries). Derive the cache tag at the connection boundary from that table, restoring original one-argument runCompiled/runCompiledObserved contracts and removing separate tag plumbing through QueryBuilder and Executor. Custom compiler claiming support must preserve metadata or fail before execution. No extra query, no invalidation for duplicate. Direct compiled claim cache regression added. Existing cache tag identity uses logical table names; this change preserves that convention rather than changing legacy prefix identity. Hosted verification pending.

### B06c — consumer handoff source inventory (first focused pass)

Read actual consumer main trees and focused persistence methods at Foundation `250456f`, Omnibus `b70110f`, CacheLayer `daee641`, OTP `4e29939`; also Foundation PR #24 head `6ffa655`. No consumer changes authorized or made. This is a focused call-site audit, not whole-consumer release certification.

| Consumer / files and methods | Disposition / owner |
|---|---|
| Foundation `Auth/Adapter/DBLayer/OAuth/DBLayerEpicrypt{AccessTokenStatus,AuthorizationCode,JwtReplay,OAuthAuthorization}Store::{create,consume}` | Four direct candidates; PR #24 uses `upsertReturning(..., ['id'], [], ['id'])` in PostgreSQL branch, legacy catch/read paths remain for other engines. Migrate only when exact claim contract and supported schemas verified; retain deterministic persisted IDs and error propagation. Foundation owner after DBLayer release. |
| Foundation `DBLayerEpicryptRefreshTokenStore::{create,insert,rotate}` and `DBLayerFamilyTokenStore::rotateTokenIfActive` | `create` duplicate handling is candidate; rotation performs transactional existing-state validation, replacement insertion and prior token transition, so cannot replace whole operation with claim. Preserve transaction/lock and failure semantics. |
| Foundation `DBLayerEpicryptPersonalAccessTokenStore::{create,serializeSubject,revoke,revokeAll,touch}` | Subject serialization is a multi-operation invariant, not removable by one-row claim. Main has catch around subject row insertion; PR #24 adjusted serialization. Retain subject lock and identity, integrate a safe marker claim only when verified. Role/permission `assignRole`, `assignPermissionToAccount`, `assignPermissionToRole` and `save` reviewed as follow-up candidates; no blanket conversion of upsert semantics. |
| Omnibus `Integration/DBLayer/DBLayerFailureStore::{add,claimRetry,markRetrySent,releaseRetry}`, `DBLayerTransport::{send,receive,acknowledgeWorkflow,release}`, `DBLayerWorkflowStore::{createBatch,createChain,claimPending,confirmDispatched,markHandled}`, `AfterCommitDispatcher::dispatch` | Failure add currently upserts identity before conditional newer-version update; potential marker migration only with version/lock behavior preserved. Delivery/workflow claims use conditional updates, fencing and shared transaction ownership; do not replace these with insertIfAbsent. Owner Omnibus; rerun durable failure/workflow matrix after DBLayer publication. |
| CacheLayer `Cache/Adapter/PdoAtomicOperations::{atomicSetIfAbsent,atomicInsertIfMissing,atomicCompareAndSet,atomicGetAndDelete}`, `PdoCacheAdapter::upsertChunk`, `PdoTagGenerationStore::insertIfMissing`, `Cache/Lock/PdoLockProvider::{acquire,refresh,release}`, `Node/Adapter/NodeSqliteAtomicOperations` | Keep native SQL/transaction implementations; DBLayer already requires CacheLayer, reverse mandatory dependency would create a cycle. TTL, tag generation and CAS/lock ownership require richer semantics. No mandatory change; audit native duplicate classification independently in CacheLayer if needed. |
| OTP `TOTP::advanceReplayState`, `HOTP::advanceReplayState`, `AOTP::{issue,verifyWithResult}`, `Support/CacheLock::{advance,consumeOnce,consumeReserved,reserveOnce,transition}`, `RecoveryCodes::consume`, `Stores/InMemoryRecoveryCodeStore::consume` | CacheLayer authentication-state/atomic interfaces and recovery store contract own state transitions; OTP composer requires CacheLayer ^4.2, no DBLayer dependency. No direct migration or reverse dependency; verify indirectly through Foundation/CacheLayer integration. |

Handoff inventory is partially satisfied; exact native eligibility, Foundation branch evolution, other assignment/consumable stores, published artifacts and migration tests remain open. B09 remains deferred. No consumer repo edits.

### B01j — hosted complexity and native timeout follow-up

- Intermediate `8fb2b2a` [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/48294001871/job/148268896252): Psalm passed, PHPStan one AbstractSqlCompiler cognitive complexity (81/80). Remove redundant ORDER BY direction fallback; immutable QueryPayload::normalizeOrders already rejects all directions other than case-insensitive ASC/DESC, including with() reconstruction. No scope change or new helper. Existing invalid-order tests remain. Resolve SQLite WeakMap offset nullability raised in review by retaining the checked integer locally. No suppressions. Hosted verification pending.

### B01k — restore native timeout test contract and narrow scope

- `df9ed9b` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48294744564): all analysis lanes passed; all six QA failures stem from the old pooled SQLite timeout test expecting zero instead of the native baseline (60000 in PHP 8.6 stable). New independent-process tests passed. 1167 tests passed, one failed; all other QA tools passed in that lane. Update the old test to capture the actual native baseline before overriding it. Keep the explicit 3000ms regression and worker election coverage.
- Maintainer direction: DBLayer only. Historical downstream inventory is retained for traceability, but further consumer review, migration and handoff are not acceptance requirements for this PR. Existing hosted checks remain intact; no external repository changes. B09 publication deferred.

### B05b.2 — operation/version-aware native projection discovery

- Add explicit current-write-server native INSERT/UPSERT RETURNING capability inspection using existing DriverProfile and ConnectionMonitoring. SQLite >=3.35, MariaDB >=10.5 (handle compatibility-prefixed server version), PostgreSQL INSERT >=8.2/UPSERT >=9.5, SQL Server OUTPUT >=9/MERGE >=10. Unsupported operations/versions return false. Memoize server attribute per weak PDO key; reconnect cannot reuse metadata from old physical handle. Reuse existing EXPLAIN version lookup. No per-query probe or legacy fallback change. Unit boundary matrix and real five-engine connection/reconnect test added. Sources: https://www.sqlite.org/lang_returning.html and https://mariadb.com/docs/server/reference/sql-statements/data-manipulation/inserting-loading-data/insertreturning and https://www.postgresql.org/docs/9.5/sql-insert.html. Native projection eligibility is distinct from atomic claim eligibility. Hosted verification pending.

### B02f — transaction exception native metadata continuity

- Preserve safe native SQLSTATE and vendor code through TransactionException::failed, including already wrapped query exceptions; retain previous-exception/message compatibility. Extend SQLite uniqueness classification to extended SQLITE_CONSTRAINT_ROWID (2579); base SQLITE_CONSTRAINT 19 remains ambiguous, never unique by itself. Add 15-case five-engine structured metadata regression with unrelated FK/NOT NULL and generic integrity failures. No duplicate key identity inference or changes to transaction retry policy. Hosted verification pending.
- Intermediate B05b.2 checkpoint `61b1580`: all three analysis lanes and five of six QA lanes passed at inspection; last QA lane was running. Full exact-head qualification remains open.

### B03a/b.1 — reject trigger-ambiguous and nonordinary claim tables

- Carry the actual compiled physical table alongside logical cache identity. On the same native write handle, before executing a claim, inspect PostgreSQL pg_class/pg_trigger or SQLite pragma_table_list/main+TEMP trigger catalogs. Reject rewrite rules, nonordinary tables, user triggers (including TEMP triggers on main), and unsupported SQLite attached targets; preserve native constraint inference and no row existence check. SQLite catalog requires 3.37+. Native diagnostics still tested through named CHECK constraint, and both engines gain actual suppression-trigger regression.
- Deliberate conservative eligibility restriction for unreleased API: catalog preflight adds one native metadata query per claim and requires quiescent schema/session DDL. It does not establish concurrent-DDL synchronization, and PostgreSQL long-lived transaction catalog snapshots require the same schema-stability contract. No unsafe cache of eligibility. This performance/capability trade-off must be reviewed and measured before release; MySQL-family and SQL Server remain disabled. Hosted verification pending.

### B01l — catalog guard analyzer follow-up

- `361b674` hosted [analysis](https://github.com/infocyph/DBLayer/actions/runs/48298211647/job/148283587817) PHPStan passed; Psalm reported redundant null fallback and impossible unset assertion on readonly claimPhysicalTable already narrowed before the closure. Remove redundant fallback; no suppression. QA was still running at inspection. Exact-head verification pending.

### B03c.2 — restricted MySQL/MariaDB strict native claim implementation

- Add separate strict-INSERT claim capability (not a targeted conflict syntax flag). Share only proven MySQL-family protocol behavior: actual SHOW CREATE resolves session shadowing; native catalog must prove ordinary InnoDB table, exactly one full-column unique index matching the complete target, strict SQL mode, enabled unique/FK checks (and MariaDB CHECK checks), no triggers, direct schema/table TRIGGER grant visibility. Unknown/role-only/global-only metadata and multiple unique keys fail closed. No localized error-message parsing, broad ignore, no-op update, or post-error row lookup. Only native execute 23000/1062 in proven eligible schema is an expected duplicate. Quiescent schema/session DDL requirement from B03a/b applies.
- Preserve compiled target columns, separate syntax and strict claim capabilities, existing cache and transaction ownership, and no retry. Add real MySQL/MariaDB FOUND_ROWS on/off and transaction continuation, unrelated NULL/truncation, competing unique index and nonstrict rejection tests. This is a deliberately restricted implementation, not general multi-unique support. Metadata visibility restrictions require maintainer review and native qualification; performance evidence pending. Source: https://dev.mysql.com/doc/refman/8.4/en/information-schema-triggers-table.html. Hosted verification pending.

### B01m — strict claim hosted QA follow-up

- `920a368` [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/48299229468/job/148287219868) PHPStan passed, Psalm one missing LogicException declaration in strictClaimIndexRows. [PHP 8.6 stable QA](https://github.com/infocyph/DBLayer/actions/runs/48299229468/job/148287220020) Pest passed, Pint reported two style issues (blank line before statement and class element order). Correct declarations and formatting; update capability docs for distinct strict INSERT strategy. No gate relaxation. Exact-head hosted verification pending.

### B03d.4 — restricted SQL Server conditional claim runtime

- Enable the locked conditional INSERT/OUTPUT path for an exact enabled unfiltered unique B-tree key with nonnullable, noncomputed, nonidentity native integer columns and exact in-range PHP integer values. Validate all index key columns; reject triggers, RLS, temporal/memory-optimized tables, IGNORE_DUP_KEY, and missing database VIEW DEFINITION visibility. No unrelated duplicate-code conversion. Simplify predicate to nonnullable equality; consume native OUTPUT count and close claim cursors before observers. Compiled claim target retains key values for conversion checks. Native composite key/XACT_ABORT/invalid target and IGNORE_DUP_KEY tests added.
- Deliberate initial restriction: string, nullable, generated/identity keys and ambiguous metadata fail closed. Broader conversion/collation semantics and concurrent native acceptance remain open. All engines require quiescent schema/session DDL. Hosted verification pending; no new source files or dependencies.

### B01n — native five-engine hosted QA follow-up

- `005c71b` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48300528095): all three analysis lanes passed, six QA failures from Pint blank-line policy and Rector ForeachToArrayAnyRector, not Pest. PHP 8.6 stable Pest and all other QA tools passed. Docs/native transport/installed smoke passed. Correct both reported findings with no gate changes. Exact-head confirmation pending.

### B06d — all-five-engine independent claims and savepoint qualification

- Expand existing real independent-handle contention, barrier-synchronized three-process winner election and composite nested-savepoint claim tests from PostgreSQL/SQLite to all five built-in engines. Configure strict mode on MySQL-family handles and bounded native lock/statement timeouts on competing handles. Preserve exact one winner, no false result on lock timeout, rollback/commit distinction, no mutation of winner row and parent savepoint ownership. Reuse existing test harness; no skip, new dependency or test-only retry. Hosted verification pending.

### B07i.4 — rate-limit identity isolation and monotonic expiration

- SEC-01/02/03, MEM-02: focused security/runtime sweep identified RateLimiter::reset matching all descendant colon-delimited keys rather than only the requested logical identity, unintentionally clearing unrelated active limits. Require the final TTL separator at the exact identity boundary, retaining all windows for other keys. Use process-monotonic elapsed seconds for local fixed windows to avoid wall-clock jumps changing expiration; no clock abstraction or dependency for this internal elapsed-time computation. Update deterministic expired-bucket fixture and add nested-key isolation/continued rejection regression. Existing per-worker scope, capacity and check semantics unchanged. Hosted verification pending; full SEC/MEM register remains open.

### B04i — enforce native failure signaling at claim boundary

- DATA-01/SEC-01: the public native PDO handle can be switched to silent/warning error mode even though default connection configuration uses exceptions. A failed execute returning false could otherwise yield zero affected rows and masquerade as an expected duplicate. Reject non-exception mode before claim catalog or mutation execution, including direct compiled claims and user-mutated handles. Add SQLite regression proving no mutation in silent mode and successful claim after restoring exception mode. Legacy nonclaim operations are unchanged. Hosted verification pending.

### B08a — measure native claim hot paths without weakening existing gates

- Add candidate-only PHPBench subjects for SQLite successful claim, duplicate hot key and ordinary single INSERT on the same dedicated warmed statement-cache connection and schema. Each fresh insert uses a distinct increasing ID, duplicate uses the seeded winner; unexpected outcomes fail the benchmark. No cache, transaction or setup work added to measured loops beyond production calls. Existing matched release-performance baseline/threshold and workloads unchanged. These microbenchmarks quantify local overhead, not network round trips or contention throughput; full host claim workload evidence remains open. Hosted verification pending.

### B01o — strict monotonic time operand typing

- `4e8859d` [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/48302432699/job/148298205677): PHPStan passed, Psalm two InvalidOperand findings for elapsed seconds. Make the monotonic conversion explicitly float in implementation and expired-window fixture; preserve elapsed-time and isolation behavior. No suppressions. Hosted verification pending.

### B01p / B06e — isolate native worker interpreters and benchmark order

- `5f1462f` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48302865778): all three analysis and benchmark lanes, clean install, docs and native transport passed. PHP 8.6 stable Pest 1216 passed/one failed: SQL Server forked workers reported ODBC TCP 08S01 during SET setup, before readiness/claim. Other QA failure: benchmark property ordering. Reorder benchmark property; replace inherited PHP worker state with exec of a fresh CLI interpreter for all engines, preserving the same readiness barrier, independent connections, deadline and exact winner assertions. Pass test config through private 0700 directory/0600 file, not command arguments; parent cleans up. No driver/test skip, retry, or widened gate. Native worker process-state hypothesis requires hosted confirmation.

### B03b.2 — validate SQLite native integrity settings

- Extend the existing single catalog preflight to reject ignore_check_constraints mode and foreign-key-bearing tables when native foreign_keys enforcement is off. Read the actual write handle's PRAGMA values in the same catalog statement; no extra SQL round trip, no global connection policy or legacy mutation change. Test disabled/enabled FK and CHECK settings, genuine native constraint failures, unchanged row count and subsequent successful/duplicate claims. The existing INSERT OR ABORT targeted syntax already overrides schema IGNORE/REPLACE policies. Hosted verification pending.

### B01q — remove untrusted worker input from SQL and file paths

- `96ff625` [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/48304234353/job/148304366811): PHPStan one config key type finding and Psalm 14 findings (tainted argv file/SQL paths and related flows). Parent child branch changes working directory to the private test-owned path before exec. Worker uses fixed relative config/barrier/result names, fixed dedicated test table, and finite three-value worker identity. Normalize decoded config to a string-key map with explicit rejection of invalid keys. No user-supplied path or SQL identifier reaches a sink; no analyzer annotations, skips or exemptions. Shared native CI databases use a dedicated process-claim test table only once per driver per job. Hosted verification pending.

### B04j — reject impossible native claim outcomes at the connection boundary

- Validate the consumed native count before successful lifecycle accounting or any boolean conversion. All native claim paths require 0/1; MySQL-family successful strict INSERT must return one, since only the separately proven native duplicate exception may return zero. Unexpected successful zero or out-of-range count raises an explicit configuration/contract failure, including direct compiled callers. Existing native real-engine outcome tests retained; add synthetic out-of-range PDO result-boundary cases. No new public type or query. Hosted verification pending.

### B04k — separate known native outcome from immediate post-execution failure

- After a claim's native result is established, catch failures only in immediate success accounting (cache resolution/invalidation and recorder) and raise an explicitly nonnative DBLayer exception with nullable atomicClaimInserted() metadata. Preserve that outcome through existing query/transaction wrappers. Never transfer arbitrary observer PDO diagnostic codes or text into native claim classification. Driver transaction classifier excludes proven post-execution outcomes; ordinary operations preserve existing behavior. Test a cache resolver throwing a synthetic 1062 and verify redaction, known insertion, persisted row, and subsequent expected duplicate. Document that known insertion is not durable outer commit; deferred after-commit callback failures remain a transaction-level recovery issue. Additive metadata rather than a new exception class. Hosted verification pending.

### B01r — hosted complexity and test typing follow-up

- `ad26de1` [PHP 8.6 analysis](https://github.com/infocyph/DBLayer/actions/runs/48305616993/job/148309620346): PHPStan one runRetryableOperation complexity finding (15/12), Psalm five test-only typing findings. Keep post-execution error conversion in the existing markExecutionSuccess owner; pass nullable proven outcome, simplify retry loop and avoid new helpers. Correct never-returning cache resolver, PDOStatement generic type and three override attributes in synthetic boundary test. No gate change, no removed assertions. All three benchmark jobs, docs and native transport passed at that checkpoint; exact-head verification pending.

### B01s — fresh-interpreter native acceptance and remaining style corrections

- `ad26de1` [PHP 8.4 stable QA](https://github.com/infocyph/DBLayer/actions/runs/48305616993/job/148309620480): Pest passed (including the full five-engine process election, SQLite integrity settings and post-execution outcome regression), skip scanner, reference integrity, duplicate/comment checks and Rector passed. Only Pint DBException static/instance method order and PHPCS forbidden CLI exit remained. Reorder methods and reuse existing release-worker termination helper on failure; successful fresh interpreter returns naturally. No gate or test relaxation. Full six-cell exact-head acceptance remains pending.

### B01t — review-thread root causes in test infrastructure

- Reuse existing ArrayNormalizer::stringKeyArray for decoded worker config; retain explicit rejection if any key is discarded. Remove mixed-value fixture assignment and duplicate normalization. Separate native affected-count validation from cursor/result consumption; cover impossible -1 and 2 directly and preserve end-to-end result normalization assertion using a real SQLite two-row PDO statement instead of a PDOStatement subclass (whose inherited IteratorAggregate purity contract triggered review). No suppression or assertion weakening. Hosted verification pending.

### B04l — transaction notification ownership and committed cache visibility

- `693cfe5` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48306744406) passed all six QA, three analysis, three benchmark and clean-install jobs; [native transport](https://github.com/infocyph/DBLayer/actions/runs/48306743955), documentation and installed smoke passed, zero unresolved review threads. Matched release performance still running at inspection.
- DATA-06/OBS-01: transaction beginning notification preceded publication of the native owner's managed level; committed notification preceded after-commit invalidation, letting observers read stale cached claims after durable commit. Publish level before beginning event; run all existing after-commit callbacks before committed notification, with finally guaranteeing commit notification on callback failure. Document intentional ordering correction. Two regressions cover beginning level, committed observer cache visibility, and committed notification/row preservation when a callback fails. No new abstractions. Full exact-head verification pending.

### B03a/d.5 — reject native integrity-bypass configurations

- PostgreSQL catalog proof now rejects replica-role sessions and disabled/replica-only internal triggers, which can bypass declared FK checks. SQL Server catalog proof rejects disabled CHECK/FK constraints. Extend existing metadata query rather than add a new round trip. Real engine fixtures exercise disabled/enabled states, genuine unrelated constraint errors, no unintended row, and valid claims. Existing SQLite and MySQL-family guards retained. Quiescent schema/session contract remains. Hosted verification pending.

### B08b — candidate native atomic claim host workload evidence

- Reuse the existing PostgreSQL host controller, synchronized worker initialization, resource sampler and latency aggregation to add a separately identified candidate-only workload. Each transaction performs one fresh worker-owned key claim, a duplicate against the common seeded key, and deletion of its worker-owned row; correctness mismatches count as failures. Three trials per concurrency 1/2/4 report successful RPS, p50/p95/p99, CPU, RSS, logical query counters and errors; workflow requires all nine nonempty trials to have zero errors/process failures. This measures a complete transaction, not separate per-claim network latency or actual same-key winner contention; the five-engine election tests cover that correctness scenario. Native catalog preflight is not included in DBLayer logical query counters. Existing seven matched legacy workload pairs, 2% throughput gate, RSS/p95 budgets and 300-second Runwire soak remain unchanged. Hosted evidence pending; no arbitrary performance threshold added for a new operation without a published baseline.

### B08c — align public contract, tracker and qualification evidence

- Update README, API reference, event ordering notes and limitations without creating another release guide. Reconcile summary status rows to the fully green `693cfe5` checkpoint and current unverified changes. Fill evidenced rule dispositions; unreviewed rules deliberately remain open rather than receiving blanket completion. Existing .gitattributes excludes documentation, automation, tests, benchmarks and plan from package export. Keep tracker until qualification is complete. B09 is publication verification only; no external consumer scope. Current HEAD exact qualification and full semantic sweep remain open.

### B08d — release evidence tooling complexity correction

- `a0201e6` [release performance run](https://github.com/infocyph/DBLayer/actions/runs/48310026933) failed at PHPStan release-tooling analysis: ReleaseHostWorkload class complexity 81/80. No workload evidence was generated. Validate all normalized concurrency values once at construction, before any dataset mutation, instead of a nested guard in the execution loop. Same input rejection, workload and evidence gate; no threshold changes. All three ordinary analysis lanes passed at a0201e6. Hosted verification pending.

### B01u — exact-head formatting and performance checkpoint

- `712a1de` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48310906731): all three analysis and benchmark lanes and clean install passed. All six QA lanes reported the same Pint file finding in Transaction.php; restore required blank line before try. Docs, native transport and installed smoke passed. No detector change. Hosted verification pending.
- [Matched performance](https://github.com/infocyph/DBLayer/actions/runs/48310906133) failed the unchanged 2% successful-RPS budget at concurrency 2 (10.04% median matched-pair regression); concurrency 1 and 4 passed (-11.53% and -6.40%). Candidate claim workload reached the matched comparison stage; no complete soak acceptance. PERF-01/03/07 remain blocked on actual evidence, not a threshold adjustment.

### B03d.6 — enforce strict SQL Server claim session semantics

- DATA-01, SEC-01, COMPAT-02: SQL Server can silently truncate non-key values with ANSI_WARNINGS OFF. Require ANSI_WARNINGS ON in the existing catalog eligibility query, without another round trip or changing legacy inserts. Native integration regression rejects the disabled session without mutation and restores the setting before remaining constraint checks. Document the restriction. Exact-head hosted evidence pending.

### B04m/n — verify transaction observer failure isolation

- `44fb826` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48313398169), documentation, native transport and installed smoke passed; matched performance still running at inspection. B01u formatting and B03d.6 strict SQL Server session regression have exact-head functional evidence.
- OBS-01, DATA-03/06: source review disproved the suspected direct listener-exception leak: Events::invokeListener catches Throwable and records bounded diagnostics. Keep current transaction ordering and existing callback failure contract. Add combined beginning/committed observer synthetic retryable PDO error and failing after-commit callback regression asserting one attempt, persisted claim, no native/managed transaction leak and two diagnostic records; document isolation. No production restructuring. Hosted verification pending.

### B04o — native outcome retry classifier regression

- DATA-03, OBS-01: validate both known claim outcomes across ConnectionException, QueryException and TransactionException, even with misleading SQLite lock text. Existing classifier rejects known outcomes before metadata/message heuristics; no change to legacy retry contract. Correct observer regression closure capture so the attempt counter refers to the test's actual variable and assert the claim succeeded. Hosted verification pending.

### B07g.1 — pagination integer boundary sweep

- TYPE-01, DATA-01, REQUEST-02: reviewed offset and lookahead arithmetic in QueryBuilder and both pagination concerns, plus paginator metadata. Reject nonrepresentable offset before count/select, reject overflowing lookahead size, preserve exact integer last-page arithmetic and explicitly report unrepresentable item indexes. Add boundary regressions for all four builder paths and PHP_INT_MAX metadata. Ordinary page semantics unchanged. No new class or dependency; shared offset calculation remains in builder. Hosted verification pending; broader rule dispositions remain open.

### B01v — pagination exception contract analyzer follow-up

- `6702903` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48315232462): all six QA cells, three benchmark jobs and clean install passed; PHPStan passed in inspected PHP 8.6 lane, Psalm reported four MissingThrowsDocblock findings in LengthAwarePaginator and SimplePaginator metadata. Declare the intentional overflow contract through the interface, abstract methods, concrete metadata/array methods and JSON serialization. No exception suppression or assertion changes. Documentation, native transport and installed smoke passed; matched performance pending. TYPE-01, COMPAT-02, FLOW-02; exact-head verification pending.

### B07f.1 — qualified identifier and wildcard boundary consistency

- SEC-01, TYPE-01: inspect SecurityValidator, QueryBuilderInternals and compiler payload validation. Reject empty qualified segments and trailing newline at the security boundary; keep existing allowed first and subsequent segment character sets otherwise. Route qualified wildcard prefixes through the same segment length and syntax validation rather than returning before validation. Preserve ordinary table.* and bare * support and opt-in identifier policy. Regression covers direct table/column validation and builder wildcard malformed/oversized qualifiers. No extra SQL or dependency. Hosted verification pending.

### B07f.2 — redact SQL fragments at injection diagnostic boundary

- SEC-01, OBS-02: QueryValidator supplied a bounded but raw SQL fragment to SecurityException::sqlInjectionDetected; Security::detectSqlInjection also logs the resulting exception message, allowing literal values into default security logs. Preserve the factory signature, detection patterns and diagnostic category; report only the redacted fragment length instead of fragment content. Regression asserts detection remains active and literal data is absent from the message. No security gate or hot success-path change. Hosted verification pending.

### B08e.1 — matched workload checkpoint and fluent forwarding hot path

- `0023717` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48318279582), documentation, native transport and installed smoke all passed; zero unresolved review threads. This verifies the prior four Psalm corrections and identifier/diagnostic regressions.
- [Release performance](https://github.com/infocyph/DBLayer/actions/runs/48318278961) failed only the concurrency 4 p95 budget (6.738ms vs 6.446ms); matched median successful-RPS changes +1.88%, +0.54%, +6.78% at concurrency 1/2/4. Candidate claim validation passed; soak not reached. Previous concurrency 2 throughput regression did not recur. Neither measurement establishes the root cause or a stable speedup.
- PERF-01/03/07, REQUEST-01, SEC-01: inspect legacy workload and base-to-candidate repository forwarding changes. Resolve existing canonical fluent allowlist once on successful forwarding instead of checking denylist and method_exists first; preserve all denied-call diagnostics, explicit policy bypass contract and replay revalidation. Existing repository policy and terminal-mutation regression suite remains authoritative. No benchmark threshold, sample count, schema guard or test weakening. Exact-head functional and performance evidence pending.

### B07f.3 — sensitive argument redaction boundaries

- SEC-01, CONFIG-05, OBS-02: annotate direct cursor HMAC key and token comparison parameters, credential-bearing ConnectionConfig inputs/validation helpers, security config validation and facade configuration entry points using native SensitiveParameter. Reflection regression verifies public boundaries. No changes to cursor tokens, cryptographic algorithms, public argument names or runtime defaults. This protects stack trace arguments at the annotated frames, not arbitrary object dumps or every downstream driver frame; broader driver/config diagnostic audit remains open. Hosted verification pending.

### B08e.2 — separate claim catalog accounting and reconcile rule dispositions

- DATA-01, PERF-05, OBS-02: the successful PostgreSQL claim workload executes two catalog preflights per completed request (fresh claim and duplicate claim). Add a separate candidate-only evidence JSON derived from successful requests after the existing zero-error validation; label counts expected, not server-observed round trips. Do not change counters, workload, comparison, threshold or soak. Document native preflight statement counts and SQL Server ANSI_WARNINGS restriction.
- EXEC-02/03: reconcile functional checkpoints to verified 0023717, retain final-head requirements, record narrow evidence and host-owned/not-applicable HTTP/service/OPcache boundaries rather than marking unrelated rules complete. Full source sweep, driver-sensitive argument review, matched p95 and soak still open. Hosted verification pending.

### B01w — sensitive parameter formatting and token contract regression

- `bfdfd0d` [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48322460243): all three analysis lanes, three benchmarks and clean install passed; all six QA lanes failed the same Pint method_argument_space rule in CursorCodec, with Pest passing. Use standalone multiline parameter attributes as required by the formatter. Add direct positive and negative token comparison test for the public validateToken helper, addressing the reported possibly-unused method without suppression or removal. Native transport, documentation and installed smoke passed.
- [Performance](https://github.com/infocyph/DBLayer/actions/runs/48322458736): median paired successful-RPS regressions 14.97%, 7.21%, 10.07% at concurrency 1/2/4; concurrency 1 p95 8.064ms exceeds 6.488ms. Claim validation/accounting reached matched comparison; soak not reached. Repeated failure requires investigation; no threshold change. FLOW-02, SEC-01/08, COMPAT-03, PERF-07; hosted verification pending.

### B08e.3 — independent soak evidence and matched CPU attribution

- Latest failed run has unchanged production ArrayKit 5.4.0 and CacheLayer 4.2 versions on both sides and virtually identical legacy logical queries/request (~8.09). Individual pair throughput varies substantially (concurrency 2: -72.79% to +17.19% regression). This is evidence of high variability, not proof of runner noise or absence of a code regression. Retain all seven pairs and unchanged gates.
- PERF-03/07, OPS-02: report per-trial successful RPS, p95 and PHP worker CPU milliseconds per success using already collected metrics. This does not measure database CPU or network wait. Run existing 300-second soak even when completed matched workloads fail comparison, provided matched workload and dependency restoration succeeded and the run was not canceled. A failed comparison still fails the workflow; no continue-on-error, retry-until-green or acceptance relaxation. This avoids losing independent soak evidence on every throughput failure. Hosted verification pending.

### B07i.1 — align result-cache and dependency scope isolation

- `6ff1c37` fully green: [QA](https://github.com/infocyph/DBLayer/actions/runs/48325901247), [release performance](https://github.com/infocyph/DBLayer/actions/runs/48325900877), native transport, docs, installed smoke; no unresolved review threads. Matched RPS regressions 1.2913%, 1.2764%, 0.0110% at concurrency 1/2/4, p95 2.960/3.236/4.307ms; all budgets passed. 300.0046-second Runwire soak passed with 349401 successful requests. Do not treat prior evidence as exact-head qualification after changes.
- SEC-07, DATA-06, COMPAT-02: inspect cache identity, query result key, dependency tags and cache configuration. Distinct dependency scopes could share a result key while their invalidation tags differed. Include the memoized dependency fingerprint in the v4 result scope; rotate older keys to prevent incorrect reuse. Regression uses a shared CacheLayer backend and two independent SQLite databases with otherwise identical connection identity, verifies separate reads and invalidation. Document intentional cold-cache boundary. No change to cache API or dependency tag format. Hosted verification pending.

### B07h.1 — collection identity and clock boundary sweep

- MEM-01/02/07/08, SEC-03/05/07, PERF-06: targeted pattern scan of 94 production paths across Connection, Driver, Events, Security, Support, Pagination, Query and Repository; inspect all nine by-reference repository projection loops found in the scan (each immediately unsets its loop variable). This is a targeted mechanical inventory, not a complete semantic review of all paths. Existing native arrays/ring buffers and bounded local caches retained; no speculative SPL substitution.
- Repository::orderFindManyRows previously indexed exact row identities using the same truncated xxh3 digest used for cache tags; use raw type-prefixed scalar identity instead so digest collisions cannot change which returned row is selected, with no extra hashing or wrapper. Preserve the existing database-equivalence fallback and cache tag format (tag collisions can conservatively over-invalidate). Regression checks distinct string IDs and repeated request ordering. QueryRuntimePolicy now reads the wall clock once for each non-null deadline check, using the same instant for expiry and reporting. Hosted verification pending.

### B07f.4 — purpose-specific hash selection (maintainer preference)

- SEC-04/05/06/07/08, PERF-06: inventory current hash call sites, distinguish security/correctness identities, process-local diagnostics and persistent compatibility contracts. Use SHA3-256 for v4 result visibility, binding/result-key digests and process-local prepared-statement identity; retain cryptographic collision resistance and existing key lengths. Use xxh128 for private telemetry export trace/span digest generation (existing output widths preserved; observational identity, not authorization). Add deterministic scope/dependency regression; existing cache, prepared statement and telemetry tests apply. Do not claim a speedup without exact-head measurements.
- Preserve SHA-256 for existing shared dependency tags and migration lock keys (mixed-version coordination), cursor query fingerprint and HMAC-SHA-256 (existing signed cursor compatibility), public SqlFingerprint and hashSensitiveData (public diagnostic/default contracts), and xxh3 for existing schema identifier suffixes and cache invalidation tags (names persist across releases; tag collisions conservatively over-invalidate). Do not change externally supplied hash algorithms. Explicitly rotated result namespace can safely cold-start; deployments using shared caches across release versions must quiesce/invalidate older result entries during cutover. Hosted verification pending.

### B07 register reconciliation and B08g.1 — migration notes

- Reconcile targeted mechanical source scans, concrete reviewed paths, prior exact-head qualification, and applicability decisions against the PHPForge rules. Separate verified evidence, inventory reviews, partial semantic work, host-owned concerns and non-applicable protocols. Do not equate source inventory with exhaustive line-by-line audit.
- Document SHA3-256 and the intentional result-cache cutover in README and clarify historical 6.2 prepared-statement digest in the previous migration guide. Existing migration lock and cursor HMAC contracts unchanged. Release cleanup still requires final tracker/plan closure and exact-head green; preserve plan while outstanding findings remain.

### B07b.1 — consolidate offset paginator metadata and serialization

- `6f49268`: [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/48337944221), documentation, native transport and installed smoke passed, confirming deployment-scope and digest regressions; performance still in progress at inspection.
- STRUCT-01/02/05/07/08/10/11/12/13: inventory and read all 50 production files smaller than 1800 bytes. Size is a review trigger, not a defect. Preserve public event, exception, driver, migration, cast and schema contracts and independent ownership/policy boundaries. Consolidate duplicate meta()/toArray() implementations from SimplePaginator and LengthAwarePaginator into AbstractPaginator; four duplicate declarations become two inherited implementations. Existing subclasses may override; public serialized keys, null count semantics, cursor paginator and overflow behavior unchanged. Add exact array-shape regression. No new production types. Broader semantic review remains open; hosted verification pending.

### B07a.1 — publish monitor state before user callbacks

- TYPE-02, OBS-01, OPS-05: review one-method facade monitor trait and synchronous event dispatch. A threshold callback could execute another query or throw before the fired flag was published, violating one-shot delivery. Publish cumulative/fired state first; no post-callback writeback of the same entry. Regression executes a nested query and throws from the first callback, then verifies only one delivery after a further query. Keep existing exception isolation and threshold contract. No new abstraction; hosted verification pending.

### B07a.2 — read live sibling-monitor state during reentrant dispatch

- TYPE-02, MEM-05, OBS-01: foreach by-value snapshots can retain stale sibling state even after B07a.1. Snapshot registered indexes only and read each entry from live state before accumulating; skip removed/already-fired entries. Nested queries cannot replay an already-fired sibling or overwrite its cumulative state with a stale value. No iteration allocation on the unmonitored hot path; newly registered indexes are not added to the current iteration. Regression covers two monitors and nested query dispatch. Hosted verification pending.

### B07f.5 — native driver credential argument boundaries

- SEC-01/02/06, CONFIG-05: mark credential-bearing configuration arrays/objects and PDO option/value normalization parameters at driver interfaces, base implementations and five concrete engine pathways. Mark public hashSensitiveData input sensitive while retaining its existing default algorithm and explicit algorithm choice. Regression checks actual reflected driver entry points and explicit SHA3-256 digest equivalence. This protects annotated PHP stack frames, not arbitrary dumps, caller frames or every native error message. No native error mode, TLS, signature, entropy, rate-limiting or claim eligibility relaxation.
- Record all 12 formerly Open rule dispositions based on the small-type review and focused changes. Partial dispositions are not completion; broader semantic and exact-head qualification remain mandatory. Hosted verification pending.

### B01x — reentrant monitor analysis contract

- Two new review findings on B07a.2 (PHPStan nullCoalesce.offset and Psalm PropertyTypeCoercion). The protected monitor registry is mutable while user callbacks execute; snapshot membership does not guarantee a live entry remains. Express the integer-keyed registry rather than asserting a list invariant, and isolate single-entry evaluation at the live-state boundary. Existing reentrant and throwing-callback regressions retained. The extra private call is only used for explicitly registered monitors; no new type or unmonitored query cost. No suppression. Hosted verification pending.

### B07c.1 — shared normalization and operation-local DTO reflection

- STRUCT-01/02/05/07/08/11, MEM-01/02/07/09, CONFIG-04/05: replace duplicate repository string-key normalization and the ConnectionConfig pass-through with the existing ArrayNormalizer; redact its shared input at the actual stack boundary. Replace QueryBridgeSupport private binding copier with native array_values (preserve order, nulls and numeric reindexing). Resolve DTO ReflectionClass lazily once per mapInto invocation instead of once per row, with no process-global cache or changed validation on empty results; preserve firstInto behavior, constructor and writable-property hydration. Regression covers empty abstract DTO mapping; existing multi-row DTO and facade bridge regressions retained. Three private methods removed; no new types.
- Implementation-first sequence: complete remaining source/engineering dispositions and deterministic QA before investigating release-only matched performance feedback. Keep existing qualification thresholds and workflow definitions unchanged; intermediate performance runs may be superseded by existing concurrency cancellation. Final exact-head matched performance and soak are still mandatory.

### B07d.1 — remove list conversion and protect limiter diagnostics

- STRUCT-07/11, MEM-01/02/07/09, SEC-01/02, OBS-02: replace legacy repository list-copy helper with native array_values at callers; normalize named cast type once before null and match dispatch. Iterate limiter storage directly during reset (no user callbacks; unset matching entries, preserve exact key/TTL selection). Redact logical rate-limit keys in rejection text and mark the exception factory argument sensitive; retain threshold, TTL, counters and exception type. Add redaction regression, existing exact reset and repository casts/findMany regressions retained. No hash, authentication, storage-key or algorithm changes. Hosted deterministic QA pending.

### B07e.1 — shared exact relation extrema comparison

- TYPE-01, STRUCT-07/08/11, DATA-01, MEM-05: pivot and through-relation aggregate reducers used RepositorySupport::compare, which cast both numeric values to float before deciding MIN/MAX and could collapse distinct BIGINT/DECIMAL extrema. Move the existing exact one-of-many numeric comparison into RepositorySupport, with direct native integer comparison for two ints. Both reducers and one-of-many numeric ordering now share that logic; preserve existing nonnumeric ordering paths, null semantics and SUM/AVG return contracts. Add large integer, decimal and exponent regression; existing one-of-many ordering tests remain. No new class, no API removal. Deterministic QA pending.

### B01y — eliminate redundant list conversion

- PHPStan arrayValues.list ([finding 10037](https://github.com/infocyph/DBLayer/security/code-scanning/10037)): findMany already accepts a documented list and its private iteration helpers do not require copying or reindexing it. Use the original input directly for deduplication and final order reconstruction. Existing ordering and duplicate-request tests remain. No analyzer suppression. Deterministic verification pending.

### B07m.1 — close escaped seed execution contexts

- MEM-09, OPS-05/12, DATA-03: SeedRunner used a reference-captured recursive executor retained by SeedContext. An escaped context could execute additional seeders after the transaction had committed or rolled back, and retained a closure cycle. Clear the executor in finally on every exit; synchronous nested calls remain unchanged and late calls fail closed. Add success/failure escaped-context regression and document lifetime. Review existing pool token ownership, active cursor/transaction reset, migration lock cleanup and Runwire binding restoration; retain those independent lifecycle boundaries. No change to seed transaction replay policy or public signatures. Hosted deterministic QA pending.

### B07m.2 — enforce seed scope before commit callbacks

- Follow up B07m.1 at the precise transaction boundary: transaction() executes after-commit callbacks before returning to SeedRunner, so outer-finally cleanup alone leaves an escaped context live during those callbacks. Create and clear the recursive execution closure inside the actual synchronous seed operation, before COMMIT callbacks or rollback cleanup. The top-level manifest is validated once, children validated at each explicit nested call, no global state. Add after-commit regression. Default one-attempt transaction contract remains unchanged. Hosted verification pending.

### B01z — typed seed context lifetime

- At `ae4439e`, analysis reports callable typing, cognitive complexity 13/12, by-reference unused assignment and nullable regression-test access. Extract typed manifest execution, move lifetime ownership to SeedContext::close() (internal), release the actual retained callback before commit/rollback callbacks, and assert test context type via PHPUnit. The context's connection remains readonly; the callback is nullable solely to express lifecycle. Existing public constructor parameter names and nested seed counting remain. No suppression or threshold adjustment. Hosted verification pending.

### B07g.2 — distinguish JSON null from a failed decode

- TYPE-01, REQUEST-04, DATA-01: legacy repository JSON cast conflated a valid JSON null with malformed JSON via null coalescing. Decode once, use json_last_error to retain the historical malformed-string fallback, and return valid decoded null. Regression covers explicit null presence, false, malformed text and empty array. No validation-before-decode pass, no additional dependencies or metadata discovery. Deterministic verification pending.

### B01aa — single-pass JSON decoding without an untyped intermediate

- Resolve review finding [10047](https://github.com/infocyph/DBLayer/security/code-scanning/10047) (Psalm MixedAssignment). Return the decoded value directly, catch JsonException only to preserve the historical malformed-string fallback; valid JSON null stays null. Retain B07g.2 regression and the default depth 512. No suppression or pre-validation pass. The three analysis jobs at 4fe9fc7 passed, with docs, native transport, installed smoke and regular benchmarks passing; QA still running and one job had a failed suite step without accessible completed logs at inspection. Final exact-head evidence required.

### B01ab — restore configured method ordering

- [4fe9fc7 QA](https://github.com/infocyph/DBLayer/actions/runs/48345183906): inspected PHP 8.6 prefer-lowest log confirms Pest, syntax, reference integrity, duplication, comment policy, Composer normalization, PHPCS, Deptrac, Rector and skip scanner passed. Pint reports two production files: DBQueryTimeMonitors ordered_class_elements/class_attributes_separation and AbstractPaginator ordered_class_elements. Follow the pinned PHPForge alphabetic visibility/abstract-method order and retain one blank line between methods. No semantic change. Three analysis lanes and benchmarks, docs, native transport, installed smoke and clean install passed at the same checkpoint. Full latest-head QA pending.

### B07 closeout — bounded source review and implementation freeze

- Re-read production inventory at `4fe9fc7`: 169 PHP files (118 >= 1800 bytes, 51 smaller); fetched every file in groups of <=18, checked strict_types declarations (169/169), declaration and delegation candidates and targeted patterns for runtime source generation, unsafe deserialization, JSON, reflection, hashing, file writes and bounded queue operations. Earlier small-type direct review and focused semantic reads informed consolidation decisions. All 13 PHPForge sections and execution rules now have evidence-based release-scope dispositions. This is a targeted full-tree review, not proof that every branch/input or all legacy code is defect-free. No blanket certification or unsupported performance claim.
- 59 previous Partial dispositions now record specific reviewed/retained/host-owned or pending qualification decisions. Compatibility limits: documented opt-in legacy file logging and public aliases remain; process-local rate limiting is not distributed; persisted names/locks/signatures retain their prior hash protocol; result cache v4 rotates with cutover; no per-engine RPM claim beyond measured workloads. Unrelated API-breaking simplification and unmeasured speculative optimization are not required to ship the reviewed additive scope. Do not remove supported contracts to satisfy numeric file/method targets.
- Deterministic evidence at 4fe9fc7: all three analyzer lanes and regular benchmarks, clean installation, docs, native transport and installed smoke passed. Inspected QA failed only two formatter files; B01ab corrected ordering. Final candidate must complete all six QA lanes, analyzer/security and PR review before qualification closure.
- Freeze implementation scope at this checkpoint; only confirmed correctness, QA/security or qualification defects justify further production changes. Retain the plan until final acceptance. Final match/soak, exact-head all-green results and cleanup remain mandatory; no automatic merge, tag or publication.
