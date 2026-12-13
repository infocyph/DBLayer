# DBLayer — native schema integrity and portability

Date: 2026-12-13. Baseline: DBLayer 6.4, main `0ea677fe13d5c757f99fa5ac1307912b415142fe`, initial planning head `a5f7736cbaf991979733c426f9f567867ad6878c`. Status: feature implementation and whole-source structural audit complete within the documented supported contract; hosted release qualification remains. Maintainer-approved target: 6.41.0 (not 6.4.1).

## Scope and governing rules

DBLayer only. Earlier application work exposed these general database gaps; no external application schema, authentication policy, integration, dependency, consumer qualification, or handoff is in scope. All fixtures must be generic DBLayer-owned schema and data. Review overlapping [historical DBLayer feedback](https://github.com/infocyph/infbyte-app-experiment/blob/main/feedbacks/dblayer.md) for native regressions only, not external infrastructure or application remediation.

Follow [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), EXEC-01–03: rule, affected boundary, evidence and disposition. CORE-01/02: correctness, security, integrity and contracts first; framework-agnostic, simple native extensions. COMPAT-01/02: preserve public behavior unless expressly approved; no silent fallbacks or broad rewrites. TYPE/STRUCT/SEC/DATA: validate at trust boundaries, share grammar and catalog code only where equivalent, native constraints, exact key equality and authoritative transactions. PERF/REQUEST/MEM: no extra normal-query catalog I/O or unbounded traversal; maintain measured release budgets. CONFIG/OPS/OBS: verified compatible dependencies, explicit session ownership and migration recovery, redacted diagnostics. FLOW: no weakened tests or detectors, no vendor patches; hosted GitHub Actions only, retain mandatory QA, analysis and security gates; optional qualification to be restored at release gate, stable/lowest PHP 8.4/8.5/8.6, five real engines, ubuntu-latest where supported, cancel superseded runs. One logical batch = one commit including tracker; 50+ files/findings where coherent, not artificial. Record exact-head evidence, no auto-merge, tag or publication.

## Final acceptance and closure ledger

Historical implementation log and original detailed acceptance criteria are preserved in [the previous tracker at 59ec242](https://github.com/infocyph/DBLayer/blob/59ec24271a111dbc0187f244601b7230009bd2b7/docs/plans/dblayer-auth-schema-foundations.md); this file supersedes its stale pending labels. The original DBL-AUTH and AS IDs are retained in the disposition table. No speculative new backlog. A closure with a boundary is a decision about the supported native contract, not proof of a feature outside that contract.

### Verified implementation

Exact implementation revision `2534b028226a18f837c2544cacc759d966d7a050` passed [Security & Standards 49134731904](https://github.com/infocyph/DBLayer/actions/runs/49134731904) and [Documentation 49134731674](https://github.com/infocyph/DBLayer/actions/runs/49134731674). All six QA and three analysis jobs, standard benchmarks and clean installation are covered by the mandatory workflow. Zero unresolved PR review threads at reconciliation. Subsequent `59ec242` changed the tracker only.

V01–V13 remain verified as recorded in the archived tracker. Q01–Q04 are now closed by the green exact implementation revision: MariaDB option typing, observer isolation, native claim no-replay under contention, and bounded recursive cycles. AS-12d2 was superseded by AS-12d2r1, not counted twice.

### Original scope disposition

| ID | Original scope | Disposition | Evidence / explicit boundary |
| --- | --- | --- | --- |
| R01 | AS-01; DBL-AUTH-04a/b/g,12,13 | Closed with native boundaries | AS-01a–j, AS-07u5d2–d3 and namespace regressions. Legacy prefix-leading and qualified names denote physical targets; explicit names resolve catalog-wide collisions; no automatic renaming or inferred custom constraint names. |
| R02 | AS-02; DBL-AUTH-04c | Closed | AS-02a–f compiler validation, native composite FK/cascade regression on five engines. ALTER references native existing columns and native engine checks; SQLite rejects unsupported additions. |
| R03 | AS-03/04; DBL-AUTH-01 | Closed | AS-03a–d/04a–j; native named CHECK write/UNKNOWN, add existing-row validation, drop, nullable alteration, trusted/disabled claim controls and SQLite guarded rollback. Default and enum rules remain native; no independent portable expression evaluator. |
| R04 | AS-05; DBL-AUTH-02 | Closed with native boundaries | AS-05a–b indexed case-sensitive native collation on five engines. Padding, Unicode normalization, NUL and exact character comparison are deliberately engine-specific; length-qualified binary contract for exact keys. |
| R05 | AS-06; DBL-AUTH-06 | Closed with native boundaries | AS-06a–f; stored octets, oversized length-qualified writes, unique keys, composite FK and cascade on five engines. No universal index byte limit, PDO return representation or strict overflow guarantee under permissive server settings. |
| R06 | AS-07; DBL-AUTH-03,07,08,14 | Closed with native boundaries | AS-07a–u5f10; pinned authoritative writer reads, native descriptors and namespace resolution, table/view distinction, SQLite lexing and guarded drops. Multi-call catalogs require quiescent schema; unknown metadata does not certify absence. |
| R07 | AS-08; DBL-AUTH-03,11 | Closed with native boundaries | AS-08a–i3; ordered subset drift comparison, unknown and malformed expectations rejected or reported. Exact native CHECK text, not semantic expression equivalence. Index expression, collation, direction and FK deferrability/MATCH are not certified by simple subset APIs. |
| R08 | AS-09; DBL-AUTH-04d | Closed with operating restriction | AS-09a–h6; verified enforcement, native session drift and MariaDB temporary table fencing. No unqualified guarantee for MySQL temp tables or family advisory locks. Session-local/raw workloads require dedicated nonpooled connections unless caller explicitly cleans and verifies state. |
| R09 | AS-09; DBL-AUTH-04d | Closed with operating restriction | AS-09a–h6; SQL Server baseline/backend identity, persistent PDO prohibition, common pool ownership. Temp objects/application locks and external HA topology require dedicated connections or deployment qualification; no arbitrary native reset guarantee. |
| R10 | AS-11; DBL-AUTH-04e | Closed within supported contract | Durable interrupted markers and operator recovery verified AS-11a–i12. Optional explicit read-only structural proof closure now executes under writer/lease ownership before either recovery transition; false/exception retains marker, ownership rechecked. Existing attestation API preserved for compatibility; no universal automatic proof. Six hosted Pest matrix runs passed at c7165f5; see R10 closure evidence below. |
| R11 | AS-10; DBL-AUTH-04f,10,16 | Closed with operating restriction | AS-10a–f/p1–p3; exact dedicated reset namespace, authorization, visible incoming dependency rejection, original writer/restoration and cache invalidation. Arbitrary selected-table reset remains out of supported contract: use explicit authorized migrations, no inferred ownership. |
| R12 | AS-12; DBL-AUTH-05,15 | Closed | AS-12a1–d3; five-engine contention/process winner regressions, strict native eligibility, writer/frame fencing, nonreplay and known native result/cache isolation; uncertain commit remains explicit reconciliation, not automatic retry. |
| R13 | AS-12; DBL-AUTH-05,09 | Closed with operating restriction | AS-12a–e1; native independent writer contention and bounded cyclic recursive CTE with tenant/prefix isolation. No portable cycle prevention or graph consistency from recursion alone; application must serialize graph writes using native lock/transaction policy. |
| R14 | AS-13 | Closed within supported contract | Existing green five-engine SchemaMigrationIntegrationTest, PinnedSchemaReadIntegrationTest, SchemaResetDependenciesIntegrationTest, MigrationEdgeCasesIntegrationTest, LockingIntegrationTest, AdvancedQueryFeaturesIntegrationTest, transaction/cache/pool regressions constitute integrated library qualification. No new duplicate harness. |
| R15 | AS-00/14 | Audit performed; documentation verification pending | Whole-source structural pass, eleven remediation batches A01–A11 and 6.41 documentation synchronization A12. Maintainer approved 6.41.0; exact-head documentation and qualification evidence pending. |
| R16 | AS-15 | Open final gate | Original PR workflow triggers restored; verify all mandatory plus Native Transport, Release Performance, Downstream Smoke at exact candidate. No thresholds relaxed; no auto merge/tag/publication. |

### Current counts

- 17 implementation milestones verified (V01–V13 and Q01–Q04).
- 14 of 16 residual acceptance items closed (R01–R14); closures with restrictions are supported-contract dispositions, not additional code.
- 2 residual items open: R15 (audit performed; documentation verification pending), R16 (exact-head qualification). R10 is closed using hosted functional and analyzer evidence; final exact-head requalification remains R16.
- Reconciliation itself added no feature; R10 subsequently added the bounded recovery proof path. No hidden native fallback, analyzer suppression or test weakening.

### Release workflow restoration

AS-15/R16: restored the exact original pull_request triggers for Native Transport, Release Performance and Downstream Smoke (main/master), retaining manual dispatch, concurrency cancellation and unchanged jobs/thresholds. Candidate qualification is pending, not closed.

### Final compatibility and PHPForge review (R15)

Compared baseline `0ea677f` against `1c44d8386135d9e853f6b1d11ed5f1ab47fe3fe5`: 109 changed files before this documentation commit. Reviewed public declarations in SchemaManager, Blueprint, ColumnDefinition, QueryBuilder, ConnectionConfig and MigrationRunner against baseline. Existing signatures retained or extended with optional parameters in these APIs; behavior changes are nevertheless material. Composer PHP floor and production/dev dependency ranges unchanged. A new upgrade guide documents structured alias rejection, SQLite lock rejection, enforcement/pooling restrictions, table/view distinction, generated names, reset and claim eligibility, plus recovery. The initial recommendation was 7.0.0 because of intentional compatibility breaks. Maintainer selected 6.41.0 within the 6.x architectural generation; the upgrade guide explicitly records behavior changes.

PHPForge review disposition (current engineering principles):

| Section | Evidence and disposition |
| --- | --- |
| Core | Native integrity contracts, supported scope and explicit failure paths; no feature duplication or external application work. |
| Tooling/workflow | Hosted stable/lowest QA, analyzers, docs, restored optional workflows; latest candidate runs pending. |
| Performance | Native metadata checks limited to explicit inspection/claim, schema/migration and pool lifecycle boundaries; no new ordinary-query catalog reads. Exact release workload and soak remain R16. |
| Runtime/public contracts | PHP 8.4 floor, additive signatures and explicit behavior breaks; upgrade guide, 6.41.0 version approved. |
| Types/control flow | Structured validation, bounded inputs, fail-closed metadata, typed analyzer evidence at green ancestor; candidate analyzer checks pending. |
| Classes/abstraction | Whole-source structural scan and A01–A06 consolidation completed; retained native responsibilities documented below; exact-head analyzer evidence pending. |
| Request/data loading | Preserve structured payloads, bound values, streaming ownership, cache bypass for locks. |
| Collections/memory | Bounded scanner and traversal contracts, no unbounded recursive guarantee; exact worker soak R16. |
| Security | Validated identifier dataflow, no new raw fallback, verified trust/enforcement and destructive authorization. |
| DB/I/O/cache | Native constraint qualification, pinned writer/transaction state, rollback/commit-aware cache invalidation, explicit uncertain outcomes. |
| Events/observability | Observer isolation, native result accounting, redacted native failure metadata. |
| Dependencies/configuration | Existing dependency ranges, current SQLite CI-only provisioning, explicit session and PDO configuration. |
| Processes/operations | Durable interruption markers, leases, dedicated session restrictions, restored release workflows. |

The initial public compatibility review was risk-based. The subsequent R15 structural pass covers every production PHP source file, with detailed inspection of new and affected implementations. This is not an exhaustive manual proof of every unchanged execution path. R16 owns exact-head hosted runtime, analyzer and performance qualification.

### R15 audit A01 — transaction ownership lifetime

Incoming `0a6e944aa0344b27f674ae008aa62f29046616a5`: Native Transport 49136078542 failed only the encrypted SQL Server uncertain COMMIT probe (five other native jobs passed). The independent observer verified the durable committed data; a secondary PDO_SQLSRV destruction exception escaped at TransactionManager::execute after the original TransactionException. The newly retained local writer in Transaction::execute/beginOwned outlived guarded disconnect. Remove redundant strong writer retention and use the unique owned frame token plus the Transaction's existing writer property, which changes only on new top-level ownership and is cleared with the tokens. Keep savepoint writer pinning, callback ownership and no-replay semantics. Existing real encrypted transport probe remains unchanged and must pass; root-cause hypothesis requires hosted confirmation. Also remove two unused closure parameters in false-proof test cases (open Psalm review findings). No suppression or threshold changes.

### R15 audit A02 — schema structure consolidation

STRUCT-02/05/07/11: use the existing TablePrefixMapper for schema grammar and manager rather than maintaining three equivalent physical-name policies. Compile each ALTER command with one resolved physical name and direct dialect calls; remove four pass-through private methods and the single-use schema read wrapper. Retain upfront identifier wrapping/validation, native dialect boundaries and guarded destructive execution. Move the single-owner internal SchemaConstraintDropTargets mapping into SchemaManager, selecting supported kinds once without MariaDB's extra filtered array. Remove the now-unneeded type/file. Existing five-driver grammar and native guarded-drop regression suite remains mandatory; exact-head qualification pending.

### R15 audit A03 — reduce repeated nonreplay and hot-path bookkeeping

STRUCT-05/07/11, PERF/OBS: reuse the existing nonreplay native failure accounting for four schema/ledger execution catch paths and existing locking paths; preserves the exact stats, recorder and wrapped native failure contract. Remove unused PostgreSQL cursor declaration result array (the typed state already owns writer and transaction lifetime), and read the managed frame once for its two writer assertions. Retain PostgresCursorState because cleanup must access the typed mutable state even if later observation fails. Remove single-use private pass-through wrappers for Repository findMany batch size and Logger PSR level lookup without touching public compatibility APIs. Hosted verification and matched performance remain pending.

### R15 audit A04 — consolidate native guard orchestration and SQLite FK declarations

STRUCT-02/04/05/08: SchemaWriterTransaction now owns the common guarded statement loop used by PostgreSQL, SQL Server and SQLite, including writer/frame checks before the proof and again after a proof that can execute SQL/observers. Non-target statements no longer perform identical back-to-back assertions. Native lock SQL, isolation rules, target-kind proof and rollback behavior remain backend-specific. Merge SQLite FK declaration parsing and its name-correlation algorithm into one internal owner; remove SQLiteForeignKeyNames. Preserve bidirectional ambiguity checks and native row ordering. Existing five-engine guard/catalog regressions remain unchanged; exact-head CI pending.

### R15 audit A05 — mandatory complexity remediation

A03 Security & Standards 49136992469: all three standard benchmarks and clean install passed, all three analysis jobs failed only PHPStan cognitive complexity for declarePostgresStreamCursor (14/12); Psalm passed. Native Transport 49136992075, Downstream Smoke 49136992051 and Documentation 49136992142 passed. Consolidate the exact same paired selected/current writer checks in the existing LockingReadScope, shared by materialized and PostgreSQL cursor reads. Nullsafe dispatch restores the original declaration control-flow shape, captures frame identity once, and preserves both ownership assertions. Explicit void preparation closures and conventional method ordering in A04 guard/declaration owners. No analyzer limits or tests changed. Exact-head verification pending.

### R15 audit A06 — shared catalog value validation

STRUCT-04/05/08, TYPE/DATA: consolidate six repeated nullable flag/string methods across four independent catalog readers into one internal scalar boundary. Strictly preserve explicit null vs missing, numeric-string vs integer flags and rejection of malformed values. Add direct negative and positive contract tests. This one new internal helper is justified by actual reuse across four independent owners; it replaces six copies, not an abstraction for its own sake. Also remove per-primary-column temporary array boxing in SchemaIndexCatalog. No public API or normal-query I/O changes. Exact-head qualification pending.

### R15 whole-source audit disposition

- Scanned all 207 production PHP files at `d3cad12` (47,191 line entries, including terminal empty entries) for declaration/ownership structure, trivial single-use delegation, source size and TODO/FIXME/HACK markers. Inspected native writer/frame lifetimes, cursors, claims, pool guards, migration ledger and proof ownership, backend guarded DDL, catalog readers, SQLite lexical and FK declarations, schema predicates/storage and affected compiler/query paths in detail. Reconciled the new production types against the baseline.
- A01–A06 versus incoming `0a6e944`: 22 production paths changed, +258/-395 lines (net -137); two internal files removed, one reused validation helper introduced, net production PHP file count 207 → 206. Added focused catalog validation tests. The six commits are `d3cad12`, `7ec01b7`, `6859971`, `11af7bc`, `93f1623`, `f937567`. No speculative new capabilities or public API removals.
- Retain meaningful distinct native ownership, isolation, cursor cleanup, session identity, recovery marker and parser boundaries. Retain named retry/deadlock/formatting policies and actual identifier validation, rather than flattening all small methods. Do not split existing public facades purely by line count or consolidate unrelated dialect semantics. The new shared scalar helper replaces six duplicate methods in four catalog owners.
- A01's original SQL Server encrypted uncertain-COMMIT failure is resolved on its hosted Native Transport run 49136468448 and subsequent A02/A03 transport runs. All A01 analyzers and three standard benchmarks passed; A03 exposed one PHPStan complexity regression, addressed by A05 without changing limits. The full A06 candidate remains subject to hosted verification. Intermediate canceled jobs do not constitute a pass.
- Structural review/remediation is performed; no additional speculative audit backlog. R15 remains pending documentation qualification; maintainer approved 6.41.0. No throughput improvement is asserted without the matched R16 release-performance evidence.

### R15 audit A07 — PHPForge test boundary compliance

Rechecked the current PHPForge engineering principles (blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`), including STRUCT-02–13, TYPE-01/02, FLOW-02/04/08/10, PERF-03/06/07, MEM-07–09, DATA-01/02 and OBS-01/02. A06 Security & Standards 49137445120 analysis on PHP 8.4 passed PHPStan but Psalm reported internal-class/method access from the new test's root namespace. Match the existing SQLite scanner unit test's Infocyph test namespace; keep the production catalog helper internal and all assertions intact. No suppressions. The candidate is still pending hosted qualification; no speculative performance gain claimed.

### R15 audit A08 — exact-head formatting remediation

Incoming `c7165f5ab07e29b4881bd592be0de32da5a9ece3`: Security & Standards 49137772823 passed all three PHPStan/Psalm jobs, standard benchmarks and clean install; six QA jobs failed. PHP 8.6 stable QA confirmed Pest and all other listed checks passed; Pint reported four style issues. Correct blank-line placement, method ordering and duplicate blank line in ConnectionSchemaOperations, MigrationRunner, SchemaForeignKeyCatalog and SchemaManager. No behavior, test or detector changes. Documentation, Native Transport and Downstream Smoke passed; Release Performance remained running at inspection.

### R15 audit A09 — MySQL-family typed constraint execution

MySQL and MariaDB are intentionally excluded from the transaction-owned executor because their native DDL implicitly commits. MySQL DROP CHECK, DROP FOREIGN KEY and DROP PRIMARY KEY (and MariaDB native FK/PK removal) already distinguish constraint kinds. Route their ALTER batches through the existing pinned nonreplay statement executor instead of the general retry path, verifying unqualified database identity directly on the original writer after executing observers; retain offline pretend for native typed commands. MariaDB generic DROP CONSTRAINT for CHECK remains standalone on its isolated same-backend locked session. Share the native database namespace probe with that existing guard, without introducing a new class. Extend the independent-writer contention test to MySQL and assert no caller retry-policy consultation on all four network guards. Native implicit commits, temporary-table resolution and external concurrent schema changes do not become transactional or globally serialized. Exact-head hosted qualification pending.

### R15 audit A10 — MySQL-family namespace regression and allocation cleanup

Exercise an executing observer changing the actual selected database between statement preparation and native primary-key removal on MySQL and MariaDB. Require rejection before mutation, restore the original namespace, verify the key is retained, then qualify successful explicit removal. Reuse the one namespace assertion closure for the full native ALTER batch rather than allocate it per statement. R15/A09 and A10 are one supported-contract hardening item, not two new acceptance requirements. Exact-head hosted verification pending.

### R15 audit A11 — native ALTER analyzer remediation

Incoming `422be869c0474a8b11e473c6e5e774e31d9be6ea`: Documentation 49138802421, Native Transport 49138802426, Downstream Smoke 49138802476, clean install and all three standard benchmarks passed. All three analysis jobs failed on two findings: executeMySqlFamilyAlter cognitive complexity 14/12 and tainted SQL in the test's dynamic namespace restoration. Separate the MariaDB generic CHECK dispatch at the existing backend selection boundary; ordinary native typed execution retains namespace proof, pretend, writer pinning and nonreplay. Restore the regression fixture using the existing configured writer reconnect instead of constructing dynamic USE SQL; assert actual restored database and unchanged primary key. No analyzer suppression, test weakening or new production types. QA and Release Performance were still running at inspection.

### R10 acceptance closure

At `c7165f5ab07e29b4881bd592be0de32da5a9ece3`, [Security & Standards 49137772823](https://github.com/infocyph/DBLayer/actions/runs/49137772823) passed PHPStan and Psalm on PHP 8.4/8.5/8.6 and all six Pest QA invocations (job IDs 151155535061, 151155535063, 151155535067, 151155535073, 151155535083, 151155535170). Each of the six QA jobs failed Pint, not Pest. MigrationEdgeCasesIntegrationTest contains explicit failed-proof marker retention and successful proof for interrupted MySQL apply (both outcomes) and MySQL/MariaDB rollback (both outcomes). This closes the supported R10 recovery contract using the existing suite, not a claim of complete workflow success or universal structural proof. Final exact-head rerun remains R16. No migration recovery production change since that functional evidence except method ordering.

### R15/A12 — 6.41 documentation and release preparation

Maintainer explicitly selected 6.41.0, not 6.4.1. Synchronize README feature/upgrade summary, guide navigation, upgrade notes, schema lifecycle and recovery, SQLite configuration and installation, pool/runtime architecture and API references, and example integration versions. Correct the misleading all-engine ALTER FK restriction and obsolete enforcement-development statement. All 34 RST pages plus README/example README were checked for relevant stale claims; historical upgrade notes retain their original release context. No production code, dependency, performance threshold or workflow changes. Incoming `7987e28cd399857e6ea533179700db4b11c290cd` had Security & Standards 49139285174, Documentation 49139284842, Native Transport 49139284774 and Downstream Smoke 49139284796 green; Release Performance 49139284812 in progress. This requested documentation commit supersedes the incoming qualification under existing concurrency; exact-head verification required.

Release cleanup: retain this tracker until R15/R16 are verified, then remove it as the sole identified temporary planning file, preserving history in Git. Regression tests, examples, CI/benchmark tooling and upgrade documentation are not temporary merely because their names reference an earlier plan or audit. Requalify the resulting release candidate; no merge, tag or publication.

### R16/P01 — common compiler path reduction

Incoming `b1c0c711974d8144837f4ac879f9b7a2e1364727` passed Security & Standards, Documentation, Native Transport and Downstream Smoke. Release Performance 49140770704 failed twice: job 151164946310 paired regressions 2.21843/1.01626/1.23159%; job 151172549393 -3.24951/1.53539/11.28541% at concurrency 1/2/4. Both sustained soaks passed. Previous `7987e28` fully passed, with identical production source before documentation synchronization. Logical queries per successful request remained ~8.09; worker CPU per successful request rose ~1–3% in both failures, while hosted throughput varied substantially. Do not assume the result is solely noise or claim a root cause without qualification.

PHPForge `c1f68be02b22a4d3377b7be91f563b12e7f68955`: EXEC-01–03 scoped evidence; CORE-01 correctness first; FLOW-02 unchanged thresholds/scan/tests; PERF-03/06/07 matched host evidence, eliminate redundant common-path work; MEM-07/09 avoid temporary arrays; TYPE/SEC retain validation at compiler boundaries; DATA-01 no query/ownership changes. Optimize the frequent unqualified table and column wrapping paths: validate the input once and revalidate only a changed mapped identifier, avoid splitting/mapping/joining a single identifier, preserve delimiter escaping and qualified wildcard semantics; avoid projection mapping for default wildcard; skip source validation dispatch only when all three optional source/alias fields are absent (no source invariant applies). No cache, dependency, workflow or new production type. Test delimiter escaping, distinct wildcard, prefixed wildcard and qualified source; existing malformed payload/raw provenance tests remain. Source inspection complete, hosted validation and measured effect pending. R15 accepted per PR evidence, R16 remains open. Retain tracker until full qualification; do not retry unchanged failing runs repeatedly.

### Final completion policy

R10 is closed using the hosted functional and analyzer evidence; operator attestation remains a separate compatibility contract. R15 must record actual BC findings and PHPForge audit disposition. R16 is closed only after exact-head hosted qualification; do not claim release ready based on the previous green implementation revision alone. No automatic merge, tagging or publication. Do not reopen closed items absent an actionable defect or explicit change to the supported contract.
