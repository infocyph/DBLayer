# DBLayer — native schema integrity and portability

Date: 2026-12-13. Baseline: DBLayer 6.4, main `0ea677fe13d5c757f99fa5ac1307912b415142fe`, initial planning head `a5f7736cbaf991979733c426f9f567867ad6878c`. Status: feature implementation complete within the documented supported contract; final release qualification and two explicit acceptance decisions remain. No release version assigned.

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
| R10 | AS-11; DBL-AUTH-04e | Decision required | Durable interrupted apply/down markers and explicit operator recovery verified AS-11a–i12. Original acceptance asked for structural proof before adoption; operator inspection is required but not mechanically enforced. Accept attestation contract or require a separate verified recovery API; do not silently equate authorization with proof. |
| R11 | AS-10; DBL-AUTH-04f,10,16 | Closed with operating restriction | AS-10a–f/p1–p3; exact dedicated reset namespace, authorization, visible incoming dependency rejection, original writer/restoration and cache invalidation. Arbitrary selected-table reset remains out of supported contract: use explicit authorized migrations, no inferred ownership. |
| R12 | AS-12; DBL-AUTH-05,15 | Closed | AS-12a1–d3; five-engine contention/process winner regressions, strict native eligibility, writer/frame fencing, nonreplay and known native result/cache isolation; uncertain commit remains explicit reconciliation, not automatic retry. |
| R13 | AS-12; DBL-AUTH-05,09 | Closed with operating restriction | AS-12a–e1; native independent writer contention and bounded cyclic recursive CTE with tenant/prefix isolation. No portable cycle prevention or graph consistency from recursion alone; application must serialize graph writes using native lock/transaction policy. |
| R14 | AS-13 | Closed within supported contract | Existing green five-engine SchemaMigrationIntegrationTest, PinnedSchemaReadIntegrationTest, SchemaResetDependenciesIntegrationTest, MigrationEdgeCasesIntegrationTest, LockingIntegrationTest, AdvancedQueryFeaturesIntegrationTest, transaction/cache/pool regressions constitute integrated library qualification. No new duplicate harness. |
| R15 | AS-00/14 | Open final gate | Final PHPForge rule-by-rule and BC review of the complete candidate, not merely green tools. Existing analyzer/QA/docs evidence is green; no exhaustive full-source sign-off claimed. Decide release version only after BC review. |
| R16 | AS-15 | Open final gate | Original PR workflow triggers restored; verify all mandatory plus Native Transport, Release Performance, Downstream Smoke at exact candidate. No thresholds relaxed; no auto merge/tag/publication. |

### Current counts

- 17 implementation milestones verified (V01–V13 and Q01–Q04).
- 13 of 16 residual acceptance items closed (R01–R09, R11–R14); closures with restrictions are supported-contract dispositions, not additional code.
- 3 residual items open: R10 (recovery proof decision), R15 (final audit/version assessment), R16 (exact-head qualification).
- No new feature implementation claimed in this reconciliation. No hidden native fallback, analyzer suppression or test weakening.

### Release workflow restoration

AS-15/R16: restored the exact original pull_request triggers for Native Transport, Release Performance and Downstream Smoke (main/master), retaining manual dispatch, concurrency cancellation and unchanged jobs/thresholds. Candidate qualification is pending, not closed.

### Final completion policy

R10 requires maintainer acceptance of the existing explicit operator verification contract or a bounded implementation of structural proof, before final release approval. R15 must record actual BC findings and PHPForge audit disposition. R16 is closed only after exact-head hosted qualification; do not claim release ready based on the previous green implementation revision alone. No automatic merge, tagging or publication. Do not reopen closed items absent an actionable defect or explicit change to the supported contract.
