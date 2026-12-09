# DBLayer 6.4 — broaden native atomic claims

Base main: 26807c383ec56a9e175c37056138063052e7f83f. Target proposed 6.4.0. DBLayer only; no consumer changes, merge, tag or publication.

## Contract
Preserve targeted insertIfAbsent(values, uniqueBy): true for inserted, false only for the requested native conflict (or SQL Server proven conditional no-op); unrelated reported errors propagate. No INSERT IGNORE, no-op UPDATE, unlocked existence inference, unsafe automatic retry or swallowing ambiguous failures. Consider explicit null target for any unique conflict as separate additive mode; never silently change targeted semantics. Native catalog/connection guards remain fail closed. SQL Server conditional claims must compare the exact stored representation and retain lock/OUTPUT behavior, including XACT_ABORT. Maintain schema quiescence contract.

## Execution batches

| Batch | Scope | Acceptance | State |
|---|---|---|---|
| B01 | Main/dependencies, source paths, engine feasibility, PHPForge | Pin source, preserve public contracts, native error formats and binding behavior verified | In progress |
| B02 | MySQL/MariaDB exact multi-key claims | Catalog-verified target identities, native strict INSERT and code plus constrained driver-specific attribution; unknown/localized/truncated/ambiguous diagnostics propagate; refresh-token-shaped PK + unique business key, composite and competing key cases | Pending |
| B03 | SQL Server string/UUID and composite claims | Exact lossless values, declared key type/length/collation, no conversion-induced false result, locked native OUTPUT, invalid and unrelated failures, XACT_ABORT | Pending |
| B04 | Optional any-unique claim mode | PostgreSQL/SQLite targetless native syntax; MySQL-family strict native duplicate; SQL Server evaluate all eligible keys under serializable locks, reject unsupported shapes rather than weaken guarantees | Pending |
| B05 | Metadata overhead | Measure actual catalog executions and time for fresh/duplicate on all engines; no cache that trusts stale DDL/session/security state; examine opt-in explicitly immutable deployment contract vs fewer round trips | Pending |
| B06 | Native concurrency + lifecycle | Independent processes, refresh-token-like keys, outer/savepoint rollback, other conflicts, cache and event outcomes | Pending |
| B07 | QA, security, docs and release performance | PHP 8.4–8.6 matrix, all existing gates, unchanged matched budgets, candidate claim workload and 300s soak, final cleanup | Pending |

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
