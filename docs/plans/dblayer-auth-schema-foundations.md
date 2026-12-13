# DBLayer — native schema integrity and portability

Date: 2026-12-13. Baseline: DBLayer 6.4, main `0ea677fe13d5c757f99fa5ac1307912b415142fe`, initial planning head `a5f7736cbaf991979733c426f9f567867ad6878c`. Status: active development; no release version assigned.

## Scope and governing rules

DBLayer only. Earlier application work exposed these general database gaps; no external application schema, authentication policy, integration, dependency, consumer qualification, or handoff is in scope. All fixtures must be generic DBLayer-owned schema and data. Review overlapping [historical DBLayer feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/dblayer.md) for native regressions only, not external infrastructure or application remediation.

Follow [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), EXEC-01–03: rule, affected boundary, evidence and disposition. CORE-01/02: correctness, security, integrity and contracts first; framework-agnostic, simple native extensions. COMPAT-01/02: preserve public behavior unless expressly approved; no silent fallbacks or broad rewrites. TYPE/STRUCT/SEC/DATA: validate at trust boundaries, share grammar and catalog code only where equivalent, native constraints, exact key equality and authoritative transactions. PERF/REQUEST/MEM: no extra normal-query catalog I/O or unbounded traversal; maintain measured release budgets. CONFIG/OPS/OBS: verified compatible dependencies, explicit session ownership and migration recovery, redacted diagnostics. FLOW: no weakened tests or detectors, no vendor patches; hosted GitHub Actions only, retain mandatory QA, analysis and security gates; optional qualification temporarily manual-only, stable/lowest PHP 8.4/8.5/8.6, five real engines, ubuntu-latest where supported, cancel superseded runs. One logical batch = one commit including tracker; 50+ files/findings where coherent, not artificial. Record exact-head evidence, no auto-merge, tag or publication.

## Findings and acceptance

Historical finding IDs below are preserved for traceability; the prefix AUTH does not denote application scope. Confirmed source findings are not automatically reproduced runtime failures.

| ID | Priority | Native finding and acceptance |
| --- | --- | --- |
| DBL-AUTH-01 | P1 | General named CHECK definitions absent. Extend Blueprint and existing grammar with minimal structured scalar/column comparisons, IN, AND/OR/NOT, null tests; explicit trusted migration expressions only where necessary. Validate names and literals, SQL UNKNOWN semantics, SQL Server bit syntax, actual enforcement/version support. CREATE across five engines; named add/drop only when supported, explicit rejection otherwise. Test invalid writes, nullable cases, default interactions, enum parity, disabled/untrusted checks and rollback. |
| DBL-AUTH-02 | P1 | Column collation and portable comparison intent absent. Distinguish native, case-sensitive and byte-exact equality; no false promises based on binary-named collations. Verify padding, Unicode, NUL, max bytes, indexing, joins, FK equality, ALTER and version support; fail unsupported explicitly. Preserve defaults. |
| DBL-AUTH-03 | P1 | Native descriptor/semantic comparison absent. Inspect actual catalog/schema/table, ordered keys, types/length/precision, nullability/default/generated/identity, collation, indexes, FK pairs/actions, CHECK and trust/enforcement. Distinguish absent, unreadable, unknown, unsupported; normalize semantics not raw strings; no success on incomplete metadata. Explicit migration/readiness boundary only; deterministic mismatch diagnostics and expected subsets. |
| DBL-AUTH-04a | P1 | PostgreSQL dialect has no generated identifier bound (standard 63 bytes). Validate explicit names/physical segments with engine limits; deterministic shortening and collision tests. |
| DBL-AUTH-04b | P1 | Generated index/FK names omit physical prefix; separator concatenation and lowercasing can also alias distinct identities. Preserve legacy names when safe, document compatibility and never auto-rename installed objects. Test two prefixes, qualified names, collision pairs and lifecycle. |
| DBL-AUTH-04c | P1 | FK arity/local columns/duplicates not validated at CREATE; validate composite order, names, local columns, SET NULL nullability and native parent constraints. ALTER may refer to existing columns. |
| DBL-AUTH-04d | P1 | Inspected SQLite native PDO construction does not initialize FK enforcement; existing test enables it manually. Verify effective policy on initial/reconnected/pooled writers including hooks and externally configured handles; explicit strict policy and compatibility decision. |
| DBL-AUTH-04e | P1 | Nontransactional DDL can leave objects without ledger record; existing MySQL partial-DDL test documents this behavior. Durable dirty/incomplete state and deliberate recovery/adoption only after structural proof, no blind replay or auto-drop. Test interruption after table/index creation, lease loss, log failure, down failure and uncertain outcomes. |
| DBL-AUTH-04f | P1 | dropAllTables inventories broad namespaces; SQL Server pre-step drops all user FKs and PostgreSQL CASCADE can affect unrelated objects. Preserve explicitly authorized legacy whole-database contract where justified; define separate safe scoped reset, reject external dependencies, test partial failures and exact authorization. |
| DBL-AUTH-04g | P2 | Prefix-leading and qualified logical names bypass prefixing; define consistent logical/physical contract across DDL/DML/cache/ledger; no blanket breaking rename. |
| DBL-AUTH-05 | P1 | Existing insertIfAbsent, insertIfAbsentAny, withRecursive, lockForUpdate, savepoints and transactions must be qualified, not duplicated. Competing updates, bounded traversal, retry classification, transaction/lease ownership and uncertain commits. Generic fixtures only. |
| DBL-AUTH-06 | P1 | binary() is BYTEA/BLOB/VARBINARY(MAX), not bounded key storage. Add a bounded binary contract with actual byte limits, portable indexes and PDO binding; preserve binary() semantics. |
| DBL-AUTH-07 | P1 | SchemaManager uses generic selectResultSets via execute, allowing reader selection; generic fetch mode and swallowed nextRowset PDO errors also need review. Authoritative writer metadata with known fetch format; fail closed on catalog errors. |
| DBL-AUTH-08 | P1 | PG existence queries assume current_schema(), SQL Server assumes dbo, SQLite defaults to sqlite_master; native name resolution may differ. Verify actual object identity, base table versus view, attached DB, temp shadowing, schema/prefix isolation; explicit qualification where needed. |
| DBL-AUTH-09 | P1 | SQLite compiler omits lockForUpdate/sharedLock clauses; qualify deferred versus immediate write transaction semantics and competing cycle-like graph writes; no pretend row-lock equivalence. |
| DBL-AUTH-10 | P1 | FK toggles during destructive DDL do not preserve original policy; preparation is outside try/cleanup. Pin handle, restore original state or discard, verify failure/cancellation/transaction restrictions, do not leak disabled enforcement. |
| DBL-AUTH-11 | P2 | DriverProfile, MySQL-family and SQL Server already contain native claim catalog queries and enforcement checks. Reuse only semantically equivalent primitives; preserve specialized claim correctness and performance, do not introduce extra query-path work. |
| DBL-AUTH-12 | P2 | Shared schema identifier validation allows qualified segments for column/index/constraint names; validate actual SQL position. Reject duplicate or missing key columns before CREATE where possible. |
| DBL-AUTH-13 | P1 | Base dialect ignores table in DROP INDEX and RENAME INDEX; qualified tables can target wrong namespace. Generic rename table wraps qualified destination even where only leaf names are legal; PG implicit primary drop derives name rather than resolving actual object. Qualify or reject cross-namespace operations; test same-named objects and actual catalog identity. |
| DBL-AUTH-14 | P1 verification | MySQL/PG/SQL Server hasTable queries include views; inspect base-table semantics and preserve documented existence contract if changing it would break callers. Verify metadata visibility and case comparisons. |
| DBL-AUTH-15 | P1 verification | Strict claim eligibility already checks several disabled constraints. Test disabled/untrusted FK/CHECK, uniqueness, exact comparison and SQL modes across engines; do not equate successful claim with schema readiness. |
| DBL-AUTH-16 | P1 verification | SchemaManager invalidates cache tags after all DDL statements succeed; partial DDL and destructive failures may leave stale cache state. Trace native statement invalidation, transactional callbacks and affected object scope; fault-inject and fix only demonstrated gaps. |

Primary evidence: [SchemaGrammar](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/src/Schema/SchemaGrammar.php), [SchemaManager](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/src/Schema/SchemaManager.php), [SchemaDialect](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/src/Schema/Dialect/SchemaDialect.php), [Column compiler](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/src/Schema/SchemaColumnCompiler.php), [DriverProfile](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/src/Driver/Support/DriverProfile.php), [MigrationRunner](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/src/Migration/MigrationRunner.php), [migration failure test](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/tests/Integration/MigrationEdgeCasesIntegrationTest.php#L286), [SQLite compiler](https://github.com/infocyph/DBLayer/blob/a5f7736cbaf991979733c426f9f567867ad6878c/src/Driver/SQLite/SQLiteCompiler.php#L30).

## Live acceptance tracker (authoritative)

Reconciled at `2534b028226a18f837c2544cacc759d966d7a050`. The old AS-00–15 workstreams and historical sub-batch entries are evidence references, not a pending-task count. This replaces the stale execution queue without removing original acceptance requirements. Counts refer to the stable acceptance IDs below, not commits or broad workstreams.

- Verified implementation milestones: **13** (covered by the latest fully green ancestor; not a certificate of untested residual scope).
- Implemented, awaiting full hosted verification: **4** (do not reimplement unless CI fails).
- Remaining actionable acceptance items: **16** (includes final audit and release gates).
- Superseded implementation attempt: AS-12d2 is replaced by AS-12d2r1; count Q02 once.
- Open PR review threads: **0** at inspection. Latest fully green ancestor `9aef5f5658552119c64017e38576a496df1808e1`: [Security & Standards 49131830877](https://github.com/infocyph/DBLayer/actions/runs/49131830877), [Documentation 49131830269](https://github.com/infocyph/DBLayer/actions/runs/49131830269). All six QA, three analysis, three benchmarks, preparation, clean install and documentation succeeded. Current implementation head `2534b028226a18f837c2544cacc759d966d7a050`: [Security & Standards 49134731904](https://github.com/infocyph/DBLayer/actions/runs/49134731904) has three QA still running and no observed failures; [Documentation 49134731674](https://github.com/infocyph/DBLayer/actions/runs/49134731674) passed. No final exact-head claim.

### Verified implementation milestones

| ID | Workstream | Completed acceptance subset | Evidence |
| --- | --- | --- | --- |
| V01 | AS-00 | Baseline repository/PR, dependency range resolution and required CI matrix established | AS-00; PR 43; six QA, three analysis, clean install and docs |
| V02 | AS-01/02 | Standard identifier bounds and position validation; prefix-aware generated names, blueprint collision rejection, CREATE key arity/order/SET NULL validation | AS-01a–j; AS-02a–f |
| V03 | AS-03 | Structured CHECK construction: scalar/column, null, membership and boolean composition; compiler validation | AS-03a–d; native semantic gaps tracked R03 |
| V04 | AS-04/07 | Native CHECK lifecycle and guarded typed constraint drop; current SQLite native ALTER and lexer/catalog support | AS-04a–j; AS-07u3–u5; residual metadata semantics R06–R07 |
| V05 | AS-05 | Explicit native character collation and case-sensitive indexed lookup qualification | AS-05a–b |
| V06 | AS-06 | Bounded binary definitions, native binding, length-discriminated uniqueness, exact stored octets and composite FK equality | AS-06a–f; residual truncation/return boundary R05 |
| V07 | AS-07 | Writer-authoritative associative catalog reads and native column, index, PK, FK, CHECK inspection including SQLite extraction | AS-07a–u5; residual completeness R06 |
| V08 | AS-08 | Typed subset comparisons and invalid expectation rejection, including named FK disambiguation | AS-08a–i3 |
| V09 | AS-09 | Native enforcement initialization/restoration, observable pool baselines, backend identity and persistence rejection | AS-09a–h6; residual isolation R08–R09 |
| V10 | AS-10 | Authorized bulk reset, prefix rejection, scoped inventory, visible FK preflight, pinned execution, enforcement restoration and partial-DDL invalidation | AS-10a–f/p1–p3 |
| V11 | AS-11 | Durable apply/rollback markers, explicit operator recovery, writer/frame/namespace fencing and batch overflow rejection | AS-11a–i12; residual proof R10 |
| V12 | AS-12 | SQLite transaction modes, writer-routed structured locking, cache bypass and deferred stream/frame protection | AS-12a1–b3f |
| V13 | AS-12 | SQL Server trusted and PostgreSQL validated claim constraints, pre-execution claim writer/frame fence | AS-12c1–d1r1 |

### Awaiting verification (Q)

| ID | Batch | Acceptance |
| --- | --- | --- |
| Q01 | AS-07u5f10 | MariaDB PDO option normalization; verify no remaining diagnostic |
| Q02 | AS-12d2/d2r1 | Executed listener diagnostic isolation, known result and cache visibility |
| Q03 | AS-12d3 | Independent-writer claim contention, no retry and explicit recovery |
| Q04 | AS-12e1 | Five-engine bounded recursive self-loop/cycle, prefix and tenant isolation |

### Remaining acceptance queue (R)

| ID | Original scope | Exit condition |
| --- | --- | --- |
| R01 | AS-01 / DBL-AUTH-04a,b,g; 12,13 | Resolve residual identifier/catalog ownership and logical/physical prefix ambiguity; test same-name objects and case-folded collisions; document explicit-name compatibility and custom PostgreSQL identifier limits. |
| R02 | AS-02 / DBL-AUTH-04c | Finish native composite SET NULL/primary membership and ALTER existing-column enforcement qualification, or record explicit engine rejection. |
| R03 | AS-04 / DBL-AUTH-01 | Complete remaining native CHECK acceptance: UNKNOWN/NULL, default and enum interaction, disabled/untrusted enforcement, native version capability and rollback; reuse existing tests where sufficient. |
| R04 | AS-05 / DBL-AUTH-02 | Qualify native padding, Unicode and NUL comparison, index/join/FK and ALTER behavior; define explicit unsupported exact-character equality cases. |
| R05 | AS-06 / DBL-AUTH-06 | Qualify bare bounded-binary overflow/truncation under native modes, PDO return normalization and supported indexed byte limits; document unsupported cases. |
| R06 | AS-07 / DBL-AUTH-03,07,08,14 | Close catalog completeness/visibility, base table/view and identity consistency; verify multi-read writer/namespace changes fail closed, including absent/unreadable distinctions. |
| R07 | AS-08 / DBL-AUTH-03,11 | Finish semantic comparison contract: CHECK normalization or explicit exact-text boundary; index direction/collation/expression/null and FK deferrability/MATCH expectations as supported; reject unknown requested attributes, avoid claim catalog regressions. |
| R08 | AS-09 / DBL-AUTH-04d | MySQL/MariaDB temporary/advisory-lock residue policy; qualify reliable detection/reset/discard or explicitly constrain supported pool usage. |
| R09 | AS-09 / DBL-AUTH-04d | SQL Server temporary/application-lock and reader topology isolation; document externally pooled/proxy and raw native state boundaries, qualify fail-closed behavior. |
| R10 | AS-11 / DBL-AUTH-04e | Require explicit structural recovery proof for verified adoption; qualify interruption/lease/log/down failures and native ledger identity limits. Preserve explicit operator-attestation distinction. |
| R11 | AS-10 / DBL-AUTH-04f,10,16 | Finish scoped reset authorization and external dependency/case/visibility boundaries; verify partial failures, restoration or discard, and transaction-aware cache handling. |
| R12 | AS-12 / DBL-AUTH-05,15 | Finish claim eligibility matrix and native uncertainty/transaction retry qualification; preserve known outcome, no unsafe replay and specialized performance. |
| R13 | AS-12 / DBL-AUTH-05,09 | Qualify concurrent graph mutation and transaction serialization; document native recursion and branching resource bounds. No generic graph subsystem. |
| R14 | AS-13 | Integrated native five-engine generic DDL/DML and schema drift qualification; acceptance cross-check for R01–R13. |
| R15 | AS-00/14 | Complete remaining whole-codebase review, PHPForge evidence/dispositions, dependency compatibility and public BC/documentation audit; zero actionable analyzer/review findings. |
| R16 | AS-15 | Restore deferred workflow triggers; exact-head mandatory and optional qualification, performance and compatibility/version decision; no automatic merge or release. |

### Execution and closure policy

- Start with Q01–Q04 CI reconciliation; record exact tested revision, workflow and outcome. Then prioritize R12/R13, R08/R09, R10/R11, R01–R07, R14–R16. Do not keep opening exploratory sub-batches when a bounded acceptance item can be closed.
- Every logical implementation commit references at least one live acceptance ID and updates its disposition. Move an R item to Q only when its exit condition is implemented; move Q to V only with sufficient hosted evidence. If evidence from an existing test already meets an exit condition, cite it and close the item without code churn. If an item is genuinely unsupported, record the precise compatibility/safety boundary and explicit disposition; do not silently delete scope.
- Report opening and closing R/Q/V counts, IDs moved, failures, and newly discovered items with rationale. A remediation or superseded commit is not an additional completion. Preserve stable IDs; never renumber the queue. Keep historical AS entries below as evidence only; their old pending text reflects the date of that entry, not current status.
- This is a reconciled baseline, not directly comparable to the prior informal ten-workstream list. The next change must show actual ID movement, or explicitly say no acceptance item closed.

## AS-00 evidence and review backlog

- Initial inventory: 350 tracked files, 169 source, 73 test; targeted schema, driver, query, migration, connection and transaction paths inspected. Exhaustive behavioral review remains open: review remaining DB, repository, security, monitoring, pagination, cache, event, support, tests, examples, docs and automation paths in bounded groups. Record new DBLayer findings here, distinguish source observations from reproduced failures; avoid reopening already-fixed 6.2–6.4 work absent new evidence.
- Latest published specialist versions checked via GitHub: ArrayKit 5.4.0, CacheLayer 4.2, InterMix 11.3, Runwire 4.1.1; existing Composer ranges cover them. PHPForge remains dev-main@dev (no published GitHub release). Verify PSR Log and resolved stable/lowest matrices in hosted CI; no speculative dependency bumps.
- No open issues or PRs and no feature-branch runs at initial inspection. Preserve all workflow definitions. Security & Standards and Documentation remain automatic; Native Transport, Release Performance and Downstream Smoke are temporarily manual-only by maintainer direction. Restore their PR triggers and run exact-head qualification before release. PR triggers ordinary baseline; no test execution yet.
- Earlier DBLayer feedback records corrected structured recursive CTE, qualified pluck, native transaction ambiguity, pool ownership and TLS fixes. Carry relevant regression coverage forward, not the external consumer queue.
- EXEC-03: source inventory and targeted observations verified; full source review, runtime reproductions, compatible resolution, CI, performance and release evidence pending. No release-readiness claim.

## AS-00b — temporary CI scheduling

- Incoming head: `d55ad286bbac21eb70e53e352d48763841fad3ea`. Latest observed AS-01a runs: Documentation, Downstream Smoke and Native Transport succeeded; Security & Standards and Release Performance still running. No final baseline claim.
- Remove automatic PR triggers only from Native Transport (specialized transport qualification), Downstream Smoke and Release Performance; retain workflow_dispatch and all job contents, concurrency cancellation, Security & Standards (five-engine QA, analyzers and security) and Documentation. No test skips or threshold changes. Restore and qualify deferred workflows before release; native transport may be dispatched earlier when its affected paths change.
- Branch-protection status checks were not readable (403); no rulesets returned. Required status configuration remains unverified. Already-running optional jobs are not cancelled by this change.

## AS-01a — PostgreSQL generated identifier limit

- Incoming head: `ecc65d44856e43d2a638771858da148cf076d6d3`. Standard PostgreSQL 63-byte generated index/FK names now use the existing deterministic grammar shortening algorithm; unchanged shorter names, no existing object rename. Custom PostgreSQL builds with a different identifier limit remain a capability verification task.
- Regression: compiler matrix checks deterministic names, length, distinct long names and FK/index distinction. Hosted CI pending; no local test execution. CORE-01, COMPAT-02, TYPE-01, DATA-01 and EXEC-03: targeted source change reviewed; runtime and analyzer evidence pending.
- Remaining AS-01: explicit identifier limits/context, prefix and namespace lifecycle, ambiguity and collision policy; do not mark the batch complete based on this sub-batch alone.

## AS-01b — PostgreSQL qualified schema operations

- Incoming head: `f4bf62fbeb1d88ca4c285374e6d2e772b97537ad`. PostgreSQL DROP INDEX and ALTER INDEX RENAME now resolve an unqualified index in the explicitly qualified table schema and reject a conflicting explicit schema. Table rename emits a leaf destination and rejects an explicitly different schema.
- Regression covers qualified index drop/rename, same-schema table rename and cross-schema rejection. Unqualified table/index behavior retained; this does not prove index ownership within a schema or solve unqualified search_path resolution. SQLite qualified lifecycle and PG implicit primary naming remain pending.
- CORE-01, COMPAT-02, DATA-01, EXEC-03: source and test changes prepared; hosted evidence pending.

## AS-02a — Native composite key validation

- Incoming head: `5cb38cbe90fcc72f214fb642a99a2cccf31c6996`. Shared grammar validation rejects empty/duplicate key columns, qualified key column names, FK arity mismatch and undeclared local columns on CREATE. ALTER continues to allow existing columns outside the current blueprint. Foreign target types and parent keys remain native DB/inspection responsibilities.
- Tests: five-dialect compiler matrix, eight negative definitions and valid ALTER controls. Native integration, SET NULL policy, case-folding semantics and exact-head analyzer evidence remain pending.
- CORE-01, TYPE-01, SEC-01, DATA-01, COMPAT-02, EXEC-03: minimal shared DDL-only checks; no query hot-path changes. Hosted evidence pending.

## AS-02b — Mandatory analysis remediation

- Incoming head: `db3ea44c4818575d882d9ee19a8f2251b0896148`; [Security & Standards run 49084480958](https://github.com/infocyph/DBLayer/actions/runs/49084480958). All three PHP analysis jobs reported the same five PHPStan errors (one cognitive complexity, four regex offset access diagnostics) and one Psalm missing throws annotation. Documentation passed; QA was running when inspected.
- Extracted the CREATE-only definition validation as one cohesive method, added the actual exception contract and asserted regex capture presence before comparisons. No suppression, detector change, reduced assertion, or runtime query path modification.
- FLOW-02, STRUCT-01, TYPE-01, COMPAT-02, EXEC-03: source fixes committed; exact-head hosted verification pending. Prior failing analysis is not reclassified as passing until rerun succeeds.

## AS-02c — QA formatting remediation

- Incoming head: `7f753d742ec8326546772527c6324741f4f177a1`. Prior revision PHP 8.4 prefer-lowest QA job [150986770724](https://github.com/infocyph/DBLayer/actions/runs/49084480958/job/150986770724) reported one Pint ordered_class_elements finding in SchemaGrammar; Rector passed.
- Relocated the private validation methods into alphabetical order, preserving all logic and tests. FLOW-02/COMPAT-03: correction committed, no style rules changed; hosted verification pending.

## AS-01c — Explicit identifier length validation

- Incoming head: `942c32783641fd30107f6c60b3e5d8f2924a815b`. Shared schema-dialect validation rejects overlong individual identifier segments before quoting. PostgreSQL 63, MySQL/MariaDB 64, SQL Server 128; SQLite has no added artificial limit. Existing ASCII identifier contract means byte and character length coincide. Generated names still use existing shortening; explicit names are never silently truncated.
- Regression covers exact limit, oversized table/column/index/schema segment on four bounded dialects. Physical prefix handling is exercised through the shared wrap boundary; SQL Server sp_rename string paths, context-specific names, actual server capabilities and collision policy remain separately pending. No change to DML compiler or runtime.
- COMPAT-02, TYPE-01, DATA-01, SEC-01, EXEC-03: rejects previously accepted invalid/truncated schema identifiers; this is a compatibility-sensitive correctness fix and must be documented in release notes. Hosted CI pending.

## AS-01d — Prefix-aware generated names

- Incoming head: `6b817f70c633e871483fc512a499f6c38e45b83d` passed [Security & Standards 49084900849](https://github.com/infocyph/DBLayer/actions/runs/49084900849) (six QA, three analysis, three standard benchmarks, preparation and clean install) and [Documentation 49084900650](https://github.com/infocyph/DBLayer/actions/runs/49084900650). AS-01a–c and AS-02a–c are verified at that revision; remaining scope stays open.
- Generated index/FK names now use the physical table identity, including prefix. Explicit and unprefixed names unchanged. Existing prefixed installations keep their original stored names; no automatic rename. Document compatibility and require explicit actual names for legacy drop/rename operations.
- Five-dialect compiler coverage added. Separator/case collisions, qualified SQLite lifecycle and real shared-database isolation remain pending. CORE-01/COMPAT-02/DATA-01/EXEC-03: source and docs committed; exact-head hosted verification pending.

## AS-01e — SQLite qualified index and table syntax

- Incoming head: `0df89d4ed663a38f393d3d6315486411bb8d4075`. Move CREATE INDEX formatting to native dialect boundary; SQLite qualifies the index name, not the table in its ON clause. DROP INDEX follows explicitly qualified table namespace, conflicting index namespace rejected. Same-schema table rename emits the required leaf destination.
- Compiler regression covers attached-schema CREATE/DROP INDEX, table rename and cross-schema rejection. Real attached database execution and actual index ownership within namespace remain pending; FK references across attached databases are not addressed here. No normal query path modifications.
- CORE-01/TYPE-01/DATA-01/COMPAT-02/EXEC-03: source changes committed; hosted verification pending.

## AS-01f — Shared namespace helpers and native SQLite regression

- Incoming head: `6d9e479af650540a11bc8910ce99cfee00466f7e`. Consolidated identical PostgreSQL/SQLite local rename and index namespace resolution into existing SchemaDialect; no new abstractions or changed SQL contract.
- Added real SQLite attached-memory database regression with identically named indexes in main and aux, dropping only aux index and renaming only aux table. Uses SchemaManager and native catalog results, not SQL snapshots alone.
- STRUCT-02/CORE-01/DATA-01/EXEC-03: source/test committed; hosted execution pending.

## AS-01g — Namespace helper formatting

- Incoming head: `04b213e37f0287a000de58090ef7aa40dc9eb98e`. Source reinspection found spacing defects from the helper extraction; corrected before qualification. No SQL behavior changes. Hosted checks pending.

## AS-01h — Leaf-only schema identifiers

- Incoming head: `26839d3f223c44aab7bbe9091eafba3805eb67c8`. Validate individual column names, key columns, FK/PK constraint names and rename targets as unqualified identifiers. Preserve qualified table and source index names for schema-aware operations. Direct column compiler also validates leaf names.
- Regression exercises invalid qualified column/constraint positions, including direct compiler usage. This rejects malformed DDL earlier without changing legitimate qualified table or index lifecycle operations.
- TYPE-01/SEC-01/COMPAT-02/EXEC-03: committed; exact-head QA and analysis pending. Remaining SQL Server rename length, naming collision policy, logical/physical ambiguity and FK nullability remain open.

## AS-02d — Foreign-key SET NULL validation

- Incoming head: `d7830a85b18b9e7085676a61a339255b384d2c49`. CREATE validates ON DELETE/UPDATE SET NULL against declared nullable local columns, including all members of composite keys. ALTER keeps native validation for pre-existing columns. Primary-key membership declared separately and dialect-specific enforcement remain qualification targets.
- Five-engine compiler coverage: both referential actions reject partially nonnullable composite keys and accept all-nullable keys. Actual rejected writes and native FK enforcement are still pending. No application-specific fixtures or normal query path changes.
- CORE-01/TYPE-01/DATA-01/COMPAT-02/EXEC-03: source and tests committed; exact-head CI pending.

## AS-02e — Mandatory QA and documentation correction

- Incoming head: `04453b8f29d1e5406bf242b552ef1af8f4684cd1`. [Security & Standards 49085508426](https://github.com/infocyph/DBLayer/actions/runs/49085508426): all three analysis and benchmark jobs passed; six QA jobs failed. Inspected PHP 8.4 stable log: only Pint blank_line_before_statement in SchemaColumnCompiler, Pest and Rector passed. [Documentation 49085508069](https://github.com/infocyph/DBLayer/actions/runs/49085508069): Sphinx unexpected indentation and unindent in schema-migrations.rst.
- Corrected blank line and stray indentation. No logic, assertions or gate changes. Exact-head hosted verification pending (EXEC-03/FLOW-02).

## AS-01i — Remaining native rename and conventional primary naming

- SQL Server sp_rename now validates each identifier segment and requires leaf column/index names. Same-schema table rename may use an unqualified destination; explicitly different schema still rejected.
- PostgreSQL implicit primary drop uses the physical table leaf (not a flattened qualified name). Long table names require an explicit stored constraint name; conventional short names still assume native default naming, and custom/colliding names require explicit names. No catalog ownership claim.
- Compiler regressions added. Actual catalog-resolved primary identity deferred to AS-07; naming ambiguity/collision work remains open. Hosted verification pending.

## AS-02f — Table-level primary membership and SET NULL

- Exclude columns participating in a table-level primary key from the nullable FK action set, even when a column definition has nullable() enabled. Five-dialect regression covers composite primary membership.
- No change to standalone nullable column policy or native ALTER handling. SQLite's legacy nullable primary-key behavior is not treated as portable primary semantics. Native enforcement and actual server catalog qualification remain pending.
- CORE-01/DATA-01/COMPAT-02/EXEC-03: source/test committed; hosted CI pending.

## AS-01j — Deterministic naming collision rejection

- Validate resolved index names and FK names independently before compiling any CREATE or ALTER statements. Detect delimiter collisions and duplicate generated or explicit names within a blueprint without changing historical unprefixed naming conventions.
- Five-dialect negative/explicit-override regression and duplicate FK name regression. Catalog-wide collisions, case-equivalent explicit names on engine-specific collations, and logical/physical prefix ambiguity remain outside this local check. Existing stored names are not rewritten; docs explain the explicit-name escape hatch.
- CORE-01/COMPAT-02/DATA-01/EXEC-03: committed; hosted evidence pending.

## AS-03a — Initial structured named CHECK predicates

- Introduced migration-only CheckPredicate and Blueprint::check(name, predicate). Supports finite scalar comparison, column-to-column comparison and IS [NOT] NULL. CREATE emits native named CHECK, validates referenced columns and duplicate names; ALTER explicitly rejected until lifecycle implementation.
- Safe initial string subset excludes backslash/NUL (avoid mode-sensitive SQL literal escapes); apostrophes doubled, SQL Server Unicode prefix and dialect boolean values. Full string handling, IN and boolean composition, trusted expressions, constraint namespace conflicts and native lifecycle/enforcement/version capability remain pending; no runtime guarantee from compilation.
- Five-dialect compiler coverage plus invalid operator, nonfinite numeric, missing column, duplicate name and unsupported ALTER checks. CORE-01/TYPE-01/SEC-01/DATA-01/EXEC-03: initial implementation committed, hosted verification pending.

## AS-03b — CHECK predicate QA style remediation

- Incoming `73324e656353deeb31b17e3741a8d8d83325524d`: [Security & Standards 49086171189](https://github.com/infocyph/DBLayer/actions/runs/49086171189) all analysis, clean install and benchmark jobs passed; six QA jobs failed. Inspected PHP 8.6 stable log: Pint flagged CheckPredicate.php (single_quote, braces_position and truncated additional rule name); Pest and Rector passed. Documentation succeeded.
- Normalize literal quoting and use a nonempty constructor as the single left-column validation boundary. No predicate capability removed or analyzer/style gate weakened. Exact-head verification pending.

## AS-03c — Structured CHECK membership

- Add CheckPredicate::in(column, values, negated) with native IN / NOT IN and scalar-only nonempty list, preserving SQL UNKNOWN behavior rather than implicitly adding IS NOT NULL.
- Share finite-number and mode-sensitive string validation with scalar comparison. No raw SQL or NULL in lists; use explicit null predicate where needed. Compiler tests cover five dialects and invalid lists/values. Native enforcement remains pending.
- CORE-01/TYPE-01/SEC-01/DATA-01/EXEC-03: implementation committed; hosted verification pending.

## AS-03d — Structured boolean CHECK composition

- Add immutable allOf, anyOf and negate factories, with explicit parentheses at each child boundary. Nested column validation traverses every predicate. Existing scalar and membership methods retain their contracts; list shape validation now accepts array keys at the type boundary and checks them explicitly.
- Five-dialect nested compiler coverage and missing nested column regression. No raw string escape hatch; three-valued logic remains native, runtime semantics still pending. CORE-01/TYPE-01/DATA-01/SEC-01/EXEC-03: committed, hosted verification pending.

## AS-04a — Native named CHECK lifecycle

- Add Blueprint::dropCheck and ALTER add/drop compilation for MySQL, MariaDB, PostgreSQL, SQL Server (WITH CHECK ADD validates existing rows). MySQL DROP CHECK versus MariaDB DROP CONSTRAINT. SQLite explicitly rejects independent table-level constraint lifecycle, no silent rebuild.
- ALTER can reference existing columns; native server validates them. Compiler tests cover exact SQL for four engines and SQLite rejection. Server-version/session capability checks, actual enforcement and rejected writes remain pending; CREATE compilation alone must not be treated as enforcement certification.
- CORE-01/DATA-01/TYPE-01/COMPAT-02/EXEC-03: committed; hosted verification pending.

## AS-04b — Native CHECK write and lifecycle qualification

- Added hosted integration tests using existing driver matrix: named CHECK accepts valid rows and SQL UNKNOWN, rejects invalid inserts/updates; four ALTER-capable engines reject adding constraints over invalid existing rows, accept after correction, reject subsequent invalid writes, and permit them after drop.
- Added user documentation for structured predicates, null semantics, supported lifecycle and current limitations. No local execution or skips added. Exact-head native evidence remains pending; unsupported version/session detection and trusted-expression decision remain open (DATA-01/OPS/EXEC-03).

## AS-04c — Mandatory CHECK analyzer remediation

- Incoming head `1db228bbe90a10b540ca8fb9e17dd644a78d7233`, [Security & Standards 49087057265](https://github.com/infocyph/DBLayer/actions/runs/49087057265): all three analysis jobs failed; PHP 8.6 log reports two PHPStan argument.type, two Psalm ArgumentTypeCoercion (named variadic keys), and one MissingClosureReturnType. Documentation and standard benchmarks passed, QA still running at inspection.
- Normalize variadic predicate arguments to list values, preserving order even for PHP named variadic arguments. Give the reused integration callback an explicit void return. No suppressions or skipped tests; exact-head verification pending.

## AS-04d — Current SQLite native ALTER CHECK

- Maintainer direction: target current engine support, not legacy compatibility. SQLite 3.53.0 introduced native ADD/DROP CHECK; upstream [3.53 release notes](https://sqlite.org/releaselog/3_53_0.html) and [3.55.0 tagged grammar](https://github.com/sqlite/sqlite/blob/version-3.55.0/src/parse.y) confirm ADD CONSTRAINT name CHECK and DROP CONSTRAINT name syntax. This supersedes earlier SQLite rejection decisions in AS-04a/b. No table rebuild or writable_schema.
- Remove SQLite-specific rejection overrides and use common native DDL. Add SQLite to existing compiler and actual write/lifecycle tests without skips. Document minimum native feature requirement; no old-version emulation or legacy gates. CI must use PDO SQLite linked to a current library; PHPForge shared workflow has no custom SQLite provisioning input, so verify actual hosted support before qualifying. Keep the existing PHP matrix.
- Native ALTER NOT NULL is a separate batch; arbitrary column type, FK and PK operations still require separate design. Effective enforcement and catalog truth remain mandatory regardless of engine version. EXEC-03: committed, hosted verification pending.

## AS-04e — Native standalone nullability alteration

- Add Blueprint::setNotNull and dropNotNull commands for PostgreSQL and current SQLite via native ALTER COLUMN syntax. Explicitly reject engines that need full column definitions and create-time changes. Do not reinterpret general change() as nullability-only.
- Compiler tests cover supported SQL, unsupported dialects, create-time and qualified column rejection; integration tests cover existing NULL rejection, successful change, rejected subsequent writes, reversal and data preservation.
- No old-version emulation. Document the current SQLite requirement and native CHECK/NOT NULL matrix. Hosted evidence pending.

## AS-04f — Current SQLite named foreign-key drop

- Verified upstream 3.55.0 alter.c dropConstraintFunc allows CHECK, NOT NULL and named REFERENCES/FOREIGN constraints, but not PK/UNIQUE; native ADD FOREIGN KEY is absent from parser. Remove only SQLite DROP FOREIGN rejection, retain unsupported ADD/PK and no rebuild. Existing supportsAlterForeignKeys flag remains the ADD gate.
- Five-dialect compiler coverage and actual SQLite test: FK blocks invalid inserts before drop, permits afterwards, existing rows/index and independent CHECK remain intact. No skips, old-version fallback or unsafe schema rewrite. Catalog proof of constraint kind before DROP remains an AS-07 concern.
- Hosted runtime proof pending. CI must actually link current SQLite.

## AS-04g — Documentation and current-engine qualification policy

- Correct Sphinx title underline warning reported by [Documentation 49087550969](https://github.com/infocyph/DBLayer/actions/runs/49087550969). No documentation warning suppression.
- Maintainer decision: implement current native database features, no legacy database compatibility branches or emulation for this work. Qualify against current engine versions; keep PHP 8.4/8.5/8.6 and supported dependency matrices. Session enforcement, actual catalog state, and failure semantics still matter. Existing version-aware unrelated APIs are not removed.
- SQLite current-native tests are mandatory and not filtered by SQLite library version. If the hosted PDO SQLite library is outdated, update the CI environment rather than weakening coverage. Shared workflow configuration has no per-job SQLite provisioning hook observed; if needed, coordinate CI runtime support separately. Exact-head qualification pending.

## AS-04h — DDL failure contract and Unicode SQL assertion

- Incoming head `0ee19608ee8ae4694ecbf84416c84d572bca2956`, [Security & Standards 49087677380](https://github.com/infocyph/DBLayer/actions/runs/49087677380): all three analysis and benchmark jobs passed, clean install passed; six QA failures. Inspected PHP 8.4/8.6 stable: 1403 passed, nine failed; Pint and Rector passed. Documentation passed. DDL uses ConnectionException (not QueryException), SQLite native DROP CONSTRAINT returns syntax error on hosted library, SQL Server emits correct N-prefixed Unicode literals.
- DDL test assertions now verify structured native constraint error codes/states rather than accepting any exception (syntax errors must still fail). SQL Server expected SQL includes Unicode prefix. No test skipped or weakened. Current SQLite provisioning remains required; exact-head evidence pending.

## AS-04i — Pin current SQLite in hosted QA

- Confirmed old hosted PDO SQLite via actual DROP CONSTRAINT syntax failure in prior QA. Upstream latest release 3.55.0 (2026-12-07); pin official amalgamation and published SHA3-256, build an isolated shared library inside RUNNER_TEMP, verify PDO version and native ALTER before writing the loader path to GITHUB_ENV for the following QA step.
- PHPForge shared workflow exposes no setup hook. DBLayer root Composer post-update-cmd calls a CI-only guard (GitHub Actions reusable job id run and SQLite service env); no changes to external repos, no sudo, no global install, no vendor patches, no skips. Consumers do not execute root dependency scripts. Local Composer updates are no-op. This is temporary CI provisioning until the shared runner provides a current library.
- Risk: static PDO linkage or shared job guard mismatch must fail/ be investigated; actual hosted evidence pending. No release readiness claim.

## AS-05a — Explicit native character collation

- Add ColumnDefinition::collation(name) and shared CREATE/full ALTER character-column compilation, preserving default behavior. PostgreSQL supports qualified collation identifiers, other engines use validated unqualified names. Native server validates existence/encoding; computed SQL Server columns and noncharacter types reject explicit modifiers.
- Five-dialect CREATE and four-dialect ALTER compiler tests; invalid types, unsafe names, and namespace rejection coverage. No byte-exact promise from collation naming; runtime equality, index behavior, and exact binary contract remain pending. SQLite general change() remains unsupported.
- TYPE/SEC/DATA/COMPAT/EXEC-03: source/tests/docs committed, hosted proof pending.

## AS-06a — Bounded native binary column definitions

- Optional binary length (1–8000 bytes), preserve unbounded default. MySQL/MariaDB/SQL Server VARBINARY(n), PostgreSQL BYTEA with octet_length CHECK, SQLite BLOB with typeof and byte length CHECK (NULL allowed according to column nullability).
- Compiler tests for all five dialects, invalid limits and unsupported PG/SQLite bounded changes; reject bounded generated columns rather than discard enforcement. No claim of portable byte-exact equality, indexability across all sizes, strict truncation behavior, or correct binary binding yet. Native binding, strict session policy, FK/index equality and actual rejected writes remain pending.
- CORE/TYPE/COMPAT/DATA/EXEC-03: initial DDL implementation committed; hosted verification pending.

## AS-04j — Hosted SQLite provisioning evidence and PHPCS remediation

- Incoming head `bb5136f994d7b120536a9136231f1be5be97c054`, [Security & Standards 49088758493](https://github.com/infocyph/DBLayer/actions/runs/49088758493): all six QA and all three analysis jobs failed; benchmarks, clean install and documentation passed. Inspected PHP 8.6 stable QA log confirms PDO SQLite 3.55.0 native ALTER verified, loader path propagated, Pest/Pint/Rector passed. PHPCS reports forbidden exit() in CI provisioning wrapper.
- Replace exit with exception on nonzero shell status, ordinary return on success; fail closed without suppressions. Provisioning succeeded on inspected job; entire matrix evidence remains pending. PHPStan class and method complexity findings separately tracked in AS-06b.
- EXEC-03: exact-head rerun pending.

## AS-06b — Storage-clause compiler cohesion

- Prior PHPStan: compile() complexity 15, compileChange() 14, class complexity 95 (limits 12/80); Psalm passed. Move native binary/collation SQL and related invariants into one internal DDL-only storage compiler. Existing grammar and public API remain unchanged. No extra DML allocations, analyzer suppressions or test changes.
- STRUCT/CORE/PERF/EXEC-03: exact-head analyzer evidence pending. Retain regression matrix and native write tests.

## AS-05b — Native indexed collation qualification

- Real five-engine integration test uses explicitly selected native case-sensitive collation, verifies distinct case variants coexist under a unique index, each equality lookup matches exactly one row, and identical duplicate writes fail. Does not assert padding or byte-exact behavior from collation naming.
- Normalize accidental extra whitespace from AS-06b extraction before hosted QA. No SQL or detector changes. Native equality, Unicode and padding differences remain explicit follow-up targets.
- DATA/COMPAT/EXEC-03: tests committed; exact-head evidence pending.

## AS-06c — Existing native binary binding qualification

- Source audit found existing resource-to-PDO LOB binding including SQL Server binary encoding, resource-aware statement-cache bypass. Reuse before adding any wrapper or hot-path branching.
- Five-engine real integration test covers indexed binary equality, case distinction, trailing space, trailing NUL, arbitrary non-UTF8 octets, duplicate rejection, fresh stream ownership and closure. Does not assume SQL Server binary padding behavior or driver coercions are identical; any native mismatch must be addressed explicitly. Length overflow, round-trip bytes, FK equality, resource cache/retry semantics and binary convenience API remain pending.
- Docs describe the existing stream boundary; no new runtime API or query path change. DATA/COMPAT/PERF/EXEC-03: hosted evidence pending.

## AS-07a — Writer-authoritative schema metadata

- Route SchemaManager's single-result catalog queries through internal Connection::selectSchemaRows, using the writer even with sticky disabled or replicas available, explicit associative fetch, normal security/event/budget pipeline, consume and close cursor before post-execution observers. Reject pretend-mode inspection rather than invent catalog truth. Reads retain read accounting; writer-selected recovery is conservative (no default reconnect retry) and cannot switch to a reader.
- Use bound table-valued SQLite pragma_table_info rather than generic multi-result PRAGMA execution. Native namespace/visibility, catalog descriptors, cross-catalog errors and structural comparison remain pending. No swallowing nextRowset errors in the new single-result path.
- Regression uses physically distinct SQLite in-memory writer/reader, non-associative configured fetch mode and sticky disabled. Assert real writer schema visible, reader unaffected, no sticky-write mutation. Normal DML gets one routing boolean; benchmark before release.
- CORE/SEC/DATA/PERF/EXEC-03: committed, hosted verification pending.

## AS-07b — Mandatory QA and analysis remediation

- Incoming head `b908d9aa51dfa3ed06c19e4b8f2798d4dacb3c40`, [Security & Standards 49090154113](https://github.com/infocyph/DBLayer/actions/runs/49090154113): three analysis and six QA jobs failed; benchmarks, clean install and documentation passed. Inspected PHP 8.6 stable: PHPStan passed, Psalm reported two MissingThrowsDocblock diagnostics in binary test stream helper; Pest 1438 passed, one failed (SQL Server VARBINARY trailing-zero equality), Pint one blank-line-before-try issue; Rector passed.
- Declare RuntimeException on test stream helper and normalize spacing in schema metadata reader. No suppressions or skipped tests. SQL Server observed equality mismatch is a separate storage contract finding (AS-06d), not a style issue.
- EXEC-03: exact-head verification pending.

## AS-06d — Length-qualified exact binary keys

- Native SQL Server integration observed a duplicate-key error for 0x41 versus 0x4100 on ordinary VARBINARY. Do not promise byte-exact variable-length keys from storage type alone. Preserve a SQL Server regression for native padding behavior.
- Introduce structured CheckPredicate::byteLengthEquals(binaryColumn, lengthColumn), compiling to octet_length, length (SQLite BLOB), DATALENGTH. Both referenced columns validated. Compose non-null bounded binary and length columns with native CHECK and composite unique key; use both columns in equality lookups. No extra query-path branching or artificial client-side hashing.
- Five-engine compiler and integration tests cover byte variants, duplicate and invalid length rejection, SQL Server native padding regression. Docs explain non-null invariant, native semantics and key usage. Round-trip data and FK coverage still pending; hosted proof required.
- DATA/SEC/COMPAT/EXEC-03: committed, verification pending.

## AS-07c — Initial native column descriptors

- Add SchemaManager::inspectColumns with an internal native catalog reader, no metadata on normal DML. Five engines return actual table/namespace, ordered column names and native ordinals, type spelling, declared NOT NULL flag and native default representation. Absent or invisible ordinary tables fail rather than return a valid empty schema. Values validated at catalog boundary; no fallback to replica.
- PostgreSQL resolves to_regclass, SQL Server OBJECT_ID; SQLite explicitly defaults to main and allows attached/temp namespace, table_xinfo includes generated columns. MySQL family uses current database for unqualified tables. Native type details, identity/generated flags, collation, constraints, privilege completeness and semantic comparison remain outstanding. SQLite declared not-null differs from implicit PK semantics; do not claim full nullability.
- Five-engine native integration fixture checks order, native identity, null flags, default and missing-table failure. Docs expose narrow column-inspection contract, not readiness certificate.
- CORE/TYPE/DATA/SEC/EXEC-03: committed; exact-head hosted verification pending.

## AS-06e — Stored binary octets and overflow qualification

- Add a five-engine real database regression to verify exact stored non-UTF8, NUL and trailing-space octets through each server's native hexadecimal representation, and rejection of a one-byte oversized value with the length discriminator. Assert no extra persisted row.
- This validates storage, not PDO fetch-stream normalization. Native length truncation without the discriminator and composite FK equality remain pending. No new runtime code or skips.
- DATA/EXEC-03: tests committed; hosted evidence pending.

## AS-07d — Mandatory catalog QA remediation

- Incoming head `21a6e97798d49defdf85f0682777d642008feeda`: [Security & Standards 49090963512](https://github.com/infocyph/DBLayer/actions/runs/49090963512) six QA and three analysis jobs failed; documentation, clean install and three benchmarks passed. Inspected PHP 8.6 stable QA: Pest, PHPCS, Deptrac and Rector passed; Pint flagged SchemaColumnCatalog ordering/braces. PHPStan passed; Psalm reported redundant string assertion on binary round-trip test.
- Retain a single PHPUnit string assertion before hexadecimal normalization, sort catalog methods, normalize multiline SQL arrays and remove unused empty constructor. No detector changes or assertion weakening. Native column inspection, length-qualified key and stored octet tests passed in inspected job; exact-head mandatory qualification pending.

## AS-06f — Composite binary FK qualification

- Five-engine native integration regression uses bounded binary plus checked byte length as a composite primary/foreign key. Both A and A followed by NUL exist independently; orphan differing only by trailing NUL must fail, and native DELETE CASCADE removes only the exact parent/child pair.
- Reuse native LOB resource bindings with explicit ownership; SQLite test enables FK enforcement on the actual handle as prior FK fixtures do. Connection policy remains AS-09. No runtime API changes or skips.
- Prior head 21a6e97 inspected PHP 8.6 stable Pest passed length-qualified uniqueness and overflow/round-trip coverage. This new FK evidence remains pending (DATA/EXEC-03).

## AS-07e — Native collation, identity and generated metadata

- Extend native ordered column descriptors with collation, native identity/auto-increment, generated flag and generation expression. PostgreSQL differentiates native identity from sequence defaults, and separates generation expression from default. SQL Server reads computed-column metadata; MySQL family reads generation_expression and extra. SQLite reports generated flag from table_xinfo and explicitly unknown collation, identity and expression (null).
- Strictly validate catalog field presence and native value shapes; null is unavailable/not applicable, not a proof of absence. No per-query work. Existing five-driver integration fixture checks ordinary character collation, nongenerated state and identity semantics; generated-column-specific and type length/precision tests still pending.
- TYPE/DATA/CORE/EXEC-03: committed, hosted evidence pending.

## AS-07f — Native length and precision metadata

- Extend column descriptors with character maximum length, character octet length, numeric precision and numeric scale from native information_schema metadata (MySQL/MariaDB directly, PostgreSQL/SQL Server left joins to already-resolved physical object). No fabricated precision, units, or normalization: SQL Server MAX may return -1, SQLite reports null, invisible attributes may remain null. Preserve native type spelling and reject malformed catalog numbers.
- Extend five-driver test fixture with VARCHAR(32) and DECIMAL(12,2) metadata assertions. Native identity, generated-expression and catalog completeness qualification remain pending; no use in hot query path. CORE/TYPE/DATA/EXEC-03: committed; hosted verification pending.

## AS-07g — SQLite namespace resolution

- Replace explicit main default in new column inspection with native temp/main/attachment search order, sharing the resolved object query with hasTable. Resolve first, then check kind so a shadowing view does not silently select a different physical table. Explicit namespaces remain supported, table listing/reset scope is unchanged.
- Add native SQLite test covering attached-only, main shadowing, temp shadowing, explicit qualification and view rejection. Column inspection remains ordinary-table only; hasTable continues accepting virtual/shadow tables as previously exposed by sqlite_master. No normal query overhead.
- CORE/DATA/COMPAT/EXEC-03: committed; hosted evidence pending. PostgreSQL/SQL Server legacy existence helpers and SQLite catalog attributes not exposed by pragmas remain open.

## AS-07h — Native catalog SQL and style remediation

- Incoming head `bee8b290f3a6f5f3bb7de0fca97bfaeac91b8d26`, [Security & Standards 49091799747](https://github.com/infocyph/DBLayer/actions/runs/49091799747): three analysis and benchmark jobs, clean install and documentation passed; six QA jobs failed. Inspected PHP 8.4/8.6 stable logs: 1460 passed, one failed (MySQL reserved GENERATED alias), one Pint blank_line_before_statement in SQLiteSchemaDialect. Other QA gates passed in inspected jobs.
- Use generated_flag consistently as internal SQL alias, preserving public generated descriptor key. Correct spacing; no test weakening or suppression. Exact-head hosted proof pending (EXEC-03/FLOW-02).
- Previous composite binary FK and SQLite namespace regressions passed in inspected jobs; no whole-batch certification yet.

## AS-07i — Native physical index member inspection

- Add writer-only inspectIndexColumns(table): resolved ordinary table identity, ordered native members, column/ordinal, unique/primary, included/partial, usable-state and prefix metadata. PostgreSQL uses pg_index and ordinality; SQL Server sys.indexes/index_columns; MySQL family statistics; SQLite index_list/index_xinfo. Unknown values remain explicit, expression members have nullable column identity. No per-query cost.
- CORE-01/STRUCT/TYPE/DATA: separate native index catalog from column catalog, no reuse of specialized claim queries with different semantics, no speculative provider layer. Initial five-engine composite unique/primary fixture asserts member order and flags; missing table rejects. Native direction, expression/predicate, collation, logical rowid PK and privilege/snapshot completeness remain open. Reads are not an atomic snapshot and require DDL exclusion when used for readiness. Hosted verification pending (EXEC-03).

## AS-07j — Logical primary key inspection

- Add inspectPrimaryKeyColumns(table) in declared key order. SQLite reads table_xinfo.pk rather than fabricating a physical index for INTEGER PRIMARY KEY. Other engines use native primary index members; SQL Server key_ordinal takes precedence over index_column_id for key ordering.
- Extend composite key matrix; SQLite dedicated rowid/no-primary fixture. Empty result is no visible primary key, not privilege or concurrent-DDL completeness proof. Constraint names and enforcement still separately tracked. CORE/TYPE/DATA/EXEC-03: committed, hosted verification pending.

## AS-07k — Native foreign key member inspection

- Add inspectForeignKeyColumns(table): ordered local/referenced column pairs, native grouping identity, names where visible, namespace, actions and observable enabled/validated state across five dialects. SQLite names/implicit target columns unknown; SQL Server disabled/trust state and PostgreSQL convalidated exposed, session enforcement not inferred. No normal query path impact.
- Extend existing five-engine composite FK integration fixture to assert native metadata order/actions and empty parent FK list before actual insert/cascade tests. Full catalog completeness, effective enforcement, MATCH/deferrability, named SQLite constraint parsing and comparison still pending. CORE/TYPE/DATA/EXEC-03: committed, hosted verification pending.

## AS-07l — Native CHECK definition inspection

- Add inspectChecks(table) for MySQL, MariaDB, PostgreSQL and SQL Server: native expression text, name, catalog-enabled and validation/trust flags where exposed. MySQL uses enforced, SQL Server disabled/trust, PostgreSQL convalidated, MariaDB flags unknown. No claim of effective session enforcement or semantic expression equivalence.
- Verified SQLite 3.55 upstream pragma registry (tool/mkpragmatab.tcl) has no CHECK-definition pragma. Explicitly reject unavailable inspection, preserve existing native write enforcement tests, and track structural SQLite table SQL parsing rather than guess from regex or report false empty checks.
- Existing native CHECK integration fixture asserts catalog state on supported engines, explicit unsupported inspection on SQLite, and still tests writes on all five. CORE/TYPE/DATA/EXEC-03: committed; hosted verification pending.

## AS-07m — Catalog result alias portability

- Incoming head `d098cbb4440a1445d31569be4ba89381283ff679`: [Security & Standards 49092642656](https://github.com/infocyph/DBLayer/actions/runs/49092642656) all three analysis and benchmark jobs passed, clean installation and documentation passed. Six QA jobs failed; inspected PHP 8.6 stable reports 1464 passing, three failing tests (index member, CHECK definition, FK constraint_name metadata). All other QA gates passed.
- Native MySQL-family information_schema fields may retain uppercase server metadata names when selected without aliases. Explicitly alias all projected fields to the reader contract, as the passing column catalog does. Preserve strict normalization, no fallback to guessed keys or skipped tests. Root-cause hypothesis requires hosted verification.
- FLOW-02/TYPE/DATA/EXEC-03: committed, exact-head evidence pending.

## AS-09a — Native writer session integrity inspection

- CORE-01/TYPE/DATA: expose current writer session controls separately from per-constraint catalog flags. MySQL/MariaDB foreign_key_checks and unique_checks, MariaDB check_constraint_checks, SQLite FK and ignore_check_constraints, PostgreSQL origin-trigger mode. SQL Server has no comparable global switch in this reader; nulls explicitly unknown, not enforcement true. No runtime query path changes or writes.
- Five-engine fixture verifies available flags and toggles/restores SQLite and MySQL-family controls, preserving original SQLite state. No privilege escalation or change to existing constraint policy. Current state is a leased-session observation, not a catalog or trust certificate. Hosted verification pending (EXEC-03).
- AS-09 connection initialization and pooled session ownership remain open.

## AS-09b — SQLite physical handle integrity initialization

- CORE-01/DATA/SEC: new SQLite PDO handles enable foreign_keys and disable ignore_check_constraints, then verify actual session state before publication; failure throws native PDOException through normal connection error boundary. Existing protected engine initialization hook is introduced in base createPdo; no per-query cost and no changes to network driver behavior. Applies to all SQLite handle creation, including reconnect/read handles.
- Intentional compatibility decision: secure defaults replace reliance on SQLite disabled FK behavior. Existing rows are not retroactively verified; deliberate session changes still possible and pooled reuse sanitation remains open. Document change. Test initial orphan rejection and reconnect restoration. No legacy version branch, skip or suppression. Hosted evidence pending (EXEC-03).

## AS-09c — SQLite pooled session integrity restoration

- Reuse SQLite native enforcement restoration at the pool sanitation boundary, for already-open writer and reader handles, without opening new connections. Existing active transaction/cursor ownership checks run before sanitation. Any restore or verification failure uses the existing discard path. No network driver reset change and no per-query overhead.
- Native pooled-wrapper regression disables both controls in one lease, verifies same physical PDO reused and both FK and CHECK reject writes in the next lease; schema retained, no hidden reconnection. Existing invalid rows not retroactively validated; pool cannot revoke raw PDO references held by borrowers. CORE/SEC/OPS/DATA/EXEC-03: committed, hosted proof pending.

## AS-07n — Align native existence queries with table identity

- Resolve PostgreSQL via to_regclass and ordinary/partitioned relation kind, SQL Server via OBJECT_ID with native quoted identity and U type, SQLite via shared native resolution and table_xinfo (including generated columns), MySQL family via current DATABASE and BASE TABLE catalog rows. Reject qualified column names. View-only objects do not satisfy table/column readiness.
- Five-engine view exclusion fixture and SQLite shadowing column lookup assertions. Intentional behavior change for callers treating views as tables; MySQL temporary tables and SQL Server tempdb catalog limitations remain explicit. Listing/reset scope unchanged. No DML overhead.
- CORE/TYPE/COMPAT/DATA/EXEC-03: committed; hosted proof pending.

## AS-09d — Qualify default enforcement without fixture overrides

- Remove three explicit SQLite foreign_keys=ON fixture setup paths from the existing composite FK, binary FK and named FK removal tests so they now exercise default physical-handle initialization. Keep deliberate session toggle tests intact. Add direct writer/reader handle creation test, verifying both native enforcement flags without relying on SchemaManager or the connection wrapper.
- CORE/DATA/OPS/EXEC-03: tests and tracker committed, no assertion weakening. AS-09a–d remain pending exact-head hosted verification; network pool session restoration, SQLite deferred enforcement and existing invalid data qualification remain open.

## AS-09e — Mandatory SQLite driver QA remediation

- Incoming head `d7e3cdb9260c953235b1d9be993f8ad45a9aa4fd`, [Security & Standards 49093675230](https://github.com/infocyph/DBLayer/actions/runs/49093675230): three analysis and six QA jobs failed; three benchmarks, clean install and documentation passed. Inspected PHP 8.6 stable: Pest, PHPCS, Deptrac and Rector passed; Pint ordered_class_elements in SQLiteDriver; PHPStan passed, Psalm three MissingThrowsDocblock findings.
- Move public static restoreConstraintEnforcement before instance methods as PHPForge Pint requires; document PDOException propagation through the initialization boundary. No test or runtime behavior change. Prior catalog alias, namespace and SQLite enforcement regressions passed in inspected Pest job; exact-head verification pending (EXEC-03/FLOW-02).

## AS-10a — Bulk reset target identity and prefix safety

- Reject bulk reset on prefixed connections (including fresh()) before any catalog read or mutation; explicit migrations required for shared prefix ownership. Preserve authorized dedicated reset semantics. Precompile every target statement before preparatory DDL; bind SQLite main, PostgreSQL current_schema and MySQL-family configured database explicitly; SQL Server listing already qualified. Prevent temp shadowing from redirecting a listed main/current-schema target.
- Added SQLite prefixed and temp/attached isolation fixtures. This is an intentional safety compatibility change. Cross-scope dependencies, SQL Server FK preparation, session restoration and failure cache invalidation remain open, so shared-schema resets are not certified. CORE/SEC/DATA/EXEC-03: committed, hosted proof pending.

## AS-10b — Original session enforcement restoration

- Capture and verify original SQLite/MySQL-family FK switch on physical writer; reject active transactions before preparation (SQLite cannot change FK enforcement inside a transaction). Move preparation into cleanup boundary, verify disable, restore exact original setting directly on pinned native handle on success/failure. Verify writer identity around DDL; no silent reset to ON or cleanup on another session. Direct PDO cleanup is limited to known constant session controls, so request observers cannot prevent restoration.
- Regression covers original enabled and disabled settings and active transaction rejection. Native session-loss during a custom write retry is detected after the statement but not prevented by this batch; custom destructive retry policy and cross-scope FK preparation remain open. Cleanup error preserves primary exception via existing contract. CORE/DATA/SEC/OPS/EXEC-03: committed; hosted evidence pending.

## AS-10c — Invalidate caches after attempted partial DDL

- Common DDL execution boundary invalidates affected table tags on success or failure (CREATE/ALTER/DROP/rename/reset); compile before entering boundary. Bulk reset includes physical qualified and legacy table-name tags and covers preparatory DDL failures and restoration failures. Preserve primary error if cache cleanup also fails through MigrationException::cleanupAlsoFailed. Managed transaction cache publication retains existing after-commit ownership.
- Native SQLite regression caches SELECT *, executes successful ADD nullable column followed by duplicate-column error, proves the first column survives and cached rows are refreshed. No new hot DML work; invalidation may conservatively evict on failed first statement. Cross-scope cascade cache effects and externally owned native transaction behavior remain open.
- DATA/CORE/FLOW-02/EXEC-03: committed, hosted verification pending.

## AS-10d — PostgreSQL scoped group reset without CASCADE

- Compile all selected PostgreSQL tables into a single native DROP TABLE IF EXISTS ... RESTRICT group. Native internal dependencies between targets are permitted, external FK/view dependencies cause rejection rather than being removed by CASCADE. Preserve existing public single-drop compiler and dialect suffix API; bulk reset no longer uses the broad suffix.
- PostgreSQL real integration fixture creates an isolated schema with internal FK plus a referencing table in another schema: reset rejects and retains every table, then succeeds when the external dependency is removed. No global catalog changes or per-query overhead.
- Other-engine external FK protection and SQL Server preparation still open. CORE/SEC/DATA/EXEC-03: committed; hosted evidence pending.

## AS-10e — Native reset dependency preflight

- Baseline `17dd404d10a53448a7293c560aff2251502afcb2`: [Security & Standards 49094981918](https://github.com/infocyph/DBLayer/actions/runs/49094981918) and [Documentation 49094981624](https://github.com/infocyph/DBLayer/actions/runs/49094981624) both passed; all six QA, three analysis, three benchmarks, prepare and clean install succeeded. Previous findings resolved at exact head; optional workflows deferred.
- CORE/SEC/DATA: inspect visible MySQL-family incoming FKs referencing configured database, reject any incoming dependency from outside exact selected tables; SQL Server native FK catalog plans only constraints owned by selected tables, rejects incoming external dependency before any mutation. Manager no longer invokes global SQL Server preparation. Preserve session restoration and original authorization. No normal DML changes.
- Native three-engine fixture uses subset of actual catalog tables (never drops unrelated shared CI tables), verifies rejection, scoped preparation and preservation of FK. Catalog privilege completeness, case-sensitive physical identity and concurrent DDL exclusion remain requirements; no guarantee of invisible dependencies. Hosted verification pending (EXEC-03).

## AS-11a — Authoritative migration ledger reads

- CORE/DATA/TYPE: migration ledger all() and nextBatch() use the already established writer-only associative SELECT boundary rather than ordinary reader-routed query builder execution. Keep structured compiler SQL and bind values; no per-DML overhead. Invalid aggregate result fails explicitly.
- Native SQLite fixture uses physically distinct reader/writer with sticky disabled and numeric caller fetch mode: apply/status/idempotent run/rollback must work against the writer and preserve caller fetch mode. Durable nontransactional progress markers and recovery remain open. Hosted evidence pending (EXEC-03).

## AS-11b — Full rollback manifest preflight

- CORE/DATA/FLOW-02: resolve the entire selected rollback manifest before invoking any down() callback. Previously a missing older migration could be discovered only after newer migrations had already been reverted. Preserve reverse order, selected-batch semantics and existing lease checkpoints. No normal DML changes.
- SQLite regression intentionally omits an older applied migration while retaining a newer one; reset rejects without reverting either or modifying applied state. Durable interruption and recovery still pending. Hosted verification pending (EXEC-03).

## AS-11c — Durable nontransactional apply marker

- CORE/DATA/OPS: write a negative intended batch in the existing signed ledger before nontransactional up(); conditional update to positive batch only after callback and lease checkpoint. No schema migration or additional table, positive legacy records unchanged. Any nonpositive entry blocks normal applied-ledger reads, status/run/pretend/rollback; interrupted() exposes exact marker for diagnosis. Reject active native/managed transaction on nontransactional mutation and before finalization. No automatic replay or inferred success.
- Updated native MySQL partial-DDL fixture proves persisted table plus uncertain marker across runner reconstruction and blocked status/replay/rollback. Explicit operator resolution, down() interruption tracking, and native autocommit-off/session change detection remain open. Authorized fresh remains destructive escape hatch.
- This intentionally changes the failure-status contract: an uncertain ledger is not equivalent to pending. Exact-head evidence pending (EXEC-03).

## AS-11d — Explicit interrupted apply resolution

- CORE/SEC/DATA/OPS: require explicit authorization, registered nontransactional migration, existing exact negative ledger marker and ownership checkpoint. Operator confirms completed state (promote original batch), or restored pre-migration state (conditionally remove marker for later normal run). No migration callbacks or inferred schema success in the recovery API. Missing/changed markers reject; no destructive schema operation.
- Extend MySQL interrupted fixture with both recovery decisions, unauthorized rejection, repeated-resolution rejection, subsequent run behavior and rollback. Operator verification is mandatory; down() interruption tracking, autocommit-off protection and concurrent external mutation remain open. Hosted evidence pending (EXEC-03).

## AS-11e — Mandatory recovery analysis remediation

- Incoming head `31a7dfb83652f0ce6e5aba26f3e8907a56046344`: [Security & Standards 49095894475](https://github.com/infocyph/DBLayer/actions/runs/49095894475) three analysis jobs failed, all benchmarks, clean install and documentation passed; QA still running at inspection. PHP 8.6 analysis: two PHPStan findings (recovery complexity, always-true test condition), four Psalm internal-boundary diagnostics in reset dependency fixture.
- Move marker lookup to repository, keep authorization/ownership at runner. Use separate failing and successful migration instances with same ID in recovery fixture. Move internal dependency integration test into Infocyph project namespace without changing internal visibility or assertions. No suppression or detector changes. FLOW-02/STRUCT/EXEC-03: exact-head verification pending.

## AS-11f — Native autocommit boundary

- CORE/DATA/OPS: for nontransactional DDL (MySQL/MariaDB), verify native session autocommit on authoritative writer in addition to managed/native transaction absence, before ownership operations, before marker insertion, and before apply finalization. No hidden SET or commit. Fail closed on missing/unexpected catalog state.
- Native two-engine integration turns autocommit off, proves run rejects before ledger/table creation, restores session. Existing callbacks must preserve session and physical writer; callback changes between checks and custom retries remain open. FLOW-02/EXEC-03: hosted evidence pending.

## AS-11g — Durable nontransactional rollback markers

- CORE/DATA/OPS: keep signed INTEGER ledger and existing positive batch / negative apply encoding for batches <= 1073741823; reserve disjoint lower negative range for rollback. Marker encode rejects larger batches before callback; invalid nonpositive rows remain blocked. Expose direction and intended batch in interrupted() without changing normal status shape. Mark before down(), conditionally delete on success, preserve original applied timestamp when reverting marker. Recovery authorization and lease semantics mirror apply, reject cross-direction decisions.
- Native MySQL/MariaDB integration verifies failure after DROP, durable marker, wrong-direction and unauthorized recovery rejection, completed or restored applied state, and subsequent normal run/rollback. No automatic callback replay. Existing positive legacy rows remain readable. Concurrent external mutation and custom retry/session replacement still open; exact-head hosted verification pending (EXEC-03).

## AS-10f — Pinned destructive statement execution

- CORE/DATA-03/SEC: reset preparation and drops use one explicit pinned physical writer, verify identity immediately before native execution (after pre-query events), and translate native PDO failure before the shared retry catch can replay it. Retain security, query budgets, event and accounting pipeline; no added branch to normal query hot path. Cleanup still restores original physical writer.
- Native SQLite pre-execution observer reconnects and creates same-named replacement table; reset must reject before drop, preserving both original and replacement tables. Custom retry failure path is source-reviewed, dedicated retry-failure regression remains pending. Migration callback arbitrary DML retries are separate.
- Exact-head hosted evidence pending (EXEC-03); old run 49095894475 QA jobs were cancelled by concurrency, not passed.

## AS-11h — Exact-head mandatory quality remediation

- Incoming head `5df68c2d0bfe598e7e1941b8b2696ff75fe01a3d`: [Security & Standards 49096556850](https://github.com/infocyph/DBLayer/actions/runs/49096556850) six QA and three analysis failed; three benchmarks, clean install, documentation passed. PHP 8.6 stable: 1499 Pest tests passed, one failed (new integration file absent from examples parity map); PHPStan class complexity 88/80 in Connection, Psalm passed; Pint one affected class (SchemaResetDependencies). PHPCS, Deptrac, Rector passed.
- CORE/STRUCT/FLOW-02: move schema-only writer catalog and pinned reset methods into cohesive ConnectionSchemaOperations concern, preserve actual execution path and public signatures. Map new integration file to existing schema example, sort dependency methods and mark stateless class readonly per style. No suppression, scope change or weakened assertion. Exact-head hosted verification pending (EXEC-03).

## AS-08a — Explicit native column drift diagnostics

- CORE/TYPE/DATA/STRUCT: compare requested native column attributes with strict scalar typing and deterministic ordering. Missing columns and unknown catalog values are explicit differences, invalid expectation fields or absent metadata reject. No implicit migration, cross-engine type coercion, SQL expression equivalence or extra-column assertion. Only requested attributes are certified; null expected values are deliberately not accepted because native null may be unavailable.
- Five-engine integration covers match, mismatch, missing, unknown SQLite length, invalid expectation and absent table. Schema-only work, no normal query overhead. Ordered keys, FK/CHECK comparison and completeness remain open. Hosted evidence pending (EXEC-03).

## AS-08b — Ordered logical primary key comparison

- Compare complete logical primary key order, including explicit no-key expectation; reject duplicate and qualified expected names. Reuse native primary catalog rather than reconstructing keys from SQL. Return deterministic expected/actual column lists for drift. Definition comparison only; no proof of effective enforcement or catalog privilege completeness.
- Extend five-engine composite fixture with reversed-order mismatch and invalid duplicate expectation, SQLite rowid/no-key regression. CORE/TYPE/DATA/EXEC-03: committed; hosted proof pending.

## AS-08c — Named simple index comparison

- Compare explicit named index, ordered key columns, uniqueness and observable partial/included/prefix flags; optionally require known usable state. Missing index or unknown requested usability is not a match. Definition subset only; native direction, collation, expression equivalence and NULL uniqueness behavior remain unqualified. Keep comparison in migration/readiness path, no normal DML changes.
- Extend existing five-engine fixture with matching/reversed order, uniqueness mismatch, missing index and requested unknown usability. Normalize SchemaManager public method order. CORE/TYPE/DATA/EXEC-03: committed, hosted verification pending.

## AS-08d — Mandatory ordered-key contract remediation

- Incoming head `bf6f5275a8ef757eff3e02d84feb40d6edb80b3f`: [Security & Standards 49097401987](https://github.com/infocyph/DBLayer/actions/runs/49097401987) six QA and three analysis failed; three benchmarks, clean install and documentation passed. Inspected PHP 8.6 stable QA: Pest, Pint, PHPCS and Deptrac passed, Rector flagged array_is_list() as redundant given list PHPDoc. PHPStan and Psalm reported the same contradiction.
- TYPE/FLOW-02: broaden expectation input PHPDoc to the actual array boundary, narrow it using explicit assertion annotations after existing runtime validation. Preserve rejection of non-list arrays rather than deleting validation to satisfy detectors. Add associative-key rejection regression; no suppressions or detector changes.
- EXEC-03: committed corrections, exact-head hosted verification pending.

## AS-08e — Ordered native foreign key comparison

- CORE/TYPE/DATA: compare unambiguous foreign key group selected by ordered local columns; check exact referenced namespace/table/ordered columns and native actions, optional name/enabled/validated. Missing group or unknown requested state differs; ambiguous groups reject. No guessed SQLite names, implicit referenced column mapping or effective session enforcement. Reuse ordered identifier validation.
- Extend five-engine composite FK fixture with exact match, reversed target order, action mismatch, absent group and unknown validation. No query hot-path overhead. Deferrability/MATCH and constraint-name resolution remain open. Hosted evidence pending (EXEC-03).

## AS-08f — Explicit native CHECK definition comparison

- CORE/TYPE/DATA: compare named native CHECK expression text and optional enabled/validated flags. Missing/unknown state is a difference; ambiguous names and empty expression reject. Never execute expectation text or claim semantic equivalence. SQLite catalog remains explicitly unsupported in this batch. No DML overhead.
- Extend native CHECK fixture to compare exact expression, changed expression, absent name and unavailable enabled state. Existing invalid-write assertions retained. Semantic expression normalization and SQLite extraction remain open; hosted evidence pending (EXEC-03).

## AS-07o — SQLite implicit FK target resolution

- CORE/TYPE/DATA: resolve implicit referenced columns against the native target primary key in the same SQLite namespace, requiring matching key arity and native ordinal. Missing targets or incompatible key counts preserve null; explicitly referenced column names are unaffected. Do not infer names or enforcement from this resolution.
- Native fixture covers implicit composite target, mismatched arity, missing target and structural comparison. No ordinary DML overhead. SQLite CHECK-definition extraction and named FK metadata remain open. Hosted evidence pending (EXEC-03).

## AS-07p — SQLite stored-DDL lexical boundaries

- Incoming head `fb3b58448199040c0b8c0852709107737163fa32`: all six QA jobs, all three analysis, three benchmark, clean install, preparation and documentation jobs passed in runs 49098632270/49098632083. Full job evidence captured before edits.
- Maintainer approved SQLite-specific lexical scanner, no general SQL parser/dependency/FFI. Consulted upstream SQLite 3.55 parse.y and build.c: CHECK is not a fallback identifier keyword; column/table CHECK grammar uses parenthesized expressions; quoted names and comments must be respected. Native constraint-name parser state can persist within a column; distinguish explicit syntactic declaration from native diagnostic name, do not use this extractor for destructive name targeting without separate qualification.
- CORE/TYPE/STRUCT/PERF: streaming anchored token recognition, byte offsets, doubled quote handling, bracket/backtick identifiers, SQLite line/block comments, non-ASCII bare identifiers, fail closed for incomplete quotes/comments/NUL. No global SQL inspector reuse (different dialect semantics), no DML overhead. Unit fixtures cover lexical offsets and adversarial invalid input.
- AS-07q extraction, AS-07r writer integration, AS-07s named FK/constraint metadata, AS-07t collation/generated/identity, AS-07u lifecycle/adversarial qualification remain tracked. EXEC-03: committed, hosted verification pending.

## AS-07q — Explicit SQLite CHECK extraction

- CORE/TYPE/STRUCT/PERF: consume lexer stream at table-body depth only; balanced groups skip default/generated/type expressions and preserve exact inner CHECK text. Decode explicit quoted constraint names; unnamed names remain null and duplicates preserved. Recognize native ordinary CREATE TABLE header and STRICT/WITHOUT ROWID suffixes; malformed or unsupported boundaries throw. Do not parse expression semantics or infer native diagnostic names.
- Tests cover nested expressions, CASE, quotes/comments, false positives in default/identifier/generated clauses, duplicate and unnamed constraints, and unsupported/truncated definitions. No query path changes or new dependencies. Integration and live ALTER lifecycle remain AS-07r/u. EXEC-03: hosted verification pending.

## AS-07r — Writer-authoritative SQLite CHECK catalog integration

- CORE/DATA/TYPE/SEC: read resolved physical SQLite namespace sqlite_schema.sql via existing writer-only associative boundary, bound table name, validated dialect-wrapped namespace. Require exactly one readable ordinary table definition, never execute stored expression text. Return lexical declarations in source order, nullable names and unknown per-constraint flags. No inference of native diagnostic name or effective enforcement.
- Extend public CHECK descriptor shape to nullable name; existing four engine names unchanged. Comparison accepts exact native names (including quoted names with spaces/quotes, no NUL); duplicate names reject. Five-driver existing CHECK write/compare fixture now includes SQLite. Dedicated native namespace/temp/attached, quoted names and duplicate-name regressions. No DML overhead or additional dependency.
- AS-07s/t further named FK and column metadata, AS-07u live ALTER/adversarial qualification and destructive constraint-kind proof remain open. EXEC-03: committed, exact-head hosted evidence pending.

## AS-07u1 — Live CHECK declaration lifecycle qualification

- DATA/COMPAT/EXEC-03: extend existing five-driver native ADD/DROP CHECK lifecycle fixture to assert catalog absence before and after failed ADD, named definition after successful ADD, and absence after DROP. Separate SQLite fixture verifies native rewritten column/table rename, preserved unnamed declaration, named CHECK drop and actual remaining write enforcement. Existing assertions retained; no runtime changes or skipped tests.
- AS-07p–r implementation committed; AS-07s named FK/constraint extraction, AS-07t collation/generated/identity extraction, AS-07u remaining adversarial syntax and destructive kind proof still open. Hosted qualification pending at this revision.

## AS-07u2 — Mandatory SQLite scanner quality remediation

- Incoming head `20b0734e09d2edd6b724338e70d4ff3f96e2c571`: [Security & Standards 49099535643](https://github.com/infocyph/DBLayer/actions/runs/49099535643) six QA and three analysis jobs failed; three standard benchmarks, preparation, clean install and [Documentation 49099535459](https://github.com/infocyph/DBLayer/actions/runs/49099535459) passed. Inspected PHP 8.6 stable QA: Pest, syntax, PHPCS, Deptrac, Rector and other detectors passed; Pint one single_quote issue. PHPStan passed, Psalm reported 18 nullable/generator findings across SQLiteDdlLexer and SQLiteTableDefinitionScanner. Earlier intermediate runs cancelled, not passed.
- TYPE/FLOW-02/STRUCT: retain anchored streaming tokenization; remove nullable regex capture mode, identify ignored captures by presence, use explicit non-null token accessor and accurate generator send type; preserve native lexical behavior and fail closed at exhaustion. Correct catalog string style. Extend malformed/truncated input cases. No detector, workflow, dependencies or normal query behavior changes.
- EXEC-03: source corrections committed; exact-head hosted verification pending. AS-07s/t and remaining AS-07u remain open. No local test execution.

## AS-07s1 — Share writer-authoritative SQLite stored table boundary

- Incoming head `cb2a049682a17748ae332c6ca6ea54142cc05e49`: [Security & Standards 49100901542](https://github.com/infocyph/DBLayer/actions/runs/49100901542) and [Documentation 49100901248](https://github.com/infocyph/DBLayer/actions/runs/49100901248) passed. Six QA, three analysis, three standard benchmark, preparation and clean install jobs succeeded. AS-07u2 verified; security report and release jobs skipped by existing workflow conditions.
- CORE/STRUCT/DATA/SEC: extract the already qualified namespace-wrapped, parameterized, writer-only SQLite stored table lookup for reuse by FK and column metadata; preserve failure on absent/unreadable definitions and CHECK behavior. Existing native CHECK regressions retained. No hot-path work or new dependency.
- EXEC-03: exact-head hosted verification pending; named FK extraction/correlation and column metadata remain open.

## AS-07s2 — Lexical SQLite table entry boundaries

- CORE/TYPE/STRUCT: reuse existing header validation, token stream and identifier decoder for table entries; split only at depth zero and preserve nested tokens, quoted punctuation and ordering. Reject empty/unclosed entries, validate native table suffix. This is a schema-only prerequisite, not semantic FK or column interpretation.
- Unit regressions cover quoted identifiers, nested defaults with commas, composite constraints and malformed entries. Existing CHECK behavior unchanged. No dependencies or query-path changes. EXEC-03: hosted verification pending.

## AS-07s3 — Explicit SQLite foreign key declarations

- CORE/TYPE/STRUCT/DATA: scan lexical table entries for REFERENCES at top-level only; extract inline and table-level FK declarations, ordered local/explicit target columns and explicit names. Implicit targets remain an empty declaration list; do not infer inherited names, pragma IDs, actions or enforcement. Native pragma remains authoritative. Reject unsupported column-list shapes rather than guess.
- Unit regression includes composite, inline, unnamed, implicit references and quoted/default false positives. No catalog behavior change until correlation. EXEC-03: hosted verification pending.

## AS-07s4 — Correlate explicit SQLite foreign key names

- CORE/TYPE/DATA: retain native pragma order, IDs, actions and enforcement flags; correlate stored declarations by ASCII-insensitive local/target identity and explicit target column order. An implicit target is only a candidate; require a unique match in both directions, otherwise name remains null. Never use declaration position as native ID. No DML overhead, no action/deferrability inference, no destructive targeting guarantee.
- Extend existing native FK DROP lifecycle fixture with catalog names before and absence after DROP; add inline/table-level, reversed native ordering and ambiguous implicit/explicit target fixture. Update public docs. Existing FK comparison behavior retained. EXEC-03: committed, exact-head hosted verification pending.

## AS-08g — Strict CHECK expectation input boundary

- TYPE/CORE/FLOW-02: validate actual public array input before comparison, require a nonempty string expression, permit only boolean enabled/validated flags, reject unknown keys and malformed values with SchemaException. Preserve exact expression matching, nullable native metadata, existing name behavior and mismatch order. Broaden input PHPDoc to actual boundary, narrow via explicit validated assertions; no detector changes.
- Native SQLite public API regression covers missing, mistyped, blank, null and unknown expectations plus a valid comparison. No query-path changes. EXEC-03: committed, exact-head verification pending.

## AS-07s5 — Mandatory catalog QA remediation

- Incoming head `fa17f55302506c41a32224eed9d4e3b49e8b0bd0`: [Security & Standards 49102183204](https://github.com/infocyph/DBLayer/actions/runs/49102183204) failed six QA and three analysis jobs; three benchmarks, preparation, clean install and [Documentation 49102182927](https://github.com/infocyph/DBLayer/actions/runs/49102182927) passed. PHP 8.6 stable Pest, Pint, PHPCS, Deptrac, Rector and other detectors passed; Comment Policy flagged the singular imported Declaration alias. PHPStan reported one readEntries complexity finding (13/12); Psalm passed. Intermediate runs cancelled, not passed.
- FLOW-02/TYPE/STRUCT: flatten entry-scanning branches without changing delimiter/depth behavior; use explicit array-shape PHPDoc for the flagged declaration parameter. Preserve all tests, detector thresholds and scan scope. EXEC-03: exact-head hosted verification pending.

## AS-07t1 — SQLite explicit column collation metadata

- CORE/TYPE/DATA/STRUCT: enrich native pragma column rows from the resolved writer stored definition; recognize only top-level explicit column COLLATE, not nested expression or table/index clauses. Preserve declaration spelling, native row order and null for implicit default collation; no case/byte-equivalence inference. Reuse scanner and catalog boundary. No normal-query overhead.
- Native SQLite fixture covers quoted identifiers, explicit NOCASE/RTRIM, nested CHECK/generated collations, table UNIQUE collation, comparison and unknown defaults. Existing other-engine descriptors unchanged. EXEC-03: committed; exact-head verification pending.

## AS-07t2a — Preserve original SQLite table-entry offsets

- CORE/STRUCT/TYPE: expose existing lexical table entries with original token byte offsets for exact stored generated-expression extraction; keep existing token-string entry contract for FK callers. No expression reserialization, additional parser or DML cost.
- Regression verifies offsets against source bytes through nested punctuation, quoted literals and comments. Existing CHECK and FK contracts unchanged. EXEC-03: exact-head hosted verification pending.

## AS-07t2b — SQLite generated-column expression metadata

- CORE/TYPE/DATA/STRUCT: extract top-level AS parenthesized expression using original lexical offsets, retaining nested text/comments and trimming only outer whitespace. Publish only for native pragma-confirmed generated columns, leave unavailable metadata null. Read explicit collations and generation expressions in a shared stored-DDL pass. No expression equivalence or hot-query overhead.
- Native regression covers abbreviated and full generated-column syntax, virtual/stored columns, nested expressions, quoted delimiters, comments, default false positives and exact comparison. Public docs updated. EXEC-03: committed, exact-head verification pending.

## AS-07t3 — Native SQLite rowid identity inspection

- CORE/TYPE/DATA: classify native identity through ordinary rowid-table status, native INTEGER primary-key ordinal and absence of a separate PK index. Distinguish rowid aliases (including explicit AUTOINCREMENT) from INT, composite, column-level DESC and WITHOUT ROWID keys. Native identity is not a claim of the stronger AUTOINCREMENT policy; separate allocation metadata remains open. Reuse existing resolved table query and writer catalog; no normal-query overhead.
- Native regression exercises seven key shapes and explicit drift comparison; existing SQLite identity expectation intentionally changes from unknown to known. Other engines unchanged. Remove incidental duplicate blank line in declaration scanner. EXEC-03: exact-head hosted verification pending.

## AS-08h1 — Validate ordered key expectation element types

- Incoming `f1c8c791871dbe39fb041e026a50d7851d63105f`: [Documentation 49103234608](https://github.com/infocyph/DBLayer/actions/runs/49103234608) passed; [Security & Standards 49103234836](https://github.com/infocyph/DBLayer/actions/runs/49103234836) still running at inspection, PHP 8.4/8.5 analysis, all standard benchmarks and clean install passed. No green claim for incomplete matrix.
- TYPE/CORE: reject malformed key comparison lists and non-string elements before array_unique or identifier validation; retain ordered distinct column contract, schema exceptions and existing comparison results. Public PHPDoc reflects actual input boundary. Native regression covers numeric, null, nested, duplicate and associative inputs for PK/index plus valid controls. No hot-path changes. EXEC-03: exact-head verification pending.

## AS-08h2 — Validate public foreign-key comparison expectations

- TYPE/CORE/DATA: enforce required fields, reject unknown attributes and validate actual value types before reading expectation offsets; reuse ordered-key element validation, native action and identifier checks. Optional flags must be booleans, never null or integers. Preserve existing matching and mismatch order.
- Native SQLite public-boundary regression covers absent fields, non-array and malformed columns, mistyped table identity, null flag and unknown attribute, with a valid comparison control. No hot-path work or weakened gate. EXEC-03: committed; exact-head verification pending.

## AS-08i1 — Validate public column expectation containers

- TYPE/CORE: reject non-string column keys, non-array attribute containers and malformed expectation values with deliberate schema exceptions; preserve existing deterministic sorting, missing/unknown/mismatch diagnostics and valid attribute comparisons. Public input annotations reflect the runtime boundary and validate before narrowing.
- Native regression covers empty, scalar, null, numeric-key and mistyped expectations plus valid control. No normal DML changes. EXEC-03: exact-head hosted verification pending.

## AS-08i2 — Disambiguate named foreign-key drift expectations

- DATA/CORE: when multiple native FK groups share the requested ordered local columns, allow an explicit native name to select exactly one group, requiring every member to match that name. Missing or ambiguous names still fail closed. A single candidate retains previous mismatch behavior. No positional or unknown-name inference.
- Native regression uses distinct SQLite parent identities sharing one local column, verifies ambiguity without a name, a successful named comparison and rejection of a nonexistent name. Update docs. EXEC-03: committed, hosted verification pending.

## AS-07t4 — Distinguish SQLite AUTOINCREMENT allocation metadata

- CORE/TYPE/DATA/COMPAT: add nullable sqliteAutoincrement descriptor and comparison attribute, separate from nativeIdentity. SQLite 3.55 [native grammar](https://github.com/sqlite/sqlite/blob/version-3.55.0/src/parse.y) uses the reserved AUTOINCR token for inline and table-level primary keys and does not include it in identifier fallback. Detect the exact unquoted lexical keyword in stored table entries; publish true only for a native rowid-alias identity column. Other SQLite columns false, other engines null. No sequence-state or gapless-ID claim.
- Extend native identity fixture with table-level AUTOINCREMENT and quoted identifier/default false positives; verify drift mismatch versus ordinary identity. Update descriptor documentation. This is an additive public metadata field, not a DDL or query-path behavior change. EXEC-03: committed; hosted verification pending.

## AS-07u3a — SQLite explicit constraint-kind inventory

- Incoming head `8433600ded0e3e81cdb63ccb1bfb59f12ef7599f`: [Security & Standards 49103603871](https://github.com/infocyph/DBLayer/actions/runs/49103603871) and [Documentation 49103603673](https://github.com/infocyph/DBLayer/actions/runs/49103603673) passed; six QA, three analysis, three benchmarks, preparation and clean install succeeded. Existing conditional release and security report skipped. AS-07s/t and AS-08h/i implemented revisions qualified.
- CORE/DATA/STRUCT: inventory all explicit top-level CONSTRAINT declarations and kind tokens, preserving duplicates and unknown kinds. Quoted names decoded, expressions/default literals ignored. Native SQLite [alter.c](https://github.com/sqlite/sqlite/blob/version-3.55.0/src/alter.c) uses generic DROP CONSTRAINT by name; typed destructive guard must not rely solely on the requested kind catalog.
- Unit regression covers inline and table constraints, other kinds, duplicate case-folded names and literal false positives. No destructive execution behavior changed in this prerequisite. EXEC-03: exact-head verification pending.

## AS-07u3b — Fail-closed SQLite typed constraint proof

- CORE/DATA: require exactly one explicit ASCII-case-insensitive matching name across all kinds before a typed CHECK or FK drop; inline REFERENCES and table FOREIGN are FK kinds. Missing, ambiguous, mismatched and unsupported requests fail with SchemaException. Never treat unknown kind as safe. Unit tests cover cross-kind targeting, duplicate names across kinds, case-insensitive names, absent and unsupported targets.
- Proof is a pure stored-DDL prerequisite; runtime integration and concurrency/physical writer ownership still open. EXEC-03: hosted verification pending.

## AS-07u3c — Guard live SQLite constraint drops within the writer transaction

- CORE/DATA/SEC: retain the blueprint's typed command identity through execution (command suffix aligns with compiled ALTER statements). On SQLite only, run a guarded ALTER blueprint in a managed transaction/savepoint; resolve the actual ordinary table on the writer immediately before each generic DROP CONSTRAINT, require unique correct-kind declaration and check the same active native PDO before pinned execution. No replay of a native DDL failure. Roll back on failure; preserve primary/cleanup errors and existing cache invalidation. Unmanaged active native transactions reject; offline SQL preview remains compilation only.
- Native regression exercises wrong-kind, duplicate case-insensitive names, missing name, surviving catalogs, valid case-insensitive drop and transaction cleanup; existing positive lifecycle tests retained. Network-engine generic DROP safety remains open. EXEC-03: committed; exact-head verification pending.

## AS-07u3d — Qualify guarded mixed ALTER rollback and nested ownership

- DATA/COMPAT/EXEC-03: native fixtures assert whole guarded blueprint rollback after an earlier ADD COLUMN and successful CHECK drop when a later typed drop is invalid, including actual surviving write enforcement. Nested managed transaction fixture proves failure rolls back only the guarded savepoint, earlier outer DML survives, a successful guarded drop remains under outer rollback control, and no nesting level leaks.
- Tests only; existing positive and cross-kind cases retained. Exact-head hosted verification pending.

## AS-07u3e — Qualify SQLite namespace isolation and unmanaged transaction rejection

- DATA/SEC/EXEC-03: native regression uses temp/main/attached tables with same physical name and same explicit constraint name but different kinds. Unqualified drop must reject the shadowing wrong-kind declaration; qualified attached drop removes only the intended CHECK and preserves main/temp constraints. A separate unmanaged PDO transaction test verifies rejection without altering caller ownership or constraint state.
- Tests only; no broader session mutation or arbitrary SQL certification. Exact-head hosted verification pending; concurrent independent connection conflict qualification and network generic DROP safety remain open.

## AS-07u3f — Mandatory guarded ALTER style remediation

- Incoming head `5ca3e1ac869155ff5c9705a952ba558d8cf2175b`: [Security & Standards 49104658264](https://github.com/infocyph/DBLayer/actions/runs/49104658264) failed six QA jobs; all three analysis and benchmark jobs, preparation, clean installation and [Documentation 49104657911](https://github.com/infocyph/DBLayer/actions/runs/49104657911) passed. PHP 8.6 stable QA Pint reported one file with ordering/separation findings; other gates passed.
- STRUCT: order SQLiteConstraintDrop methods alphabetically within visibility/static groups per PHPForge Pint configuration, normalize separation. No behavioral or detector changes. EXEC-03: exact-head verification pending.

## AS-07u4a — Pinned schema catalog read boundary

- DATA/CORE: add optional physical PDO pin to writer-only schema catalog reads; verify wrapper identity before dispatch and selected handle within the operation. For pinned reads, convert native PDO failure before the retry boundary; unpinned catalog reads retain existing retry semantics. Keep raw SQL policy and associative fetch behavior. Extract result fetching without changing DML.
- Native regression covers correct writer and foreign PDO rejection. Normalize guarded ALTER EOF separation. Guard integration remains AS-07u4b. EXEC-03: exact-head hosted verification pending.

## AS-07u4b — Pin SQLite constraint proof to its transaction writer

- DATA/CORE: propagate the physical writer through resolved-object and stored-DDL catalog reads; assert active transaction and writer identity before reading and again before executing guarded ALTER statements. A failed pinned read cannot silently reconnect and supply proof from a replacement session. Ordinary inspection callers retain their previous semantics.
- Reuse existing native cross-kind, namespace, nested transaction and pinned read fixtures. Concurrent independent connection conflict qualification remains open. EXEC-03: committed, exact-head hosted verification pending.

## AS-07u4c — Qualify stale SQLite WAL schema proofs against concurrent DDL

- DATA/COMPAT/EXEC-03: deterministic independent PDO test in WAL mode: establish a managed reader snapshot of a named CHECK, replace the table on a second writer with an identically named FK, then attempt the guarded CHECK drop on the stale snapshot. Native write upgrade must fail, the savepoint must preserve the outer transaction, and after outer rollback the replacement FK must remain intact. No sleeps, race timing or unbounded retries.
- Tests only. This qualifies stale-snapshot rejection, not general multi-connection DDL coordination. Exact-head hosted verification pending.

## AS-07u4d — Guarded SQLite transaction finalization ownership

- CORE/DATA/FLOW-02: encompass begin and commit in guarded cleanup; capture original managed level, roll back only the single owned level on failure and only on the original active writer. Never roll back a caller level if begin/commit did not acquire or already released the owned level. Preserve primary and cleanup errors, no commit replay or false outcome certainty.
- Native rollback-journal independent reader fixture exercises blocked guarded ALTER/commit and verifies no owned transaction level or native transaction leaks, surviving CHECK after release. Native failure stage can vary; test asserts cleanup and state, not a fabricated exact driver error. EXEC-03: committed, hosted verification pending.

## AS-07u4e — Mandatory concurrent-fixture QA remediation

- Incoming head `f3cdcc2e9cf8fd636b0e221a0247040faa9df74d`: [Security & Standards 49105520619](https://github.com/infocyph/DBLayer/actions/runs/49105520619) all three analysis jobs failed; PHP 8.6 stable logs show three PHPStan nullable PDO statement findings and eight Psalm findings (unused/undefined cleanup variables and root-namespace access to internal methods). Inspected QA Pest passed, Pint reported blank_line_before_statement. Benchmarks and clean install passed; [Documentation 49105520142](https://github.com/infocyph/DBLayer/actions/runs/49105520142) passed.
- TYPE/STRUCT: check PDO query result and close cursor explicitly, remove redundant cleanup assignments, relocate pinned-read fixture into the library test namespace without changing internal API visibility, correct spacing. Retain both independent-connection scenarios and all assertions. EXEC-03: exact-head verification pending.

## AS-07u4f — Share guarded schema transaction ownership

- STRUCT/DATA: extract writer pin, managed transaction/savepoint acquisition and owned-level cleanup into SchemaWriterTransaction for reuse by PostgreSQL guarded DDL. SQLite retains the same proof/statement order and no-replay behavior; no normal transaction or DML changes. Existing cross-kind, concurrent and nested tests cover behavior. EXEC-03: exact-head verification pending.

## AS-07u5a — Preserve typed DROP command metadata across drivers

- STRUCT/TYPE: extract typed command-to-statement suffix mapping from SQLite-specific execution into SchemaConstraintDropTargets for reuse by network guarded operations. Preserve compilation order and existing SQLite behavior; no network execution behavior changed yet. Primary-key targets remain a separate follow-up because unnamed default-name resolution is dialect-specific. EXEC-03: committed; exact-head verification pending.

## AS-07u5b — Guard PostgreSQL CHECK/FK drops under native relation locks

- DATA/CORE/SEC: route PostgreSQL typed CHECK/FK drops through the shared pinned managed transaction/savepoint. Require fresh statement snapshots (READ COMMITTED or PostgreSQL's equivalent READ UNCOMMITTED), resolve ordinary relation and OID, acquire ACCESS EXCLUSIVE lock on the exact qualified table, confirm unchanged relation identity, query pg_constraint by native name and require requested kind before compiling the qualified drop. Fail closed on missing/ambiguous/wrong-kind or unsupported isolation. Preserve no-replay pinned execution; no normal query changes.
- Explicit primary-key drops, SQL Server/MariaDB generic constraint safety, independent network race qualification and live regression evidence remain open. EXEC-03: committed; exact-head verification pending.

## AS-07u5c — PostgreSQL native typed-drop regression and contract

- DATA/COMPAT/EXEC-03: native fixture tests CHECK/FK cross-kind rejection, catalog preservation and transaction-level cleanup; rejects a higher-isolation caller transaction without taking its ownership, then exercises successful mixed typed drops. Existing all-driver CHECK lifecycle retained. Document ACCESS EXCLUSIVE lock and fresh-snapshot requirement.
- Tests/docs only. Explicit primary-key targeting, MariaDB/SQL Server and independent PostgreSQL lock contention qualification remain open. Exact-head hosted verification pending.

## AS-07u5d1 — Mandatory scalar fixture analyzer remediation

- Incoming head `5e6cd01c152a87f91d4188e39e5fe7416d0035ce`: [Security & Standards 49106198745](https://github.com/infocyph/DBLayer/actions/runs/49106198745) all three analysis jobs failed; PHP 8.6 logs identify three mixed scalar casts (PHPStan) and one missing throws annotation (Psalm). Benchmarks, preparation, clean install and [Documentation 49106198604](https://github.com/infocyph/DBLayer/actions/runs/49106198604) passed. QA still running at inspection.
- TYPE: validate scalar native test output as string or integer before returning, declare thrown runtime exception; preserve all test assertions and cursor cleanup. No suppressions or detector changes. EXEC-03: exact-head verification pending.

## AS-07u5d2 — Guard PostgreSQL primary-key DROP targets

- CORE/DATA: extend typed target mapping for PostgreSQL primary-key drops, including the existing unnamed default constraint convention. Under the same locked resolved relation and fresh snapshot, require pg_constraint contype p. A supplied CHECK/FK/UNIQUE name or a default-name collision cannot remove a different constraint. Explicit names still supported; do not guess alternative actual primary names. SQLite unsupported primary ALTER behavior unchanged.
- Existing SQL preview semantics retained. Native regression and docs follow. EXEC-03: exact-head hosted verification pending.

## AS-07u5d3 — PostgreSQL primary-key destructive regression

- DATA/COMPAT/EXEC-03: exercise explicit wrong-kind primary-key drop, conventional default-name collision with a CHECK, preservation of native PK and CHECK metadata, and successful explicit actual primary-key drop. Document default-name behavior and no inference of alternate names. Existing positive lifecycle tests retained.
- Tests/docs only. Exact-head hosted verification pending.

## AS-07u5e1 — SQL Server typed constraint proof under native table lock

- CORE/DATA/SEC: route SQL Server CHECK/FK/primary-key generic drops through the same managed writer/savepoint boundary. Require READ COMMITTED, ordinary disk-based table, resolve native object identity, acquire TABLOCKX/HOLDLOCK on the qualified target, reconfirm object identity and verify native sys.objects kind C/F/PK before pinned qualified DROP. Retain original dialect default primary-name convention. [Microsoft locking guidance](https://learn.microsoft.com/en-us/sql/relational-databases/sql-server-transaction-locking-and-row-versioning-guide) describes table exclusive locks and schema modification incompatibility.
- No support claim for memory-optimized tables, alternate isolation, or concurrent qualification yet. Live tests and documentation follow. EXEC-03: committed, exact-head verification pending.

## AS-07u5e2 — SQL Server native typed-drop regression and dispatch

- DATA/STRUCT/EXEC-03: native SQL Server fixture exercises wrong-kind CHECK/FK/PK operations on an empty table, verifies all original constraints and transaction level survive, and then exercises successful mixed typed drops. Explicit guarded dispatch avoids using void-returning calls as match values. Document READ COMMITTED and disk-based table requirement, plus locking behavior.
- Independent competing-session lock qualification and MariaDB nontransactional DDL safety remain open. Exact-head hosted verification pending.

## AS-07u5g1 — Native network lock contention qualification

- DATA/EXEC-03: deterministic two-connection PostgreSQL/SQL Server fixture holds an uncommitted conflicting DML lock, sets the contender's native lock timeout to 250ms, and requires guarded CHECK drop to fail with the corresponding native lock timeout (55P03/1222). Verify original owner level, contender cleanup, surviving constraint and successful retry only after owner rollback. No sleeps or automatic replay. This is lock-contention evidence, not a general concurrent DDL proof.
- Tests only. Exact-head hosted verification pending; MariaDB implicit-commit/metadata-lock strategy remains open.

## AS-07u5g2 — Restore mandatory parity and Rector gates

- Incoming head `76545d4b9d657ea03a94ba167aac041dd6210c25`: [Security & Standards 49106764199](https://github.com/infocyph/DBLayer/actions/runs/49106764199) six QA failures, all three analysis and benchmark jobs, preparation and clean installation passed; [Documentation 49106763710](https://github.com/infocyph/DBLayer/actions/runs/49106763710) passed. PHP 8.6 stable Pest 1556 passed/1 failed (coverage map omitted PinnedSchemaReadIntegrationTest); Rector one switch-to-match finding. No native guard regression failures in inspected job.
- STRUCT/EXEC-03: map the pinned read integration fixture to existing schema_migrations example, use early-return dispatch to satisfy Rector without consuming void results. No test removal or detector change. Exact-head verification pending.

## AS-10 — Pinned reset preflight follow-up (AS-10p1)

- DATA/CORE: expose the captured reset session's physical writer internally and allow dependency inspection to require that exact handle. Unpinned callers retain existing behavior. Network dependency fixture exercises correct captured writer and foreign PDO rejection; no destructive changes yet.
- EXEC-03: committed, exact-head hosted verification pending. Next integrate writer pin before inventory and scope resolution. MariaDB generic DROP qualification remains separately open.

## AS-10p2 — Pin bulk reset inventory and namespace resolution

- DATA/CORE: capture and validate the real writer before any destructive reset catalog read; pin inventory, PostgreSQL namespace resolution and dependency preflight to that writer. Empty inventory no longer bypasses active transaction rejection. Public tables() behavior unchanged. Native SQLite empty inventory/transaction ownership regression added.
- This prevents reconnect-based mixing of catalog results, not general concurrent DDL. Dedicated reset scope and existing cache invalidation preserved. EXEC-03: exact-head verification pending.

## AS-07u5f1 — Qualify MariaDB explicit lock survival across DDL

- DATA/EXEC-03: MariaDB 12.1 [sql_table.cc](https://github.com/MariaDB/server/blob/12.1/sql/sql_table.cc) rewrites generic CHECK-constraint drops to FK/UNIQUE drops where applicable; explicit LOCK TABLES branches retain/reopen metadata locks across ALTER. [Native LOCK TABLES documentation](https://mariadb.com/docs/server/reference/sql-statements/transactions/lock-tables) requires autocommit off and innodb_table_locks enabled for InnoDB locking.
- Add independent writer fixture: autocommit off, explicit WRITE lock, inspect CHECK under lock, reject competing ALTER, execute native generic drop, verify competing ALTER still blocked after implicit commit, release lock, restore autocommit, verify competing DDL now succeeds. No sleeps or production guard changes. Exact-head hosted proof pending. Existing external lock ownership, temporary table shadowing and session cleanup still require a safe design before integrating this route.

## AS-10p3 — Freeze reset namespace before inventory

- DATA/CORE: resolve and validate the namespace before inventory; PostgreSQL reset uses an explicitly bound namespace rather than a second current_schema lookup. Qualify the exact same namespace at drop compilation and reject invalid native leaf identifiers (including literal dots) rather than reinterpret them as namespace paths. SQL Server inventory path unchanged.
- Native PostgreSQL regression creates same-named tables in two schemas, scopes search_path and verifies reset leaves the other schema untouched. No general concurrent DDL certificate. EXEC-03: committed, hosted verification pending.

## AS-07u4g — Correct cross-version SQLite busy assertion

- Incoming head `2faf6f0e320ccc9ffc3e816d97061b618bb98f02`: [Security & Standards 49108007495](https://github.com/infocyph/DBLayer/actions/runs/49108007495) three prefer-stable QA, three analysis, three benchmark, clean installation and preparation passed; all three prefer-lowest QA failed. [Documentation 49108007137](https://github.com/infocyph/DBLayer/actions/runs/49108007137) passed. PHP 8.6 prefer-lowest Pest 1559 passed/1 failed: older Pest treats Throwable interface as message substring. Native blocked commit error was SQLite BUSY. All other detectors passed.
- TYPE/EXEC-03: assert actual native SQLITE_BUSY code 5 from either pinned connection wrapper or native commit PDO exception, with explicit failure if no exception. Preserve managed/native rollback and constraint preservation assertions. No suppression. MariaDB lock-survival and namespace regression passed in stable QA; production MariaDB guard remains open. Exact-head hosted verification pending.

## AS-09f1 — Initialize MySQL-family session constraint controls

- DATA/CORE: initialize and read back foreign_key_checks and unique_checks on MySQL and MariaDB; additionally check_constraint_checks on MariaDB. Require each native flag to be enabled before publishing a PDO handle, including reconnect and replica initialization. No reliance on server defaults; no normal statement-path work. Preserve explicit per-session mutation ability after connection, subject to pool hygiene follow-up.
- EXEC-03: committed; exact-head hosted verification pending. Pool sanitation and native regression follow in AS-09f2–f3.

## AS-09f2 — Restore MySQL-family pooled enforcement controls

- DATA/CORE: reuse native enforcement restoration and verification for each connected MySQL-family writer/read handle during pool release. Preserve SQLite restoration and existing discard-on-cleanup-failure behavior. No per-query overhead. Native pool fixture disables flags, inspects the changed session, releases, checks same PDO identity and verifies restored flags on reuse.
- Scope is constraint controls, not arbitrary session state. EXEC-03: committed; exact-head hosted verification pending.

## AS-09g1 — Initialize PostgreSQL origin trigger enforcement

- DATA/CORE: inspect session_replication_role before publishing a PostgreSQL PDO handle. Origin and local roles enforce ordinary origin triggers; replica does not. Restore replica to origin only when necessary, then verify. Ordinary unprivileged users with safe defaults do not need permission to SET this setting; an unrecoverable disabled role fails closed. No per-query work.
- This is a session-level guarantee, not a certificate for individually disabled constraints/triggers. Pool reuse and hosted regressions follow. EXEC-03: committed, exact-head verification pending.

## AS-09g2 — Restore PostgreSQL pooled origin trigger role

- DATA/CORE: apply the same native PostgreSQL origin role verification/restoration to connected writer and reader handles during existing pool sanitation. A failed repair returns false to the pool and prevents reuse. Native pooled writer regression changes to replica under the CI service role and requires the same PDO to return with active origin trigger role. Document network session guarantees and limits; no normal DML-path changes.
- EXEC-03: committed, exact-head hosted verification pending. MariaDB generic CHECK-drop production ownership still open despite successful native lock-survival evidence at 2faf6f0; no unsafe unlocked preflight introduced.

## AS-09g3 — Mandatory native session analyzer remediation

- Incoming head `865d6bb081a11c49cf344da9abcaac8d8b8805ac`: [Security & Standards 49109402977](https://github.com/infocyph/DBLayer/actions/runs/49109402977) three analysis jobs failed; PHPStan reported two redundant boolean diagnostics due to assuming repeated PDO-reading helper calls were pure, Psalm one missing LogicException contract from driver-name resolution. Three QA jobs, all benchmarks, clean installation and [Documentation 49109402788](https://github.com/infocyph/DBLayer/actions/runs/49109402788) passed at inspection; remaining QA in progress.
- TYPE/DATA: execute each native PostgreSQL role query explicitly and validate its distinct result; preserve read-after-SET verification. Use concrete driver constant for MySQL-family capability branch instead of runtime name resolver. No suppression or weakened assertion. EXEC-03: exact-head verification pending.

## AS-11h1 — Pin nontransactional migration callback boundaries

- DATA/CORE: capture original physical writer before durable apply/rollback marker, verify native autocommit and writer after marker, after callback/lease checkpoint and after final ledger mutation. Catalog verification uses pinned reads; replacement writer cannot knowingly finalize the original marker. Preserve interrupted marker and existing explicit recovery contract. Do not claim that an already executed DDL or ledger write was rolled back.
- Scope: boundary detection only; ledger mutation execution itself and callbacks using arbitrary connection APIs require further pin/no-replay review. Regression follows. EXEC-03: committed, hosted verification pending.

## AS-11h2 — Native writer replacement recovery regressions

- DATA/EXEC-03: MySQL and MariaDB apply and rollback callbacks execute native DDL and explicitly reconnect. Require migration failure, preserved direction-specific interrupted markers, surviving actual DDL outcome, and successful explicitly authorized operator resolution. No callback replay. Tests only; exact-head qualification pending.

## AS-11h3 — Verify writer ownership during explicit recovery

- DATA/CORE: capture physical writer before reading an interrupted marker and verify autocommit and handle identity before and after the operator-authorized ledger transition; verify again after the lease checkpoint. Never intentionally transition a marker on a replacement writer. Existing direction-specific recovery and authorization tests retained.
- Boundary detection only; ledger mutation execution still needs pin/no-replay review. EXEC-03: committed, exact-head hosted verification pending.

## AS-11h4 — Validate transactional migration callback boundaries

- DATA/CORE: verify the actual transaction writer, original managed nesting level and native active transaction at callback entry, after callback and lease checkpoint, and after ledger mutation. Reject callbacks that prematurely commit or replace the original transaction before ledger completion. Preserve the existing transaction executor and exception wrapping.
- Native SQLite regression intentionally commits callback DDL early and verifies failure rather than a successful ledger record; the already committed schema is not claimed rolled back. Caller-side irreversible mutations remain outside runner rollback guarantees. EXEC-03: committed; exact-head hosted verification pending.

## AS-09g4 — Distinct PostgreSQL native restoration proof

- Incoming `88d9ce2bbe186b2d5c98d436fa19bfc310312f90`: [Security & Standards 49110113763](https://github.com/infocyph/DBLayer/actions/runs/49110113763) three analysis failures; PHPStan still inferred repeated native calls as constant, Psalm passed. All three standard benchmarks, preparation, clean install and [Documentation 49110113476](https://github.com/infocyph/DBLayer/actions/runs/49110113476) passed; QA in progress at inspection.
- DATA/TYPE: independently verify the restored exact origin role using a native boolean SQL predicate and explicit cursor cleanup, instead of repeating the original role inspection. Preserve verification without suppressing diagnostics. EXEC-03: exact-head qualification pending.

## AS-11h5 — Bound, pinned ledger mutation primitive

- DATA/SEC/CORE: add internal compiled INSERT/UPDATE/DELETE execution for a captured writer; reject pretend and foreign handles, check selected PDO after query observers, preserve generated SQL validation, native bound values, execution monitoring and cursor cleanup. Convert native PDO failure inside retry operation so ambiguous writes are not replayed. Return native affected-row count.
- SQLite fixture covers foreign writer rejection, bound negative marker insertion, affected count, duplicate native failure. Repository integration and cache invalidation follow. EXEC-03: exact-head hosted verification pending.

## AS-11h6 — Route ledger transitions through pinned compiled mutations

- DATA/CORE: compile every ledger INSERT/UPDATE/DELETE via existing structured builder payloads and execute on a captured physical writer, optionally supplied by the runner. Preserve conditional marker predicates and exact affected-row checks; no retry of native failure. Keep table cache invalidation after success or attempted mutation failure, preserving primary/cleanup errors. No DML hot-path changes.
- Public repository calls without a supplied writer capture their own writer. Runner must forward its operation writer in next batch. Existing ledger lifecycle tests retained. EXEC-03: exact-head qualification pending.

## AS-11h7 — Carry runner writer identity into ledger transitions

- DATA/CORE: explicitly pass the original callback or recovery writer to every transactional and nontransactional ledger mutation, and pin the interrupted-marker row read during explicit recovery. A replacement writer cannot be selected between the runner boundary assertion and repository execution. Existing repository callers may omit the writer.
- Scope: repository existence discovery and initial migration inventory/batch selection remain separate catalog boundaries. EXEC-03: committed; exact-head hosted verification pending.

## AS-11h8 — Qualify observer replacement at the ledger execution boundary

- DATA/EXEC-03: add MySQL and MariaDB fixtures that reconnect from the ledger UPDATE query-executing observer after callback DDL succeeds. Require the observer to fire, the migration to fail and the original interrupted apply marker to survive; no success or replacement-writer finalization. Existing callback replacement and recovery regressions retained.
- Tests only; exact-head hosted verification pending. Initial inventory/namespace identity, same-handle transaction replacement and MariaDB generic CHECK ownership remain open.

## AS-11h9 — Mandatory ledger style remediation

- Incoming head `d7bcb796a0490aef26d02b9763dbd3d5767c3e93`: [Security & Standards 49110807164](https://github.com/infocyph/DBLayer/actions/runs/49110807164) five QA failures at inspection; PHP 8.6 stable Pest and all other detectors passed except Pint (one blank_line_before_statement in MigrationRepository). PHP 8.4 and 8.6 analysis passed, 8.5 still running; all three benchmarks and clean install passed. [Documentation 49110806633](https://github.com/infocyph/DBLayer/actions/runs/49110806633) passed.
- STRUCT: restore required blank line before try; no behavior or detector change. EXEC-03: exact-head qualification pending.

## AS-11h10 — Pin migration ledger discovery and initialization primitives

- DATA/CORE: optional physical writer on schema table existence and CREATE execution; pass through repository existence, initial ledger creation, inventory, applied rows and next batch reads. Existing unpinned public schema calls retain their normal path. Pinned CREATE uses existing no-replay schema executor and invalidation.
- Runner-wide writer capture and propagation follow. Physical namespace identity and concurrent DDL coordination are separate concerns. EXEC-03: committed; exact-head qualification pending.

## AS-11h11 — Preserve one writer across a mutating migration operation

- DATA/CORE: capture physical writer at ownership entry, carry through lock acquisition, ledger initialization, inventory, batch selection, callbacks, rollback manifests and recovery. Reject writer replacement before starting a migration; avoid recapturing a replacement between migrations. Read-only status and pretend remain independent. Fresh reset has its own pinned execution boundary and is checked before and after.
- Existing lock release cleanup retained. Native namespace changes on the same PDO and arbitrary callback transaction replacement remain distinct limitations. EXEC-03: committed; hosted qualification pending.

## AS-11h12 — Qualify replacement during initial migration inventory

- DATA/EXEC-03: native SQLite in-memory fixture replaces the writer from the MAX(batch) query observer after existing ledger discovery. Require pinned read rejection, no migration callback DDL and no ledger initialization on the replacement database. The original writer remains referenced for identity comparison. No sleeps or automatic replay.
- Tests only; exact-head hosted verification pending.

## AS-11h13 — Track managed transaction frame identity

- DATA/CORE: assign a distinct identity object to each successfully begun managed transaction/savepoint frame; discard the frame on successful commit/rollback, and clear all identities on top-level completion or ambiguous commit disposal. Expose current identity through internal manager/connection accessors without creating a transaction on read.
- This permits same-PDO, same-depth managed transaction replacement detection while preserving balanced nested savepoints. No native raw PDO transaction identity claim; normal DML path unchanged. Runner integration and tests follow. EXEC-03: committed; hosted qualification pending.

## AS-11h14 — Detect same-depth managed migration transaction replacement

- DATA/CORE: capture frame token at transactional callback entry; verify token alongside original physical writer, native activity and expected nesting at subsequent boundaries. Same-depth commit-and-begin replacement is not treated as the original transaction. Balanced nested work preserves the outer frame token.
- SQLite regression commits callback DDL, begins a replacement transaction on the same PDO and requires failure without ledger completion. Already committed DDL is not rolled back. General transaction executor cleanup ownership and raw PDO commit/begin replacement remain open. EXEC-03: committed; hosted verification pending.

## AS-11h15 — Mandatory transaction identity style remediation

- Incoming `464e35d5d716490ec9a639329dd0de63f8d24e92`: [Security & Standards 49111549949](https://github.com/infocyph/DBLayer/actions/runs/49111549949) all three analysis and benchmark jobs, preparation and clean install passed; all six QA failed. PHP 8.6 stable Pest passed, Pint flagged Transaction class ordering/braces. [Documentation 49111549555](https://github.com/infocyph/DBLayer/actions/runs/49111549555) passed.
- STRUCT: align frame token property with alphabetic property ordering; subsequent ownership changes also normalize the executor. No suppression or detector relaxation. EXEC-03: exact-head qualification pending.

## AS-11h16 — Ownership-aware callback transaction finalization

- DATA/CORE: split successful frame acquisition from beginning-event dispatch so callbacks and event failures are bound to a captured token and physical writer. Verify ownership before invoking user code and before commit. Cleanup may roll back only the exact current frame on the captured writer; lost/replaced or unbalanced frames reject without cleanup or retry. Preserve original failure as cause; already finalized callbacks keep their original failure. Existing commit uncertainty behavior retained.
- Active unbalanced/replacement frames remain caller-owned for explicit cleanup; existing pool sanitation rejects active frames. Native raw PDO replacement not claimed detectable. Native regressions follow. EXEC-03: committed; hosted qualification pending.

## AS-11h17 — Pin manual transaction writer and allocate distinct native savepoints

- DATA/CORE: retain top-level physical writer; manual commit, rollback and nested begin reject a different writer. Native savepoint names use a monotonically increasing per-manager sequence rather than nesting depth, preventing stale-name reuse after rollback/replacement. Store the exact native name by frame, discard names on successful completion; execute savepoint SQL on pinned writer without native replay. No additional native round trips.
- Existing manual deterministic native errors retain caller-owned state; active compromised frames cannot be reused by the pool. Raw PDO control remains unmanaged. Native tests follow. EXEC-03: committed; exact-head qualification pending.

## AS-11h18 — Qualify callback ownership on all five engines

- DATA/EXEC-03: five-engine fixtures cover same-PDO replacement after an explicit early commit, unbalanced nested callback return, and balanced nested execution. Assert no automatic commit/rollback/retry of replacement or unbalanced frames; caller can explicitly resolve still-active frames and durable rows remain correct.
- Tests only; hosted qualification pending. No claims about arbitrary native PDO manipulation.

## AS-11h19 — Protect pinned execution against observer frame replacement

- DATA/CORE: snapshot the managed frame for pinned schema statements (including savepoints), ledger mutations and pinned catalog reads, then verify immediately inside native execution after query observers. Same-PDO managed transaction replacement or unbalanced frame changes cannot redirect these operations. Unpinned reads and ordinary DML unchanged.
- This checks managed identity only; raw PDO transaction control remains outside the guarantee. EXEC-03: exact-head qualification pending.

## AS-11h20 — Apply owned-frame finalization to guarded schema operations

- DATA/CORE: acquire the exact managed frame before beginning-event observers via a dedicated internal owned begin path. On beginning failure, recover only that frame. Guarded SQLite/PostgreSQL/SQL Server operations carry that token alongside the writer, verify it before and after proof/statement boundaries, and clean up only the owned frame. A caller replacement or unbalanced frame is never deliberately finalized.
- Retain deterministic schema error behavior and original cleanup cause. Raw PDO replacement remains outside the guarantee. EXEC-03: committed; hosted qualification pending.

## AS-11h21 — Ownership adversarial regressions and explicit raw PDO boundary

- DATA/COMPAT/EXEC-03: cover beginning observer replacement before callback entry, explicit manual commit/rollback rejection on a replacement PDO, and guarded SQLite DROP observer replacement on the same PDO. Verify neither replacement frame nor constraint is silently finalized. Document caller cleanup, pool rejection, unique savepoint names, no replay on ownership loss and the fundamental raw PDO transaction-control boundary.
- No universal native transaction sentinel introduced: SQL Server lacks RELEASE SAVEPOINT and PDO cannot provide a portable native identity; raw transaction controls remain explicitly unmanaged. No added database round trips on ordinary successful managed transaction paths. Managed ownership implementation complete at source level, exact-head hosted qualification pending. Remaining project workstreams and MariaDB generic CHECK guard are not claimed closed.

## AS-11h22 — Mandatory ownership analyzer remediation

- Incoming `ec23b62eb9e63e3a8f782963807b6fea70039708`: [Security & Standards 49113071976](https://github.com/infocyph/DBLayer/actions/runs/49113071976) all three analysis jobs failed. PHPStan reported class complexity 81 in Connection and mixed test return, Psalm reported missing test closure return. All benchmarks, preparation, clean installation and [Documentation 49113071693](https://github.com/infocyph/DBLayer/actions/runs/49113071693) passed; QA running at inspection.
- STRUCT/TYPE: move the internal guarded transaction acquisition method to existing schema operations concern, correct test closure return contracts to reflect the connection API. No behavioral changes or suppressions. EXEC-03: exact-head qualification pending.

## AS-11h23 — Revalidate savepoint ownership after native execution

- DATA/CORE: capture frame identity before each native SAVEPOINT/RELEASE/ROLLBACK TO operation, retain pinned writer and verify original frame after query execution observers return, before updating managed depth, names, statistics or after-commit callbacks. No extra database round trip. SQL Server's release no-op remains unchanged.
- A callback that changes transaction ownership in a query observer is rejected; already executed native SQL is not claimed reversed. Native post-execution observer fixture follows. EXEC-03: committed; hosted qualification pending.

## AS-11h24 — Native savepoint observer regression

- DATA/EXEC-03: SQLite fixture replaces the outer transaction in the SAVEPOINT query-executed observer. Require begin rejection, no fictitious nested-frame publication and preservation of the replacement transaction for explicit caller rollback. Deterministic event-driven test with no sleeps.
- Tests only; exact-head qualification pending.

## AS-11i1 — Detect native migration session namespace drift

- DATA/CORE: snapshot the native database and effective PostgreSQL search path (including implicit schemas), or SQL Server database/default schema, on the original pinned writer at mutating runner entry. Verify snapshot at existing writer boundaries; reject reentrant operations on the same runner. MySQL-family checks current database. SQLite has no mutable current database and retains the existing writer check only.
- This is boundary detection, not an atomic native namespace lock or guarantee against raw SQL/temporary-table shadowing. Ledger statement qualification and same-handle observer interleavings require further work. Extra catalog reads are confined to migrations. EXEC-03: committed; exact-head qualification pending.

## AS-11i2 — Qualify migration namespace drift and document scope

- DATA/EXEC-03: native PostgreSQL regression creates two schemas with identically named ledger tables, starts a migration in one, changes search path inside its transactional callback, and requires rejection, rollback of callback DDL, unchanged ledgers and restored managed depth. Document scope contract, recovery and remaining temporary-table/observer interleavings.
- Tests/docs only; hosted qualification pending. No atomic namespace lock or general raw session manipulation guarantee. AS-12 is not yet advanced.

## Exact-head acceptance — bd9b00b

- [Security & Standards 49113682655](https://github.com/infocyph/DBLayer/actions/runs/49113682655) passed all six QA, three analysis, three benchmark, preparation and clean installation jobs; [Documentation 49113682385](https://github.com/infocyph/DBLayer/actions/runs/49113682385) passed. AS-11h and i1–i2 regressions verified at this exact head. Optional release/security report skipped by existing conditions.

## AS-12a1 — Reject unsupported SQLite row-level locks

- CORE/DATA/COMPAT: SQLite does not implement SELECT row locks; compiler now rejects update/shared lock requests rather than silently dropping the requested guarantee. Keep network dialects unchanged. Update native locking fixture and runnable example, document atomic write or explicit write transaction alternative. [SQLite native transaction semantics](https://sqlite.org/lang_transaction.html).
- Intentional behavioral incompatibility: existing SQLite callers requesting row locks must migrate. Default deferred transactions remain unchanged. EXEC-03: exact-head verification pending.

## AS-12a2 — Native opt-in SQLite transaction mode

- CORE/DATA: expose SQLite connection transaction_mode (deferred/immediate/exclusive), map directly to PHP 8.5+ PDO SQLite native attribute. Default remains deferred; reject unsupported explicit non-deferred modes on PHP 8.4 instead of emulating via raw BEGIN SQL or changing minimum supported PHP. Explicit named option overrides native option. Document database-wide write reservation and EXCLUSIVE reader behavior. [PHP native mode documentation](https://www.php.net/manual/en/migration85.new-features.php).
- EXEC-03: committed; native independent-connection contention qualification follows.

## AS-12a3 — Native SQLite immediate begin contention

- DATA/EXEC-03: independent file-backed SQLite connections configured IMMEDIATE must contend at transaction begin, before the owner writes; rejected begin must not publish managed state. Commit owner, then explicitly execute contender transaction and verify both durable rows. PHP 8.4 asserts explicit feature rejection instead of skipping silently. Unit fixture validates invalid and deferred config. Existing deferred-reader and claim contention regressions preserved.
- Tests only; hosted qualification pending.

## AS-12a4 — Reject misleading transaction mode configuration

- TYPE/DATA: explicit null and non-string SQLite transaction modes fail validation; network drivers reject the SQLite-only named option rather than silently ignoring it. This also applies to merged network replica configurations through the existing driver validation path. Preserve absence of the option and existing PDO configuration semantics. Unit tests cover invalid null and all four network drivers.
- EXEC-03: committed; hosted verification pending.

## AS-12a5 — Native SQLite exclusive reader-barrier qualification

- DATA/EXEC-03: independent file-backed connections with EXCLUSIVE owner and DEFERRED reader under verified rollback-journal mode. Require reader failure during exclusive begin, owner managed/native activity preserved, and successful reader after rollback. Older PHP explicitly exercises unsupported configuration rejection. Retain the existing concurrent DEFERRED reader fixture and IMMEDIATE writer-contention fixture; no claim that EXCLUSIVE blocks WAL readers.
- Tests only. Exact-head hosted verification pending. Next audit network lock routing, claim eligibility/invalidation and recursive query bounds. MariaDB generic CHECK ownership remains open.

## AS-12a6 — Mandatory SQLite transaction-mode and cache regression remediation

- Incoming `6ecb4615992069da4997eea692c38f0d1bdc4b18`: [Security & Standards 49115040837](https://github.com/infocyph/DBLayer/actions/runs/49115040837) failed two analysis jobs (three identical PHPStan diagnostics on native integer constants; Psalm passed) and all six QA jobs. Inspected PHP 8.6 stable QA: 1599 Pest tests passed, one SQLite cache fixture failed because it still requested unsupported row locks; Rector requires class-constant spelling. All standard benchmarks, preparation, clean installation and Documentation passed.
- TYPE/COMPAT/FLOW-02: retain native attribute availability guard and validated mode; remove redundant checks on native integer constants, use class-constant spelling required by Rector. Preserve PHP 8.4 rejection of non-deferred modes. Update the SQLite cache fixture to assert both unsupported lock modes fail, retain exact cache counter and uncached/streaming assertions. Network locking cache coverage follows under AS-12b.
- EXEC-03: committed; exact-head hosted qualification pending. No detector relaxation.

## AS-12b1 — Route compiled top-level locking reads to the writer

- DATA/CORE/PERF: preserve structured SELECT lock intent in CompiledQuery and carry it through the typed execution pipeline and existing forceWriter selection. Use the writer statement-cache bucket without marking the operation as a mutation, changing read statistics or setting sticky-write state. Ordinary statements retain their defaults and no catalog round trips are added.
- COMPAT: retain existing statement-level/autocommit behavior; transaction-scoped lock lifetime requires a native transaction. Nested structured locks, streaming, deferred iterator ownership, explicit retry policy and native writer/replica regression coverage follow. Raw SQL remains an explicit separate contract.
- Incoming AS-12a6 hosted run [49115813886](https://github.com/infocyph/DBLayer/actions/runs/49115813886) was still running at inspection; clean install and three benchmarks passed. EXEC-03: exact-head verification pending.

## AS-12b1r1 — Mandatory cross-version analysis and style remediation

- Incoming `6409e4e12aaf58430051b4b22b5ab16f088cf36c` [Security & Standards 49116057787](https://github.com/infocyph/DBLayer/actions/runs/49116057787): PHPStan found class complexity 81 in Connection and AbstractSqlCompiler on all three PHP versions; PHP 8.4 also found two mixed native constant diagnostics. Psalm passed. PHP 8.5 stable QA passed Pest and Rector, but Pint reported one missing blank line in SQLiteDriver; all three benchmarks and Documentation passed.
- TYPE/STRUCT: centralize SQLite native constant resolution in a typed runtime boundary that checks the dynamic value once; no assertion or suppression. Relocate typed statement execution into the existing compiled-result concern and move SELECT lock intent predicate to QueryPayload. Preserve execution semantics and PHP 8.4 compatibility.
- EXEC-03: committed; exact-head hosted qualification pending.

## AS-12b2a — Propagate structured child locking intent and bypass cached results

- DATA/CORE: propagate compiled locking intent from actual derived FROM, joined subquery, EXISTS, UNION and structured CTE compilation; restore scoped intent after success or failure so a reused compiler cannot contaminate an ordinary subsequent read. Grouped WHERE predicates cannot emit an independent row lock and now reject that request rather than omit it. The result cache consults compiled intent, including caller-tagged complex queries.
- STRUCT/PERF: keep payload composition and child-state management in a focused compiler concern; no duplicate AST walk, SQL substring inspection or catalog access. Raw fragments remain outside the structured metadata contract.
- Add five-engine compiler regression including SQLite rejection and compiler reuse after each child compilation. Syntax qualification does not imply that every lock/subquery combination is supported by every native engine; runtime coverage follows.
- EXEC-03: committed; exact-head hosted qualification pending.

## AS-12b2b — Carry structured locking intent through streaming

- DATA/CORE: builder streams retain the compiled SELECT instead of flattening it to raw SQL and discarding intent. Buffered locking streams use typed writer execution, with the existing SQL validation, query budget, event and cursor lifecycle. Ordinary buffered streams still use the existing fast generator. Unbuffered MySQL/MariaDB choose the writer for buffering configuration, PostgreSQL declares its native cursor on the writer, and SQL Server uses its incremental writer statement path.
- COMPAT: raw stream entry points retain existing signatures and SQL classification. No blanket cross-engine cursor or transaction-lifetime claim; explicit transaction ownership and protection against observer handle/frame replacement during deferred streaming remain to be qualified. Raw SQL is not automatically inferred to be a locking read.
- EXEC-03: committed; native route, read accounting and contention tests follow. Exact-head hosted qualification pending.

## AS-12b3a — Native replica routing and cache/accounting qualification

- DATA/EXEC-03: extend the existing required physical primary/replica fixture for MySQL, MariaDB, PostgreSQL and SQL Server. Before any ordinary read selects a replica, materialize, stream and unbuffer both update/shared locking queries; require identical native results, no replica selection, six read operations, zero writes, no sticky write and no result-cache hits or misses. Then prove an ordinary SELECT selects the actual physical replica. Enable the statement cache and sticky routing in this fixture.
- DOC/COMPAT: document writer selection, cache bypass, supported structured child intent, grouped predicate rejection and explicit transaction scope. Raw SQL does not infer structured locks.
- Tests/docs only; exact-head hosted qualification pending. PostgreSQL cursor and SQL Server native type normalization assertions remain subject to hosted results. Deferred iterator frame fencing, observer replacement and independent shared-lock contention still open.

## AS-12b3r1 — Restore mandatory exception contract

- Incoming `6111bd51b49293b7351b490287352a290aa1e5e8` [Security & Standards 49117084730](https://github.com/infocyph/DBLayer/actions/runs/49117084730): all three analysis jobs failed. Inspected PHP 8.4/8.6 logs show PHPStan passes and one identical Psalm MissingThrowsDocblock diagnostic in QueryBuilder::unbufferedStream. All three benchmarks, preparation, clean installation and Documentation passed; six QA jobs still running at inspection.
- TYPE/CORE: declare the actual propagated exception contract of the compiled streaming entry point. No catch-and-hide or detector suppression.
- EXEC-03: committed; exact-head hosted qualification pending.

## AS-12b3b — Fence deferred structured locking streams to their writer and frame

- DATA/CORE: capture managed frame and existing writer at iterator creation, pin a lazily opened writer when consumption begins, reject changed frame/handle before statement execution (including after query-executing observers) and after generator suspension. PostgreSQL cursor declaration/fetch and MySQL buffering use the same scope; avoid finalizing a PostgreSQL cursor transaction on a replaced managed frame. Ordinary/raw streams have no allocated scope.
- COMPAT: maintain autocommit locking-stream behavior and lazy opening. This fences managed identities, not arbitrary raw PDO transaction replacement. Native cleanup when an observer throws during cursor declaration, no-replay policy and materialized locking reads require further hardening. No native round trips added by identity checks.
- EXEC-03: committed; independent transaction replacement regressions and hosted qualification pending.

## AS-12b3r2 — Mandatory stream analysis and cleanup accounting

- Incoming `d66dc5169d01c814c02219403ef3b016298be4a8` [Security & Standards 49117617167](https://github.com/infocyph/DBLayer/actions/runs/49117617167): all three analysis jobs failed. Inspected PHP 8.4/8.6 logs show one PHPStan function complexity diagnostic (PostgreSQL stream 13/12) and two Psalm missing exception contracts (PostgreSQL stream and repository unbuffered stream). Preparation, clean installation, three benchmarks and Documentation passed; QA running at inspection.
- STRUCT/TYPE: extract owned PostgreSQL cursor release and ensure iterator count is decremented even when cursor finalization throws. Declare actual propagated exceptions at the repository and PostgreSQL boundaries. No suppression, threshold adjustment or skipped tests.
- EXEC-03: committed; exact-head qualification pending.

## AS-12b3c — Non-replayable structured locking statement execution

- DATA/CORE: use the same managed-frame/writer fence for materialized structured locking reads and streamed statements. Check again after native execution observers. Retain the statement until the outer execution lifecycle succeeds, close it on failure without masking the primary error. Native PDO failures on scoped locking reads are wrapped before the generic retry handler; custom query-retry policies cannot replay the lock acquisition. Apply the same native failure conversion to PostgreSQL locking cursor declaration.
- PERF: ordinary statements return through their original typed read/write closure and allocate no locking scope. Locking reads remain classified as reads; no additional catalog access.
- COMPAT: managed identities only. PostgreSQL declaration observer failure after native cursor creation still needs explicit resource retention and cleanup; do not claim raw PDO replacement detection. EXEC-03: committed; hosted qualification pending.

## AS-12b3d — Preserve PostgreSQL cursor ownership through execution observers

- DATA/CORE: retain native cursor owner/transaction status before the query-executed event is dispatched, so post-declaration observer failure cannot lose the cursor-owned transaction. Mark non-PDO failures (including cancellation) as failed, roll back only a cursor-owned transaction when ownership still matches, preserve the primary failure if cleanup itself throws. Caller-owned transactions remain caller-owned; a changed managed frame is never finalized by this cleanup.
- FLOW: ensure buffered iterator accounting is decremented even on cursor close failure. Native errors preserve their cause. Raw and structured PostgreSQL server cursor paths share the resource-retention fix; no raw PDO transaction identity guarantee.
- EXEC-03: committed; native observer failure and replacement regressions follow. Exact-head hosted qualification pending.

## AS-12b3e — Native managed-frame replacement and cursor observer regressions

- DATA/EXEC-03: exercise deferred buffered/unbuffered locking iterators created in one managed transaction and consumed after same-handle frame replacement; require ownership rejection and preservation of the replacement transaction. Exercise materialized locking reads when a query-executing observer replaces the frame before native execution. SQLite explicitly asserts unsupported locks rather than skipping.
- PostgreSQL native regression throws in the query-executed observer after locking cursor declaration in autocommit; require original exception, no leaked native transaction, unchanged managed level and a usable connection afterward.
- Tests only. Exact-head hosted qualification pending. Independent shared-lock contention, custom retry-policy native regression and MariaDB constraint ownership remain open.

## AS-12b3r3 — Public-contract regression and mandatory Psalm remediation

- Incoming `878340bf095779386b9f42e4d943ff2c67aaf525` [Security & Standards 49118230224](https://github.com/infocyph/DBLayer/actions/runs/49118230224): all three analysis jobs failed; inspected PHP 8.4/8.6 logs show PHPStan passes and five identical Psalm findings (one missing cleanup exception contract, four calls to an internal transaction token from integration tests). All three benchmarks, preparation, clean installation and Documentation passed; QA still running at inspection.
- TYPE/CORE: declare the cleanup exception contract. Replace internal-token assertions with public behavior: insert a marker in the replacement transaction, require it to remain visible after rejected operations, then roll it back and prove the original committed state remains. Preserve both native and managed transaction activity assertions.
- EXEC-03: committed; exact-head qualification pending. No suppressions or public exposure of internal identifiers.

## AS-12b3f — Shared-lock contention and non-replay qualification

- DATA/EXEC-03: independent native network-engine sessions prove simultaneous shared-lock compatibility, conflicting write rejection while the owner holds its transaction, and successful write after release. Use native session lock timeouts rather than sleep-based timing.
- Exercise materialized, streamed and unbuffered locking reads against a nonexistent table in autocommit with a retry policy that would otherwise accept every failure; require zero policy invocations, no managed/native transaction leak. SQLite unsupported locks are already qualified separately.
- Tests only; exact-head hosted qualification pending. No release-readiness claim.

## AS-07u5f2 — MariaDB guarded-drop ownership prerequisites and SQLite documentation correction

- DATA/EXEC-03: add independent native fixtures for session-local temporary table shadowing (MariaDB 11.2+ exposes temporary objects in information_schema.TABLES) and for external explicit table locks that coexist with autocommit=1 and no native transaction (MyISAM). These distinguish target identity and session ownership from a simple transaction-state check.
- Native references: [MariaDB TABLES metadata](https://mariadb.com/docs/server/reference/system-tables/information-schema/information-schema-tables/information-schema-tables-table), [LOCK TABLES](https://mariadb.com/docs/server/reference/sql-statements/transactions/lock-tables), [metadata lock instrumentation](https://mariadb.com/docs/server/reference/system-tables/performance-schema/performance-schema-tables/performance-schema-metadata_locks-table). Existing transaction absence alone cannot authorize taking/releasing explicit locks; optional metadata instrumentation is not a portable proof of absent caller locks. No global server setting changes or speculative unlocked CHECK preflight.
- Next production step: design a provably owned writer session (including routing/namespace identity, temporary shadowing rejection, nonpersistent ownership, observer fencing and cleanup) before wiring typed MariaDB CHECK removal. Existing native generic drop remains an explicitly unresolved limitation; do not claim this batch fixes it.
- DOC: remove stale claim that current SQLite cannot drop named foreign keys; align with native guarded support and no hidden table rebuild. EXEC-03: committed; exact-head hosted qualification pending.

## AS-12b3r4 — Full mandatory QA regression remediation

- Incoming `f12bb117f77b7133f329791b67900f2f0c1266cf` [Security & Standards 49118952642](https://github.com/infocyph/DBLayer/actions/runs/49118952642): all three analysis and benchmark jobs, preparation, clean install and Documentation passed; six QA jobs failed. PHP 8.6 stable/lowest report 1613 passed and 13 failed Pest cases: 12 builder exception-contract expectations (materialized ownership, shared contention, non-replay) and one event observer propagation expectation. Both MariaDB prerequisite fixtures and physical replica qualification passed in these inspected runs. Pint reports six source files and Rector one SQLite dynamic class constant.
- TYPE/CORE: preserve public builder QueryException wrapping and low-level stream ConnectionException contracts; assert the intended failure reason for frame loss. Events intentionally isolate listener exceptions as diagnostics; require cursor results, recorded diagnostic and successful transaction cleanup, not a propagated observer exception. No change to event isolation or retry semantics.
- STYLE: reorder class members according to PHPForge Pint configuration and use PHP 8.4 dynamic class constant syntax required by Rector. EXEC-03: committed, exact-head qualification pending.

## AS-07u5f3 — Establish a private writer-session identity boundary

- Incoming `9d6a3b962ee310ed8d1650e19a5e3fb5fd5e4e52` [Security & Standards 49119869250](https://github.com/infocyph/DBLayer/actions/runs/49119869250): all three analysis and benchmark jobs, preparation, clean installation and Documentation passed at inspection; QA still running.
- DATA/CORE: retain the actual effective writer descriptor at successful connection creation (clear it on disconnect/reconnect). Add an internal MariaDB-only private session acquisition boundary; reject pretend mode, managed/native transactions, non-autocommit and caller-defined PDO initialization commands. Force nonpersistent PDO, exception mode, autocommit, native prepares and no multi-statements. Keep TLS/transport configuration.
- Prove same native backend using a fresh random session-owned advisory-lock witness, distinct native connection IDs and cross-session IS_USED_LOCK observation, not hostname/server_id or a new random replica selection. Release witness on success; a failed private nonpersistent session is discarded. No caller-owned lock is acquired or released. Native regression checks original handle, distinct session and active transaction rejection.
- This batch introduces and qualifies session acquisition only; guarded DROP routing, original namespace/temp proof, write-lock ownership, type proof and parent execution/cache lifecycle integration remain open. No change to the existing generic MariaDB DROP execution path. EXEC-03: committed; exact-head hosted verification pending.

## AS-07u5f4 — Route standalone MariaDB CHECK drops through isolated native ownership

- Exact incoming `a06da160b58ae6cef148ad991e2dd39e9515f115`: [Security & Standards 49120309992](https://github.com/infocyph/DBLayer/actions/runs/49120309992) all six QA, three analysis, three benchmarks, preparation and clean install passed; [Documentation 49120309643](https://github.com/infocyph/DBLayer/actions/runs/49120309643) passed. AS-12a/b and AS-07u5f1–f3 qualified at this head.
- DATA/CORE: route MariaDB typed CHECK drops only through the private same-backend session, preserve the selected namespace across executing observers, reject temporary/view/ambiguous targets, require permanent InnoDB, acquire explicit WRITE lock with autocommit off and native metadata timeout, recheck table and exact unique CHECK kind under the lock, then execute the fully qualified validated statement once. Private session remains unexposed to callbacks and is discarded on every exit. Native execution failures cannot enter the retry policy. Parent event/statistics/security/cache invalidation lifecycle remains active.
- COMPAT: reject mixed or multiple ALTER commands containing MariaDB CHECK removal before any statement executes. Dedicated FK/index/primary removal remains unchanged. No claim of transactional DDL or proxy multiplexing support. Native contention, wrong-kind, namespace/temporary and cleanup regressions follow; exact-head qualification pending.

## AS-07u5f5 — Native MariaDB typed-drop regressions and retry boundary

- DATA/EXEC-03: cover wrong-kind CHECK requests against FK/unique/primary names, missing names, rejection before mixed ALTER mutation, successful qualified removal, preservation of unrelated constraint/index definitions and original writer/session identity. Cover temporary shadowing and managed transaction rejection; after failure, prove legitimate removal still works.
- Extend the independent writer lock-timeout fixture to MariaDB native error 1205, and require the original CHECK to remain intact until the conflicting transaction ends. Qualify caller-owned explicit lock preservation without assuming the caller catalog is readable under its external lock.
- CORE: include post-observer namespace reads in the non-replay native failure boundary. Native failures from namespace inspection must not enter custom retry policy.
- EXEC-03: committed; exact-head hosted qualification pending. Mixed ALTER and non-InnoDB tables remain explicit unsupported boundaries; no release-readiness claim.

## AS-07u5f6 — Bound private metadata preflight and correct named-index fixture

- DATA/FLOW: apply the original writer's native lock timeout to the isolated session before its first target-table metadata access. Previously an independent exclusive metadata lock could block the private SHOW CREATE preflight at the server default timeout before the copied setting took effect.
- Use the validated native integer timeout for the non-result SET statement, keeping result-set handling limited to catalog reads. Correct the new unique-index fixture to use Blueprint::unique(column, name) rather than the boolean ColumnDefinition modifier.
- EXEC-03: committed after source review; no hosted failure was assumed. Exact-head native QA and analysis pending.

## AS-07u5f7 — Mandatory taint and style remediation

- Incoming `e5893b8ed9e88bb6f10c3deb97c3eec64299df52` [Security & Standards 49122016707](https://github.com/infocyph/DBLayer/actions/runs/49122016707): all three analysis jobs failed. Inspected PHP 8.6 logs show eight Psalm TaintedSql traces, all through the new qualified-drop fixture taking a database identifier directly from a generic database-result helper. PHPStan passed. PHP 8.4 stable QA passed Pest (including native MariaDB regression coverage), Rector and other gates but failed two Pint formatting checks. All three benchmarks, clean install and Documentation passed.
- TYPE/SEC: the qualified fixture uses the trusted configured database identifier and asserts the independently fetched native database matches it, instead of injecting generic database-result data into the identifier. Production retains strict identifier validation, parameterized catalog queries and namespace checks; no analyzer suppression, taint exemption or detector change.
- STYLE: fix missing blank line before try and unnecessary double quotation. EXEC-03: committed; exact-head hosted qualification pending.

## AS-11i3 — Revalidate migration ledger mutation namespace at native execution

- DATA/CORE: use a direct native identity probe on the already pinned writer, with no query observer dispatch during namespace proof. Capture namespace for repository mutations before query compilation/security processing, revalidate inside the pinned mutation callback after executing observers and immediately before native SQL. Preserve frame/writer guards and non-replay handling. No new overhead on ordinary application queries.
- EXEC-03: PostgreSQL regression uses two schemas containing the same ledger name, changes search_path in an INSERT observer, and requires rejection and both ledgers unchanged; normal subsequent mutation succeeds.
- Scope: this fences the mutation-time session identity, not native relation OIDs or same-namespace temp shadowing. Ledger reads, ledger creation, explicit physical identity and runner-level namespace handoff remain open. Committed; exact-head qualification pending.

## AS-07u5f8 — Correct validated identifier dataflow at the SQL Server rename boundary

- Incoming `095621e7094425f2edca4c3845405904f525f598` [Security & Standards 49122738041](https://github.com/infocyph/DBLayer/actions/runs/49122738041): all six QA, all three benchmarks, preparation, clean install and Documentation passed; three analysis jobs failed. Inspected PHP 8.6 logs: PHPStan passed; 14 Psalm TaintedSql traces stem from the configured database identifier (environment-derived) in the qualified MariaDB regression, flowing via polymorphic SQL Server rename compilation. AS-07u5f4–f7 and AS-11i3 native regressions passed.
- SEC/TYPE: consume actual validated identifier components in all SQL Server sp_rename compilation, rather than merely asserting and then reusing the unchecked dataflow. Explicitly describe the pre-existing full ASCII identifier allowlist as a SQL-only taint sanitizer on its validated return. This is a narrow runtime-validated identifier contract, not a sink suppression, raw SQL exemption or detector configuration change. Preserve emitted valid SQL and rejection of invalid names.
- Add direct dialect regression of valid qualified rename output and malformed/injection-shaped input for table/column/index rename. EXEC-03: committed; exact-head hosted qualification pending.

## AS-11i4 — Fence migration ledger reads, existence checks and creation

- DATA/CORE: use a single writer and native namespace guard across each ledger read/creation operation, including existence checks, batch selection, inventory, and every compiled creation statement. Invoke the guard after query-executing observers and before native execution, and recheck after completion. Mutations now also verify the namespace after execution. Generic schema callers retain optional/default behavior.
- Native PostgreSQL regression switches search_path in batch SELECT and CREATE TABLE observers; require rejection before wrong-ledger access or creation and preserve independent ledgers. No ordinary query-path overhead; existing retry, cache invalidation and transaction-frame rules remain.
- Remaining: runner-wide namespace handoff, physical ledger identity and temporary shadowing (especially MySQL/MariaDB and SQLite). No claim of transactional protection for completed nontransactional DDL after a post-execution observer. EXEC-03: committed; exact-head qualification pending.

## AS-11i5 — Preserve runner-wide ledger namespace ownership

- DATA/CORE: bind the repository to the runner's initial physical writer and native namespace snapshot for the complete owned operation. Repository operations reuse and verify that snapshot instead of independently adopting the currently selected namespace. Restore the unbound repository in the runner's finally block on success, lease failure, exception or cancellation.
- Standalone repository usage continues capturing the current writer and namespace per operation. No new application-query overhead. Physical ledger identity and same-namespace temporary-table shadowing remain open; this is still namespace fencing, not a native relation lock.
- EXEC-03: committed; runner-specific regression and exact-head hosted qualification pending.

## AS-11i5r1 — Restore mandatory no-skip and void closure contracts

- Incoming `172acc40748374caf9b904fb48342594fb46c6f6` [Security & Standards 49123783229](https://github.com/infocyph/DBLayer/actions/runs/49123783229): three analysis and six QA jobs failed; PHP 8.6 analysis reports one Psalm InvalidReturnStatement in the namespace guard, and PHP 8.6 stable QA reports one forbidden taint escape annotation. Pest, Pint, Rector and other inspected QA gates passed; all three benchmarks, clean install and Documentation passed.
- Remove the SQL taint escape annotation entirely; DBLayer's zero-skip policy does not allow it. Keep actual validated-component SQL Server rename compilation and injection regression tests. Requalify taint analysis without the annotation; if traces recur, resolve dataflow rather than changing the scanner.
- Use an explicit void closure for namespace assertions. No detector/configuration changes. EXEC-03: committed; exact-head hosted qualification pending.

## AS-11i6 — Reject SQLite migration ledger shadow targets

- DATA/CORE: use SQLite native object resolution (temp, main, attached search order) with bound identifiers immediately before ledger SQL. Reject temporary ledgers, virtual/view/shadow objects, and unqualified resolution to an attached database; explicitly qualified ordinary attached ledgers remain supported. Apply the physical table prefix before the proof. Absent targets remain eligible for ledger creation.
- EXEC-03: add native regressions for temporary shadows before read/mutation/creation, a temporary shadow introduced by an executing observer, explicit main isolation and attached database qualification. No catalog accesses on ordinary application queries.
- This is native target-kind/namespace resolution, not a cross-session stable relation identity or a lock against concurrent DDL. PostgreSQL and network-engine shadow/identity work remains open. Exact-head qualification pending.

## AS-11i6r1 — Mandatory SQLite target analysis and writer fencing

- Incoming `ee6fff546ed4c552827945fbe68796076290722d` [Security & Standards 49124699483](https://github.com/infocyph/DBLayer/actions/runs/49124699483): all three analysis jobs failed; inspected PHP 8.6 diagnostics are one PHPStan always-true array check and one equivalent Psalm TypeDoesNotContainType. No SQL-taint diagnostics remain after removing the forbidden annotation. Three benchmarks, clean install and Documentation passed; QA running.
- TYPE/CORE: PDO::FETCH_ASSOC returns an associative row or false, so remove the unreachable type branch while retaining field validation. Check original writer identity even for SQLite's empty namespace query, before a native target proof. Make temporary namespace predicate precedence explicit.
- EXEC-03: committed; exact-head hosted qualification pending. No detector or scanner changes.

## AS-11i7 — PostgreSQL ledger relation identity and temporary-target fencing

- DATA/CORE: resolve the actual PostgreSQL ledger relation using parameterized pg_catalog.to_regclass and quoted native identifiers. Require permanent logged ordinary/partitioned tables; reject temporary, unlogged, views and other object kinds. Once an existing relation is resolved, retain its OID across the repository operation and reject replacement/disappearance before native SQL or at post-execution checks. An initially absent relation may become present for ledger creation.
- Native tests cover a pre-existing temporary shadow, explicit qualified access to the permanent ledger, and a same-search-path observer renaming the original table and creating a replacement. Require both ledgers unchanged by the rejected INSERT.
- Incoming AS-11i6 PHP 8.4 stable QA passed Pest, Rector and Pint; failed only PHPCS boolean-precedence check already corrected by AS-11i6r1.
- Scope: per-repository-operation OID fence, not an atomic relation lock against independent DDL or stable identity over the entire runner. MySQL-family and SQL Server target fencing remain open. EXEC-03: committed; exact-head qualification pending.

## AS-11i8 — MySQL-family native ledger target shadow fencing

- Exact incoming `5515c319db7137d679720e2056a3c956eb6e3442` [Security & Standards 49125359016](https://github.com/infocyph/DBLayer/actions/runs/49125359016): all six QA, three analysis, three benchmarks, preparation and clean install passed; [Documentation 49125358673](https://github.com/infocyph/DBLayer/actions/runs/49125358673) passed. AS-07u5f8 and AS-11i3–i7 qualified, with zero skip directives.
- DATA/CORE: inspect the session-resolved target with native SHOW CREATE TABLE, not just the permanent information_schema catalog, because temporary tables can hide permanent tables even under qualified names. Use validated dialect wrapping and accept only native ordinary permanent CREATE TABLE output. Only native missing-table SQLSTATE 42S02/code 1146 permits an absent target; other native failures propagate. Guard uses the already selected writer and existing pre/post observer fencing.
- Native references: [MySQL temporary table semantics](https://dev.mysql.com/doc/refman/8.0/en/temporary-table-problems.html), [MariaDB SHOW CREATE TABLE](https://mariadb.com/docs/server/reference/sql-statements/administrative-sql-statements/show/show-create-table).
- EXEC-03: add MySQL/MariaDB regression for existing and observer-created temporary shadows, qualified access and a temporary-only target blocking ledger creation. No ordinary query-path overhead. This is target-kind proof, not stable table identity or an atomic metadata lock. Exact-head qualification pending.

## AS-11i9 — SQL Server ledger relation proof and shared native identity lifecycle

- DATA/CORE: extend per-operation PostgreSQL OID fencing to SQL Server through one shared native relation identity implementation. SQL Server resolves a local database object with parameterized OBJECT_ID and QUOTENAME, requires non-system user tables and retains object_id plus native creation timestamp. Views and synonyms are not ordinary ledgers. Existing identifier validation excludes # temporary-table names; reject cross-database multi-segment relation names. PostgreSQL retains logged ordinary/partitioned table requirements and OID semantics.
- Add SQL Server native observer replacement and view rejection regression; require the replacement ledger empty and original rows preserved. No ordinary application-query overhead. Per-operation catalog proof cannot guarantee atomicity against independent concurrent DDL, nor prove identity over the whole runner yet.
- EXEC-03: committed; exact-head hosted qualification pending.

## AS-11i10 — Retain native ledger relation identity throughout runner ownership

- DATA/CORE: bind a single mutable native relation witness to the immutable owned repository for the entire PostgreSQL/SQL Server runner operation; subsequent ledger calls must retain the first resolved physical identity instead of creating a new witness. Standalone repository operations still obtain their own witness. Intentional authorized fresh reset explicitly rebinds only after reset and original namespace/lease checks complete.
- Native PostgreSQL regression replaces the ledger inside a migration callback after prior inventory reads, requires rejection and transactional restoration of the original ledger, then reruns successfully with the same runner. No application-query overhead.
- Scope: identity comparison across operations, not an atomic metadata lock against an independent DDL session in the remaining proof-to-use window. MySQL-family stable identity, SQLite attachment identity and pool hygiene remain open. EXEC-03: committed; exact-head hosted qualification pending.

## AS-11i10r1 — Mandatory analyzer contract remediation

- Incoming `a8b37d28037b9dbf9c55ce7f05a4a1e9b1852dcc` [Security & Standards 49126243776](https://github.com/infocyph/DBLayer/actions/runs/49126243776): all six QA, three benchmarks, preparation, clean installation and Documentation passed. Three analysis jobs failed. Inspected PHP 8.6: one PHPStan always-true closure condition, one Psalm missing exception contract, nine Psalm SQL-taint traces from the qualified MySQL-family fixture through the compiler's raw table-string fallback.
- TYPE: declare the driver resolution exception contract and use explicit shared mutable state for the two-phase runner replacement regression. The fixture still exercises both replacement and successful reuse; no expected-failure marker.
- Remaining nine taint traces require structured FROM/raw-source separation rather than suppression or removal of qualified native coverage. EXEC-03: committed; exact-head hosted qualification pending.

## AS-11i10r2 — Separate structured table identifiers from explicit raw FROM sources

- SEC/CORE: stop treating parenthesized or whitespace-containing table strings as implicit raw SQL in the structured table compiler. Plain table names are validated and quoted by component; explicit legacy simple aliases retain quoted alias output. Builder string fromSub keeps its dedicated raw source and alias, with binding order preserved. Payloads carry raw source independently through clones and infer raw provenance, rejecting mixed source shapes or mutation use. SQL Server rejects derived-source lock hints consistently.
- Tests: direct structured payload injection-shaped table strings are rejected for SELECT and DELETE, raw SELECT sources preserve bindings, raw provenance and clone limits, and normal prefixed tables retain physical names. Existing builder API remains; direct payload callers formerly embedding raw SQL in table must use explicit rawSource and tableAlias. No analyzer annotation, no suppression, no disabled scanner.
- EXEC-03: committed; exact-head hosted analysis and QA pending. Compiler raw-source compatibility, complexity and all taint traces require verification before closure.

## AS-11i11 — SQLite native attachment mapping ownership

- DATA/CORE: capture and compare the ordered permanent SQLite attachment names and native file paths through pragma_database_list, excluding the lazy temp namespace. Compare before and after ledger execution and at existing runner boundaries; keep physical writer and native target-kind checks. Existing attached ledgers remain explicitly qualified.
- Native regressions add an attachment during an executing observer and redirect an existing attached ledger to a different database file under the same alias. Require rejection and preservation of original/replacement ledger data. Update migration documentation.
- Limitation: identical detach/reattach metadata (same file path or indistinguishable memory databases) is not a portable identity certificate; no claim of atomic concurrent DDL ownership. EXEC-03: committed; exact-head qualification pending.

## AS-11i11r1 — Close structured identifier alias taint path and analyzer complexity

- Incoming `017bdd0f7ba915c949baf51bfa947acb6d74388f` [Security & Standards 49127388020](https://github.com/infocyph/DBLayer/actions/runs/49127388020): three analysis failures, PHP 8.6 lowest QA failed (log does not expose a usable diagnostic at inspection), remaining QA still running; all benchmarks, clean install and Documentation passed. PHP 8.6 analysis: three PHPStan findings (builder/payload complexity and fixture condition), 18 Psalm findings (17 taint traces through the legacy inline alias dispatch, one redundant fixture condition).
- SEC: remove the legacy inline table-string alias fallback entirely. Structured table names require plain qualified identifiers; aliases use the existing explicit tableAlias/as API. Retain validated component quoting and explicit rawSource support. No raw fallback, taint annotation or scanner changes.
- STRUCT/TYPE: extract CTE payload compilation and source-shape validation into existing dedicated components; use an iterator of explicit test phases rather than statically inferred constant state. Exact-head hosted qualification pending; QA failure reason still to be inspected.

## AS-09h1 — Fail closed on pooled native session baseline drift

- Incoming AS-11i11 PHP 8.6 lowest QA setup failure was curl HTTP 403/exit 22, not a reported test failure; PHP 8.4 lowest, PHP 8.5 stable and PHP 8.6 stable QA passed. Existing workflow retry via successor head; no tests disabled.
- DATA/CORE: capture selected native session settings when a pool-owned physical writer or reader opens, before exposure via after-connect hooks (reader after native read policy). Compare at reuse before existing constraint repair and timeout reset; discard on changed or unreadable native settings, active native transactions or missing ownership baseline. WeakMap does not retain discarded native handles; ordinary nonpool connections allocate no baseline and no per-query native inspection.
- MySQL-family: selected DB, autocommit, isolation, read-only, SQL mode and time zone. PostgreSQL: current/session role, namespace and transaction defaults/time zone. SQL Server: database/schema/user/login, session options and isolation. SQLite/custom retain existing restoration with active native transaction check. No arbitrary RESET/COMMIT or global server setting changes.
- Native regression changes each network writer's session and requires wrapper/handle replacement and usable next checkout. Remaining: reader-specific regressions, native persistence/proxy policy, temporary objects, untracked settings and advisory locks. No universal session sanitation claim. EXEC-03: committed; exact-head CI pending.

## AS-09h1r1 — Restore single pool ownership hook and mandatory Rector compliance

- Incoming `08a166d1270bea27b055715806256119f013a1bb` [Security & Standards 49128161771](https://github.com/infocyph/DBLayer/actions/runs/49128161771): all three analysis and six QA jobs failed, one benchmark failed and two were cancelled; clean install and Documentation passed. Inspected PHP 8.6 analysis/QA identify fatal duplicate markPoolManaged across ConnectionStreaming and ConnectionInternals, and QA also identifies one ReadOnlyClassRector finding. PHPStan could not load Connection; Psalm passed but cannot establish runtime readiness.
- CORE: preserve the existing streaming-owned pool lifecycle hook, initialize the session baseline there, and remove the duplicate method. Both stream lease fencing and native session comparison remain active. Use readonly class for the baseline's immutable WeakMap reference.
- EXEC-03: committed; exact-head analysis, benchmarks and native QA required. No gates disabled.

## AS-09h2 — Reject stacked PDO persistence and qualify reader isolation

- CORE: reject explicit native persistent PDO configuration at pool registration, including individual read/write endpoint fragments and PDO persistence options. Do so before altering existing pool ownership or opening a handle. Native persistence would undermine discard semantics; direct nonpooled connection configuration remains unchanged. External ODBC/proxy pooling still requires deployment qualification.
- EXEC-03: add registration tests for both configuration forms and endpoint overrides, preserving existing pool configuration on rejection. Native MySQL/MariaDB/PostgreSQL regression exercises independent reader handles, drift-triggered discard and reader-transaction-triggered discard. SQL Server reader-specific topology qualification remains open.
- STYLE: correct import ordering in streaming trait. Prior remediation head's mandatory CI still running at inspection; this batch has no exact-head evidence yet.

## AS-09h2r1 — Qualify pool configuration fixture types

- Incoming `d3214f73e1e316eccdfc8e60f345c37d9879495c` [Security & Standards 49129063488](https://github.com/infocyph/DBLayer/actions/runs/49129063488): all six QA, all three benchmarks, preparation, clean install and Documentation passed. All three analysis jobs failed on one PHPStan argument.type diagnostic in the persistence fixture; Psalm passed.
- TYPE: construct typed configuration from scalar dataset axes rather than an unconstrained override array. Expand coverage to both persistence forms at all three endpoint categories. Preserve rejection and existing pool availability assertions.
- EXEC-03: committed; exact-head qualification pending. AS-09h1/h2 native writer/reader regressions passed on incoming head.

## AS-09h3 — Fence observable PostgreSQL and SQLite session-local state

- DATA/CORE: augment native pool session baselines with PostgreSQL session advisory-lock and own temporary-relation counts. Reject any nonzero residue rather than releasing caller locks or dropping objects. SQLite requires no temporary schema objects and compares ordered permanent attachment names/paths plus query_only state. Native inspection remains limited to pool connect/release, with no new ordinary-query overhead.
- EXEC-03: add three SQLite and two PostgreSQL regression cases requiring wrapper and physical handle replacement. Preserve previously verified constraint repair and reader transaction protections.
- Remaining boundaries: MySQL-family and SQL Server session-local object/lock detection, externally pooled sessions, arbitrary untracked native settings, and indistinguishable SQLite attachment replacement. Discarding a private in-memory SQLite database loses its data; document this deliberate safety tradeoff. No claim that retained external PDO references are forcibly destroyed.
- Exact-head hosted qualification pending.

## AS-09h4 — MariaDB session-local temporary table fencing

- Exact incoming `73ad0ae4a55a0c18321a9637b87eaf33619631ca` [Security & Standards 49129908202](https://github.com/infocyph/DBLayer/actions/runs/49129908202) passed all six QA, three analysis, three benchmarks, preparation and clean install; [Documentation 49129907976](https://github.com/infocyph/DBLayer/actions/runs/49129907976) passed. AS-09h1–h3 qualified without skips or analyzer findings.
- DATA/CORE: reuse the MariaDB native session-local TEMPORARY catalog evidence already qualified in AS-07u5f2, across all visible databases. Require zero temporary table residue at pool connection establishment and release, without dropping caller-owned objects. Native regression holds an external reference to the discarded handle and verifies a distinct clean checkout.
- MySQL and SQL Server do not inherit this MariaDB-specific catalog assumption. Their temporary-object detection and MySQL-family/SQL Server advisory locks remain explicitly outside this guarantee. EXEC-03: committed; exact-head qualification pending.

## AS-09h5 — Include native backend identity in network pool baseline

- CORE: include CONNECTION_ID(), pg_backend_pid() or @@SPID in existing network snapshots. This detects observable native backend replacement across lease boundaries even when the PDO wrapper and selected session settings are unchanged, without an additional round trip.
- EXEC-03: native four-engine positive-control regression requires clean session and backend identity reuse across leases. Does not claim globally unique backend identity, arbitrary proxy multiplexing safety or detection of a backend switch followed by restoration before the next snapshot.
- Committed; exact-head hosted qualification pending.

## AS-12c1 — SQL Server claim eligibility requires trusted constraints

- DATA: both explicit and targetless native claim proofs reject disabled OR untrusted outgoing FK/CHECK constraints. Re-enabling a constraint without validating existing data no longer qualifies a table. This is a deliberately conservative claim eligibility boundary, not a claim that successful insertion certifies the full schema.
- Extend existing native CHECK fixture to distinguish disabled, enabled-but-untrusted and trusted states. Add native FK fixture with both claim modes and successful trusted recovery. Document WITH CHECK CHECK remediation. Ordinary inserts are unchanged.
- EXEC-03: committed; exact-head hosted qualification pending.

## AS-12c2 — PostgreSQL validated constraint and policy eligibility

- DATA: require native origin session replication role, validated FK/CHECK metadata and absence of table row-level security for both PostgreSQL claim modes. Native NOT VALID constraints can enforce future writes without certifying earlier rows; reject conservatively. RLS may change visible conflicts and cannot be treated as an ordinary unfiltered uniqueness contract.
- Add native regression proving both modes reject NOT VALID FK, NOT VALID CHECK and enabled RLS even for otherwise valid input; explicit validation and policy removal restore eligibility. Document the stricter boundary without changing ordinary inserts.
- EXEC-03: committed; exact-head hosted qualification pending.

## AS-12d1 — Pin atomic claim writer and transaction ownership before execution observers

- CORE/DATA: capture physical writer, managed frame identity and observable native transaction state before SQL preparation and query-executing observer dispatch. Verify them inside the selected native execution callback before catalog eligibility or INSERT. Prevent a claim and its commit-scoped cache invalidation from silently migrating to a replacement frame or observer-created native transaction.
- EXEC-03: targeted and targetless SQLite regressions replace a managed frame or open an external native transaction during the executing observer. Require rejection before insertion, leave replacement ownership with caller, verify unchanged rows and cache and successful normal retry after explicit cleanup.
- Boundary: does not identify indistinguishable raw same-handle transaction replacement or acquire concurrent-DDL metadata locks. No change to known native outcome accounting or ordinary DML. Exact-head hosted qualification pending.

## AS-11i12: reject exhausted migration batch numbers

- Incoming head: `1a1093aaad1185f6024d29a9a5709287eaf7cf17`. TYPE/DATA: normalize aggregate metadata before arithmetic and reject PHP integer overflow with a deliberate MigrationException. SQLite regression covers the last representable number and runner rejection before schema mutation. Existing signed nontransactional marker limits remain unchanged. Addresses the open nextBatch MixedAssignment trace.
- EXEC-03: source and regression/contract changes committed; exact-head hosted qualification pending. No analyzer suppression, disabled gate or vendor patch.

## AS-08i3: preserve typed catalog comparison results

- Incoming head: `a6f5bfc7e49417ad284fc6a40401fe7e1e4ef526`. TYPE: project native FK members through a typed callback rather than dynamic array_column inference; validate original heterogeneous expectation values without assigning untyped locals. Preserve public comparison shape, validation, and existing malformed-input and named-FK regressions. Targets four open Psalm threads.
- EXEC-03: source and regression/contract changes committed; exact-head hosted qualification pending. No analyzer suppression, disabled gate or vendor patch.

## AS-07u5f9: retain native PDO option values without mixed locals

- Incoming head: `b9db850e82fd978ef67ad3348c9e60c65e02be6f`. TYPE/COMPAT: preserve actual heterogeneous PDO option values and normalized integer keys for the private MariaDB writer; remove redundant mixed local assignment, retain every existing option override and rejection. Two open Psalm diagnostics targeted; native guarded drop regressions retained.
- EXEC-03: source and regression/contract changes committed; exact-head hosted qualification pending. No analyzer suppression, disabled gate or vendor patch.

## AS-09h6: qualify native pool identity and persistence option typing

- Incoming head: `2ab52ae8580d4cda606d08422c452799c4ff8d73`. TYPE/DATA: preserve strict PDO persistence rejection and native backend identity comparison, including exact scalar type; reject a null baseline. Targets two open Psalm findings. No extra ordinary-query work.
- EXEC-03: exact-head hosted qualification pending; no suppression, disabled gate or vendor patch.

## AS-12d1r1: assert nested transaction results and reconcile tracker

- Incoming head: `d5a36de3e9ef455941a16dc9aa6e386b69264032`. TYPE/FLOW: assert inner and outer callback results directly, retain both managed nesting assertions, and avoid two mixed local assignments. Incoming 1a1093a run 49130991314 had three analysis, five QA, three benchmarks, preparation and clean install passing; last QA was running when inspected; documentation passed. Main queue now reflects later AS-08/09/11/12 work. Eleven non-outdated Psalm review threads observed before these five batches; resolution is not yet asserted.
- EXEC-03: exact-head hosted qualification pending; no suppression, disabled gate or vendor patch.

## AS-07u5f10: normalize isolated writer option keys without mixed assignment

- Incoming head: `9aef5f5658552119c64017e38576a496df1808e1`. TYPE: retain numeric PDO option filtering, integer key normalization and last-value-wins behavior without assigning a heterogeneous option directly. Targets the one remaining open Psalm thread. Incoming 9aef5f5 passed Documentation 49131830269 and Security & Standards 49131830877; the preceding five batches are verified at that revision, and ten of eleven prior review threads resolved.
- EXEC-03: exact-head hosted qualification pending; no analyzer suppression, detector changes or weakened tests.

## AS-12d2: preserve known claim outcomes across executed observers

- Incoming head: `d50f90af6b643ddd401cd831f2338f2a49077857`. CORE/DATA: executed-event exceptions now preserve known native insert/conflict outcome through the existing redacted post-execution exception contract, after commit-scoped cache invalidation and outside retry. Both SQLite claim modes cover insertion and conflict, observer invocation count, cache visibility and normal subsequent duplicate. Ordinary query observer exceptions remain unchanged.
- EXEC-03: exact-head hosted qualification pending; no analyzer suppression, detector changes or weakened tests.

## AS-12d2r1: respect isolated event listener failure contract

- Incoming head: `1d6bd381ce299a01d5cf0b41f4c2d3bfb69b0041`. CORE/COMPAT: deeper inspection of Events::invokeListener confirms listener exceptions are already captured as diagnostics and do not propagate; supersede AS-12d2's unnecessary wrapper and incorrect exception expectation. Retain positive native insert/conflict result, diagnostic, one invocation and cache assertions. The final source preserves the original execution path.
- EXEC-03: exact-head hosted qualification pending; no analyzer suppression, detector changes or weakened native assertions.

## AS-12d3: qualify native claim lock failure without query retry

- Incoming head: `1a39d59aa66f487b3716b4defa0d884646b2936e`. DATA/FLOW: independent file-backed SQLite writer holds an actual write transaction. Both claim modes with statement cache on/off must fail rather than consult custom retry policy; verify no leaked managed/native transaction, unchanged rows, successful explicit retry and subsequent duplicate. No production retry behavior changed.
- EXEC-03: exact-head hosted qualification pending; no analyzer suppression, detector changes or weakened native assertions.

## AS-12e1: qualify bounded recursive cycles across native drivers

- Incoming head: `23290b30e251e300aad6b5607f3f58b4941db5e6`. DATA/PERF: extend the existing structured, tenant-correlated recursive fixture on five engines with and without prefixes to cover depth zero, two-node cycles, self-loops and tenant isolation. Deterministic ordering includes depth. Document application-bound depth, duplicate nodes, branching growth, native limits and concurrent mutation boundaries; no new recursive framework or ordinary-query overhead.
- EXEC-03: exact-head hosted qualification pending; no analyzer suppression, detector changes or weakened native assertions.

## Completion gate

Native API and compatibility documentation, real five-engine enforcement and structural drift tests, migration recovery and pool isolation, stable/lowest supported PHP QA, zero actionable mandatory analyzer findings, unchanged release performance gates and exact-head hosted evidence. Release version remains unassigned until BC impact is assessed. No external application changes or acceptance gates.
