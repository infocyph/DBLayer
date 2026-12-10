# DBLayer 6.4 — broaden native atomic claims

Base main: 26807c383ec56a9e175c37056138063052e7f83f. Target proposed 6.4.0. DBLayer only; no consumer changes, merge, tag or publication.

## Contract
Preserve targeted insertIfAbsent(values, uniqueBy): true for inserted, false only for the requested native conflict (or SQL Server proven conditional no-op); unrelated reported errors propagate. No INSERT IGNORE, no-op UPDATE, unlocked existence inference, unsafe automatic retry or swallowing ambiguous failures. Consider explicit null target for any unique conflict as separate additive mode; never silently change targeted semantics. Native catalog/connection guards remain fail closed. SQL Server conditional claims must compare the exact stored representation and retain lock/OUTPUT behavior, including XACT_ABORT. Maintain schema quiescence contract.

## Execution batches

| Batch | Scope | Acceptance | State |
|---|---|---|---|
| B01 | Main/dependencies, source paths, engine feasibility, PHPForge | Pin source, preserve public contracts, native error formats and binding behavior verified | Source pinned; final QA pending |
| B02 | MySQL/MariaDB exact multi-key claims | Catalog-verified target identities, native strict INSERT and code plus constrained driver-specific attribution; unknown/localized/truncated/ambiguous diagnostics propagate; refresh-token-shaped PK + unique business key, composite and competing key cases | Implemented; native ASCII fixture passed |
| B03 | SQL Server string/UUID and composite claims | Exact lossless values, declared key type/length/collation, no conversion-induced false result, locked native OUTPUT, invalid and unrelated failures, XACT_ABORT | Implemented; native text fixture passed; UUID suite pending |
| B04 | Optional any-unique claim mode | PostgreSQL/SQLite targetless native syntax; MySQL-family strict native duplicate; SQL Server strict native INSERT with verified transaction preservation; fail closed under unsafe session settings | Implemented; SQL Server transaction restrictions; QA pending |
| B05 | Metadata overhead | Measure actual catalog executions and time for fresh/duplicate on all engines; no cache that trusts stale DDL/session/security state; examine opt-in explicitly immutable deployment contract vs fewer round trips | Five-engine samples passed; matched qualification pending |
| B06 | Native concurrency + lifecycle | Independent processes, refresh-token-like keys, outer/savepoint rollback, other conflicts, cache and event outcomes | Race matrix implemented; QA pending |
| B07 | QA, security, docs and release performance | PHP 8.4–8.6 matrix, all existing gates, unchanged matched budgets, candidate claim workload and 300s soak, final cleanup | In progress |

PHPForge: EXEC-01–03 evidence and scope, CORE-01 correctness before RPM, FLOW-02 root cause/no suppression, COMPAT-02 existing names and semantics, TYPE-01/02 typed validation, STRUCT-01/07 reuse compiler/connection/driver boundaries, SEC-01/02 native structured code plus catalog; no raw diagnostic content emitted, DATA-01/03/06 native atomicity, bounded execution and commit-aware invalidation, PERF-01–07 matched workloads and observed metadata cost, OPS-02/05 independent handles and lifecycle. All tests via GitHub Actions, one logical batch = one commit, synchronized tracker, no downstream edits.

## Initial evidence
Main has restricted sole-key strict MySQL/MariaDB INSERT, native code 1062; prior tests prove structured CONSTRAINT_NAME is empty on MySQL. Native error message names may be usable only in narrowly verified formats, not a generic substring fallback. SQL Server currently validates integer target inputs via sys.columns and unique-index catalog; conditional INSERT uses VALUES source and UPDLOCK/HOLDLOCK. No implicit conversion should broaden scope without proof. PG/SQLite use targeted conflict clauses. Native guards execute before each claim (MySQL two, others one according to current documented path); measure before selecting caching changes.

### B02a — narrow multi-key native attribution candidate

Reuse existing two catalog executions; add locale to the index result and retain the legacy sole-key fast classification. For multi-key targets require all visible unique indexes to be plain full-column indexes with simple bounded names, en_US, a matching target and complete native 23000/1062 key-name diagnostics. Recognize exact bare or MySQL table-qualified catalog names, never a substring search or post-error SELECT. Reject ambiguous/quoted/non-ASCII/oversized diagnostics rather than guessing; this is an intentionally narrow candidate, not unrestricted multi-key support. Add PK + two business-key transaction regression and preserve unrelated duplicate failure. Native driver proof, adversarial diagnostics, concurrent same-key writers and expanded format coverage remain mandatory. Official MySQL diagnostics documentation confirms structured constraint fields are empty: https://dev.mysql.com/doc/refman/8.4/en/diagnostics-area.html. No runtime extra query added. Hosted QA pending.

### B03a — SQL Server conversion-safe text and UUID candidate

Keep native conditional INSERT, UPDLOCK/HOLDLOCK and OUTPUT. Extend the existing single catalog query with max_length and collation_name, match the complete unique key, validate exact integers as before, and admit bounded char/varchar/nchar/nvarchar printable ASCII plus canonical UUID. Use catalog-whitelisted CAST and COLLATE for both source projection and predicate; actual typed SQL owns the statement cache identity. No additional catalog round trip. Reject oversized/unsupported values instead of allowing truncation to masquerade as a duplicate. Add case-insensitive text and UUID duplicate, unrelated conflict and invalid-length regression under XACT_ABORT. Unicode, binary, decimal, nullable targets and other nonlossless type mappings require separate native proof; independent processes and collation/binding tests remain pending. No claim of all noninteger types yet.

### B04a — explicit any-unique mode on four engines

Use omitted/null public target to choose a distinct internal claim-any mode; explicit [] and malformed direct targeted payloads still reject. PG/SQLite use native ON CONFLICT DO NOTHING (SQLite keeps OR ABORT for unrelated constraints). MySQL-family accepts native 23000/1062 after existing table/session guards and at least one visible unique key; no diagnostic parsing for any-key mode. Existing explicit-target mode unchanged. SQL Server rejects targetless requests before mutation because catching native unique errors under XACT_ABORT can abort the caller transaction; do not advertise five-engine any-key acceptance until a proven all-index conditional design exists. Add four-engine transaction and invalid/nonunique failure regression plus SQL Server fail-closed regression. QA pending.

### B01a — first analyzer remediation and fail-closed empty catalog

Seven open findings from 7cd5c64: MySQL/SQL Server complexity, typed diagnostics, documented throw and unused public eligibility wrapper; SQL Server mixed values/collation. Split catalog grouping and key cast validation at genuine boundaries, use validated nullable collation and explicit mixed data, preserve/test existing public eligibility methods, redact target arguments and correct method/doc ordering. Fix targetless MySQL guard: zero catalog rows must never reach sole-key inference; keep old direct eligibility helper rejecting empty target. Add adversarial synthetic diagnostic regression (wrong native code, other key/table, malformed or spoofed marker, localized/oversize/truncated messages). Hosted native attribution still required; synthetic tests do not prove server behavior. No suppression or quality gate changes.

### B06a — independent multi-key text contention

Extend the existing three-fresh-interpreter barrier matrix to both original integer sole-key and text business-key + primary-key schemas across all five engines. Each text worker has a distinct primary-key candidate and the same token, so exactly one winner and two false outcomes prove the selected business key rather than a competing primary-key collision. Preserve native timeout and process ownership, set English MySQL-family session diagnostic format explicitly, inspect the winning row and worker failures. No new process harness or skips. Native QA pending.

### B05a — measured native catalog path evidence for all five engines

Add one CLI qualification harness with 20 warmup + 100 measured direct catalog path, successful text claim and duplicate text claim samples, exact outcomes and independent cleanup on a two-key schema. Run PG/SQLite in existing release-performance job, MySQL/MariaDB in already provisioned encrypted native fixtures, SQL Server in existing isolated native transport job. Retain JSON artifacts; record actual median/p95/min/max elapsed times, not an inferred subtraction. Catalog SQL execution count is explicitly source-derived, not server-observed. No stale catalog memo, no production metric overhead or threshold relaxation, no new containers. Existing matched host budgets and soak unchanged. Native measurement and static analysis pending; this establishes measurement, not a proven optimization or final release acceptance.

### B04b — SQL Server targetless strict mode with explicit transaction safety

Add strict native INSERT/OUTPUT for any-key SQL Server claims, supporting identity PK plus multiple business keys without guessing the violated index. Existing catalog safety guards retained; require implicit transactions OFF, ANSI_WARNINGS ON, autocommit or committable native transaction with XACT_ABORT OFF. Native 23000/2601 or 2627 becomes false only after checking active transaction state/count after duplicate; other errors propagate. XACT_ABORT ON inside a caller transaction rejects before mutation; targeted conditional claims remain available. Do not change session settings or catch a transaction-dooming error. Native duplicate path adds one post-error state query only for active SQL Server transactions. Regression covers autocommit ON, active ON rejection and targeted fallback, active OFF preserved ownership, generated identity and unrelated CHECK failure. This is not unrestricted any-key support under every SQL Server session mode. Hosted validation pending.

### B07a — qualification feedback and documentation reconciliation

At 74d9056, the five native catalog-path fixtures completed successfully (MySQL/MariaDB/SQL Server native transport and PostgreSQL/SQLite release-workload preflight). At 1d9ba1c, documentation, downstream smoke and native transport passed again; six harness analyzer findings concern numeric operand typing and stdout JSON taint. Explicit float conversions and CLI stream output replace the flagged operations; no suppressions. Public documentation now distinguishes targeted and targetless restrictions. Final full QA, matched workloads and sustained soak remain pending. No metadata cache or unproven speedup is claimed.

### B08 — SQL Server native transaction preflight remediation

At 04bc780 all six QA and three analysis jobs failed; native transport, downstream smoke, docs, matched 2% performance budgets and 300-second soak passed. QA rejects the targetless SQL Server fixture. Candidate correction distinguishes PDO-owned manual-commit mode (ODBC starts a transaction on the first transactional statement) from unmanaged implicit transactions; evaluate native state outside the catalog SELECT in the same batch, require committable state and unchanged count for duplicate handling, reject unmanaged implicit mode before catalog access, and retain XACT_ABORT rejection before mutation. Add native regression for unmanaged implicit mode without starting a transaction. No session mutation in production. Root cause and candidate correctness require hosted QA; previous performance acceptance applies only to 04bc780. CORE-01/SEC-01/DATA-03/OPS-02: pending native verification. B09–B20 remain open (quality gates, exclusion/indexed-view guards, consistent eligibility, classifier simplification, expanded lifecycle coverage, metadata feasibility, engineering sweep, final gates and cleanup).

### B09 — analyzer and formatting root causes

B08 revision 775f810: six QA and three analysis jobs failed; SQL Server targetless eligibility still rejects the native fixture. PHPStan identified class complexity 82/80 and an unchecked PDO query result; Rector identified redundant mixed annotation in SQLServerDriver; Pint reported three files. Simplify equivalent-index handling (same column set implies identical column metadata), use a typed mixed diagnostic helper instead of redundant annotation, assert PDO statement type and close the cursor, apply formatting. No threshold changes. B08 remains failed; B09 pending new hosted verification. FLOW-02/STRUCT-01/TYPE-01: pending.

### B10 — PostgreSQL exclusion boundary

Targetless ON CONFLICT DO NOTHING can suppress exclusion violations as well as unique violations. Pass an optional targetless flag to the existing catalog guard and reject exclusion indexes before mutation in that mode only; explicit-target behavior unchanged. Add native GiST range exclusion regression covering overlapping/nonoverlapping targetless rejection and unrelated targeted conflict propagation. One existing catalog execution, no additional round trip. CORE-01/COMPAT-02/DATA-01: implementation pending hosted QA.

### B11 — SQL Server indexed-view conflict attribution

Guard targetless claims against enabled unique indexes on dependent schema-bound views using the existing catalog statement and visible database metadata. Targeted conditional claims retain behavior and propagate unrelated indexed-view failures. Add a native fixture that first proves structured 23000/2601 or 2627 on the dependent view, then verifies targeted propagation and targetless rejection before mutation. CORE-01/SEC-01/DATA-01: native verification pending; do not treat the fixture as passed until CI confirms.

### B12 — consistent targetless uniqueness eligibility

All five engines must establish an applicable native unique key before targetless mutation. Extend PostgreSQL catalog guard to require valid, ready, immediate unique index; extend SQLite guard with unique index or declared primary key (including rowid alias). Keep existing targeted path and one catalog execution. Add five-engine regression proving no-key rejection, zero mutations, and successful claims after a quiescent unique-index creation. CORE-01/COMPAT-02/DATA-01: native QA pending.

### B13 — native duplicate classifier reuse

Route MySQL-family and SQL Server native execution catches through DriverProfile's existing SQLSTATE/vendor-code classifier with strict structured-metadata normalization. Reject leading-zero, malformed, non-string SQLSTATE and floating-point metadata; preserve existing key-attribution and transaction-ownership checks. Add adversarial tests for integer/string native codes and unrelated/forged values. No retry or failure-suppression changes. STRUCT-01/SEC-01/DATA-03: pending hosted checks.

### B08b — native transaction result discrimination

The first B08 candidate failed with the same eligibility rejection on all six QA jobs. SQL Server can expose statement-local committable state even with no caller transaction; require native count zero, implicit OFF and no uncommittable state for unmanaged autocommit instead of exact XACT_STATE zero. Consume zero-column results from the multi-statement preflight batch until its single scalar result. Preserve positive committable count plus XACT_ABORT OFF for active transactions. Add exact autocommit and owned-state assertions reporting numeric session metadata only; run the relevant existing Pest fixture in the independent native SQL Server transport job as well as normal matrix. Source-level candidate, not a proven root-cause fix until hosted native execution. CORE-01/FLOW-02/SEC-01: pending.

### B14 — expanded native composite and collation regression

Add MySQL/MariaDB composite business target with reversed caller column order, distinct tenant, independent primary/unique competitor failures. Add SQL Server mixed integer + case-sensitive nvarchar + padded case-insensitive nchar composite target with UUID competing key, non-ASCII and oversize rejection. Reuse existing five-engine QA matrix; no production changes, no gate or assertion relaxation. CORE-01/COMPAT-02/DATA-01: pending native evidence.

### B15 — targetless concurrency and transaction lifecycle

Extend existing three independent interpreter contention matrix with targetless multi-key mode (distinct PK, same token) across all five engines. Parameterize existing SQLite claim cache and committed-observer regressions for explicit and omitted targets. Add five-engine nested savepoint and outer rollback regression (SQL Server XACT_ABORT OFF) proving duplicate, re-claim and durable outcomes. No production change or new test harness. DATA-03/OPS-02/CORE-01: hosted verification pending.

### B16 — metadata feasibility and expanded qualification

Keep live metadata checks. MySQL-family SHOW CREATE observes temporary-table shadowing while INFORMATION_SCHEMA proves integrity/session/catalog visibility; neither operation alone supplies both guarantees. SQL Server, PostgreSQL and SQLite keep one live catalog statement (SQL Server active targetless duplicate also verifies transaction state). An immutable-schema opt-in would be a new caller/deployment contract and cannot safely skip mutable session/object-visibility checks by default; defer until measured representative benefit justifies API. Extend the existing direct-catalog and end-to-end fixture to measure targeted and targetless autocommit on all five engines plus SQL Server targetless inside one managed fixture transaction (100 samples each, separate warmup, source-derived statement counts). Existing targeted JSON fields retained; verify both modes in the existing performance gate. PERF-01/DATA-01/SEC-01: no claimed speedup; native measurement and final matched qualification pending.

### B17 — engineering-principles sweep and current analyzer remediation

At 21e0d82, all six native transport jobs passed, including the independent SQL Server safety fixture (2 tests, 28 assertions) and targeted/targetless/managed-transaction catalog measurement. This proves the B08b correction and B11 indexed-view regression in the isolated native fixture, not the complete matrix. Latest PHPStan reports SQLServerDriver class complexity 85/80; Psalm reports one missing LogicException docblock on the reused MySQL classifier. Move deterministic native metadata-to-cast compilation from transport/session driver to the existing SQLServerCompiler, preserving the driver catalog query, public claim methods and actual typed SQL. No new class/file or runtime query; no threshold change. Document the real getName throw contract. Reconcile README/qualification documentation. STRUCT-01/07, FLOW-02, DATA-01, COMPAT-02: pending full hosted verification. B18–B20 remain pending; never mark a prior revision's result as current release evidence.

### B18a — qualification harness analyzer correction

At 21e0d82, the dedicated release-performance tooling analysis failed on claimCatalogMeasure complexity 13/12 before the workload could execute. Move the mandatory nonempty-sample invariant to the summary function that actually owns indexing/statistics, so every summary validates its input and the measurement loop stays cohesive. Correct even-sample median calculation to average the middle two measurements. No gates or workload/sample counts changed. PERF-01/FLOW-02/STRUCT-01: hosted verification pending.

### B18b — final mandatory QA and review remediation

At 8e6250b all PHPStan/Psalm jobs (8.4/8.5/8.6) and all six Pest QA matrices passed. Mandatory QA fails only on Pint in DriverProfile; native transport (including five-engine targetless fixtures), documentation and downstream smoke passed. Dedicated performance tooling analysis, candidate claims, matched workload and unchanged 2% budget passed; soak was running. Fix SQL literal quotation without changing eligibility predicates, normalize mixed PDO transaction-count input at a typed validation boundary and avoid mixed transaction result assignment by recording the typed measurement within the callback. Two open automated MixedAssignment threads (10067, 10068) require verification on the new head. No gates weakened. FLOW-02/TYPE-01/STRUCT-01: pending new CI; B19 and B20 remain open.
