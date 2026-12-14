# DBLayer 7.0 — master modernization plan and execution tracker

Status: **PLANNED — plan only; implementation not started on this branch.**
Target: 7.0 major release; no tag, merge, release or version bump authorized by this planning commit.
Repository: infocyph/DBLayer exclusively. Branch: `feature/dblayer-7`.
Base: `main` commit `01a1038e558d1c6469c8d71b3f966af710619ac0` (PR #45 merged).
Engineering authority: [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), reviewed blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`. Recheck current authoritative rules and repository instructions before each implementation phase; record revision and rule dispositions, do not silently weaken rules.

## 1. Objective and immutable project constraints

Build a comprehensive, framework-agnostic PHP database infrastructure library: feature-rich, resource-light, fast, secure, predictable and maintainable. Compete with Illuminate Query Builder on useful SQL coverage and Doctrine DBAL on practical abstraction, with native semantic verification and explicit production execution as differentiators. These are aspirations, not proven superlatives. Do not claim fastest, most secure or most feature-rich without reproducible comparative evidence and clearly defined scope. No Eloquent, Doctrine ORM, active-record expansion, identity map, unit of work, proxy entities, implicit relation queries or automatic object graph persistence.

- Correctness, security, authorization, integrity and operational stability are non-negotiable; explicit contracts and applicable specific PHPForge rules precede measured sustained successful RPM (CORE-01). Optimize speed first within hard resource/capacity limits; scale safely. When throughput is equivalent, prefer lower CPU/memory/I/O, complexity and operating cost. Do not trade safety for throughput or throughput for cosmetic source reduction.
- **Dependency freeze:** preserve exact Composer dependency declarations and constraints in require, require-dev and suggest, including platform requirements. Baseline composer.json blob `431b648af4fb3eb3a7f68056bea638318b61bae1`. No additions, removals, substitutions or version-constraint changes; no new required or suggested extensions, optional integrations, vendored third-party code, hidden executable/runtime dependencies or transitive dependency workarounds. Existing PHP ^8.4, ext-filter, ext-pdo, ArrayKit ^5.4, CacheLayer ^4.2, psr/log ^3.0.2; dev InterMix ^11.3, PHPForge dev-main@dev, Runwire ^4.1.1; retain all suggestions verbatim. Prefer leave entire composer.json unchanged. Compare declarations against pinned baseline in CI; record resolved versions and use matched dependencies in A/B. Reference packages may be installed in isolated benchmark fixtures outside DBLayer's Composer graph and never required by production/QA.
- Five native engines: MySQL, MariaDB, PostgreSQL, SQLite, SQL Server. Use latest maintained engine versions supported by the documented contract; validate actual server, PDO/native-client and extension capabilities. PHP 8.4 baseline, test 8.4/8.5/8.6. No legacy engine workarounds or compatibility shims for deliberately approved 7.0 changes. Preserve unaffected contracts, document breaking APIs, data/ledger changes and upgrade paths; no silent semantic regression. Fail explicitly for unsupported/unknown behavior.
- No new Foundation, Webrick, Runwire, InterMix, CacheLayer, UID or other repository implementation tasks. Integrate existing contracts only; record external blockers without changing other packages. No authentication, queue implementation, framework CLI/discovery, cache adapters, identifier generation, backup engines, automatic primary promotion, distributed pool server, general SQL parser, automatic repair/tuning or NoSQL abstraction.
- Source budget: target 2.5–3 MB or less where justified; maximum 5,000,000 bytes for production PHP source under src/ (decimal MB, exact tracked blob bytes, exclude tests/docs/vendor/git history). User accepts a well-engineered 5 MB library, not a target to fill. Measure production archive, installed dependency footprint and loaded code separately; no shifting source out of measured scope to evade the cap. Track net source size, files, logical code, duplication and justified types; never remove useful checks/docs merely to shrink bytes.
- All features optional in cost where practical: no eager schema, migration, monitoring, cache, pool, advanced types or relation initialization on ordinary queries; no mandatory metadata discovery, I/O, reflection, container lookups, object hydration or diagnostic allocations for unused features. Native arrays/scalars by default; bounded explicit streaming, projections, batch operations, and opt-in instrumentation. Prefer simple direct paths and reuse rather than many wrappers or parallel engines.
- Native-first, no deceptive emulation; composable structured expressions/definitions, parameterized SQL and existing explicit raw escape hatches. Do not add a convenience API for every combination. Native features without sufficient shared value can be supported by documented raw SQL, with explicit disposition/evidence instead of silently dropping inventory items.
- Security: parameterization, identifier validation, strict provenance, tenant/namespace ownership, safe native transactions, TLS, secret redaction, bounded input and resources. Preserve unknown COMMIT outcomes and no unsafe replay. Use xxh128/xxh3 for non-security identities only where collision contract permits; SHA3-256 for cryptographic digests where appropriate; keyed/authenticated contracts require appropriate MAC, constant-time comparison and security-specific rules. Do not replace secure existing formats merely for speed.
- GitHub Actions only for execution/qualification; Ubuntu-latest where supported, concurrency cancellation, no duplicate triggers for the same event/workload. Required QA/analysis stay active; no weakening checks, expanding baselines, blanket suppressions, skipped tests or fabricated green status. Optional smoke/extended performance can be explicitly scheduled outside early batches, but representative measurement remains mandatory for hot-path changes and all required release gates before readiness.
- Rolling batches: one coherent batch = one commit including tracker updates; continue through independent work where possible, fix failures at root cause, review affected callers and preserve exact-head evidence. Typical broad audit batches 50–100 files, analysis queues 20–50+ items when sensible; never pad batch size or mix unrelated changes. No auto-merge, no unrequested PR merge, no publication.

## 2. Pinned baseline and prior work

| Measure | Baseline |
| --- | --- |
| Main revision | 01a1038e558d1c6469c8d71b3f966af710619ac0 |
| Latest published release observed 2026-12-14 | 6.41.1 |
| Production PHP bytes, src/ | 1,582,284 (213 files) |
| All tracked blob bytes | 3,220,411 |
| Composer blob | 431b648af4fb3eb3a7f68056bea638318b61bae1 |
| PHPForge reviewed blob | c1f68be02b22a4d3377b7be91f563b12e7f68955 |

Earlier comparison snapshot: DBLayer main 6004f892f212f63bfd67ae6d7e1605c42acdcae3 had 1,517,371 source bytes/206 PHP files. Illuminate/database 13.x at 29fed4c52e4eb031d89bd01c31441b0d58e6474a had 1,734,604 PHP bytes (958,065 excluding Eloquent directory); this is not installed dependency size or feature-equivalent/runtime evidence. Benchmark rather than infer performance. Reference [Illuminate](https://github.com/illuminate/database), [Doctrine DBAL](https://github.com/doctrine/dbal), [Phinx](https://github.com/cakephp/phinx) and raw PDO; no copying code without license review, no dependencies added.

### SEM handoff — do not repeat completed work

PR [#45](https://github.com/infocyph/DBLayer/pull/45) merged into the pinned main, superseding the previous proposal to finish SEM on a separate 6.42 branch. Merge commit records SEM-01–06 implementation/documentation/mandatory QA and analysis complete at 383d2a6, release performance pending. Historical plan intentionally removed and retained in Git/PR history. The 7.0 branch inherits native index semantics, SQLite and restricted network CHECK comparison, namespace/visibility guards, semantic tests and docs; preserve that contract. Re-qualify on exact 7.0 head, verify inherited evidence and outstanding performance before final release. INT01–06 are inherited, not open duplicate implementations. No assertion that 6.42 was published. Any subsequent main changes must be reconciled deliberately with fresh evidence; do not overwrite branch or regress existing protections.

Other inherited capabilities: strict native atomic claims, transaction/savepoint ownership and unknown COMMIT handling, guarded DDL/migration recovery, repository policies, polymorphic/through/one-of-many and nested eager relations, DTO mapping, pruning, composite cursor pagination, native monitoring, query cache and process-local lease pools. Verify against actual source before adding anything. Existing features stay unless explicitly justified and approved for removal; documentation and regression evidence mandatory.

## 3. Execution phases and dependencies

P0/P1/P2 in the inventory are priorities, distinct from phase IDs. Every phase is pending until exact evidence exists. P0 safety findings block affected work immediately, irrespective of phase. P01–P03 establish foundation before substantial expansion; resource/security review continues throughout. Reconcile overlapping entries into one owner/batch (e.g., error classification, read-only policy, composite keys, structured expressions, native mutation projection, semantic DDL). Advanced P2 work is value-gated rather than a mandate for artificial portability.

| Phase | Work and exit contract | State |
| --- | --- | --- |
| P00 | Pin baseline, inventory API/behavior/dependencies/engine matrix, baseline QA and matched workload/resource measurements, define budgets and release evidence format | Pending (initial source/dependency snapshot recorded) |
| P01 | Entire source and touched tests/config/docs PHPForge audit; use installed tools, classify actual findings and freeze scope | Pending |
| P02 | Consolidate redundant paths, wrappers, validation and types; preserve contracts or record approved changes, measure source delta and equivalence | Pending |
| P03 | Hot/cold path and resource optimization using OPT01–30; establish A/A variance and A/B matched baseline, no regressions | Pending |
| P04 | Native capability metadata, errors and binding/value contracts, one classification mechanism, DRV/TYP | Pending |
| P05 | Query and mutation completeness: QB/MUT; one structured representation/compiler/executor, native flags and binding/provenance/dependency propagation | Pending |
| P06 | Transaction/locking/concurrency and strict claims: TX/MUT15/REP11–12; ownership, fault and contention proofs | Pending |
| P07 | Schema definitions, native assets, snapshots and semantic verification: SCH/INT; inherited SEM preserved, read-only planning and authorized DDL | Pending |
| P08 | Migration integrity, dependencies, checksums, baseline and explicit online/data operation lifecycle: MIG; failure/recovery qualification | Pending |
| P09 | Explicit repository and relation completeness: REP; composite keys, atomic persistence, policy-safe pivot operations, no ORM | Pending |
| P10 | Pooling, replica and cache correctness and efficiency: CON/CAC; bounded state, no stale scope, no unsafe failover | Pending |
| P11 | Pagination, streaming and bulk I/O: PAG/MUT14; bounded memory, parameter/packet limits and cursor lifecycle | Pending |
| P12 | Selective advanced native features (full-text, spatial, vector, partition, advanced index and type candidates); justify native-only surface or raw path | Pending |
| P13 | Security, monitoring and telemetry: SEC/OBS; continuously enforce P0 safety and bounded diagnostics | Pending |
| P14 | Full re-audit across source, tests, configuration and docs; deduplicate and reconcile all inventory IDs and approved public contracts | Pending |
| P15 | All five engines, PHP matrix, fault injection, isolated comparisons and sustained hosted resource/performance qualification | Pending |
| P16 | Complete docs, upgrade guide, examples, exact-head acceptance, archive/dependency/source checks, release readiness; human approval for merge/tag | Pending |

## 4. Architectural and resource optimization tracker

Apply the complete 13 PHPForge families CORE/FLOW/PERF/COMPAT/TYPE/STRUCT/REQUEST/MEM/SEC/DATA/OBS/CONFIG/OPS plus EXEC-01–03 (not just selected rules). Especially CORE-01/02, FLOW-01/02/04, PERF-01–07, TYPE-01, STRUCT-04/05/08/09/10/11/13, REQUEST-01/02, MEM-01/07/09, DATA-01/02/03/06, CONFIG-01–06 and OPS-01/02/10/11. Structural review thresholds are review triggers, not proof of defects; no splitting merely to satisfy a metric, no arbitrary detector weakening. Document genuine rule conflicts and get explicit decisions. Inspect existing PHPForge commands before custom tooling.

| ID | Audit target | State |
| --- | --- | --- |
| OPT01 | Eliminate redundant intermediate objects | Pending |
| OPT02 | Eliminate unnecessary array copying | Pending |
| OPT03 | Consolidate repeated validation at trust boundaries | Pending |
| OPT04 | Eliminate redundant SQL compilation | Pending |
| OPT05 | Minimize parameter-binding overhead | Pending |
| OPT06 | Avoid unnecessary reflection | Pending |
| OPT07 | Eliminate redundant result transformations | Pending |
| OPT08 | Consolidate overlapping execution pipelines | Pending |
| OPT09 | Reuse bounded immutable metadata | Pending |
| OPT10 | Reduce avoidable closure allocations | Pending |
| OPT11 | Minimize repeated hot-path string operations | Pending |
| OPT12 | Choose hashes by security contract and measured cost | Pending |
| OPT13 | Reduce unnecessary native catalog queries without stale evidence | Pending |
| OPT14 | Optimize database round trips | Pending |
| OPT15 | Avoid constructing exceptions or error context on successful paths | Pending |
| OPT16 | Avoid unnecessary event construction | Pending |
| OPT17 | Audit static state and retained references | Pending |
| OPT18 | Bound internal caches | Pending |
| OPT19 | Optimize connection lifecycle | Pending |
| OPT20 | Optimize autoload/bootstrap | Pending |
| OPT21 | Profile GC pressure | Pending |
| OPT22 | Optimize bulk-operation memory | Pending |
| OPT23 | Ensure bounded streaming and explicit resource release | Pending |
| OPT24 | Soak-test persistent-worker resource leaks | Pending |
| OPT25 | Remove redundant defensive checks only at proven trusted boundaries | Pending |
| OPT26 | Reduce unnecessary API forwarding hops | Pending |
| OPT27 | Optimize schema/migration cold-path memory | Pending |
| OPT28 | Audit dependency initialization costs | Pending |
| OPT29 | Consolidate genuinely shared cross-driver implementation | Pending |
| OPT30 | Establish resource regression gates | Pending |

Review largest subsystems first: Query/QueryPayload/compiler/executor, Repository/RepositoryQuery mutation policy paths, Connection/transaction/retry/pool, Schema/catalog/dialect and DB facade forwarding. Identify actual duplication (not merely similar code), ownership boundaries and public API callers. One cohesive pipeline per concern; retain distinct native behavior and types where they enforce real invariants. No automatic broad rewrite or speculative generic abstraction. Audit all production files, record reviewed paths and findings, track disjoint batches.

## 5. Complete feature and engineering inventory

The original conversation described 201 candidates, but the enumerated IDs total **212** (15 groups); all are retained below, plus 30 optimization audit targets. They are NOT 212 verified missing features. Missing/Partial/Audit are initial hypotheses from API/source/doc review, not final classifications; verify on current exact revision, especially inherited/changed APIs. Inherited = already implemented per PR #45, requalification remains pending. P0 blocks affected implementation/release; P1 practical core scope; P2 advanced candidate subject to measured value and native support. State for non-inherited entries is Pending. All must receive a final disposition: implemented, already covered with evidence, consolidated into canonical ID, satisfied by documented native/raw path, or explicitly approved out-of-scope with rationale. No silent deletion. No new packages or ORM to satisfy any row. Method names illustrative, not prescribed.

### Query builder (P05)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| QB01 | P1 | Partial | Scalar SELECT subqueries | Pending |
| QB02 | P1 | Missing | Structured scalar subquery comparisons | Pending |
| QB03 | P1 | Partial | IN and NOT IN subqueries | Pending |
| QB04 | P1 | Missing | Tuple and row-value comparisons | Pending |
| QB05 | P1 | Missing | Structured CASE expressions | Pending |
| QB06 | P1 | Missing | JSON path extraction and comparisons | Pending |
| QB07 | P1 | Missing | JSON containment, existence and length predicates | Pending |
| QB08 | P1 | Missing | Atomic JSON path updates and removal | Pending |
| QB09 | P1 | Missing | Explicit case-sensitive/insensitive LIKE | Pending |
| QB10 | P1 | Missing | Index-friendly date/time range predicates | Pending |
| QB11 | P1 | Missing | Lateral joins and SQL Server APPLY | Pending |
| QB12 | P2 | Partial | FULL OUTER JOIN | Pending |
| QB13 | P1 | Missing | INTERSECT and EXCEPT, supported ALL variants | Pending |
| QB14 | P1 | Partial | Structured GROUP BY, HAVING and ORDER BY expressions | Pending |
| QB15 | P1 | Missing | NULLS FIRST/LAST | Pending |
| QB16 | P2 | Partial | Extended DISTINCT including PostgreSQL DISTINCT ON | Pending |
| QB17 | P1 | Partial | Window frames, offsets and named windows | Pending |
| QB18 | P2 | Partial | CTE column lists and materialization controls | Pending |
| QB19 | P2 | Missing | Native full-text predicates | Pending |
| QB20 | P2 | Missing | Spatial predicates and distances | Pending |
| QB21 | P2 | Missing | Vector similarity expressions and ordering | Pending |
| QB22 | P1 | Partial | Parameterized dialect-aware function expressions | Pending |
| QB23 | P2 | Partial | Structured query component replacement/removal | Pending |

### Mutation and bulk persistence (P05/P06/P11)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| MUT01 | P1 | Missing | INSERT INTO SELECT | Pending |
| MUT02 | P2 | Missing | Conflict-aware insert-from-select | Pending |
| MUT03 | P1 | Missing | Atomic increment/decrement | Pending |
| MUT04 | P1 | Partial | Arithmetic and column-based updates | Pending |
| MUT05 | P1 | Missing | Native UPDATE RETURNING/OUTPUT | Pending |
| MUT06 | P1 | Missing | Native DELETE RETURNING/OUTPUT | Pending |
| MUT07 | P1 | Partial | Conditional upsert updates | Pending |
| MUT08 | P1 | Missing | Bulk updates with distinct row values | Pending |
| MUT09 | P1 | Partial | Joined UPDATE/DELETE | Pending |
| MUT10 | P1 | Partial | CTE-backed mutations | Pending |
| MUT11 | P2 | Audit | DEFAULT VALUES and per-column DEFAULT | Pending |
| MUT12 | P2 | Missing | Explicit identity override for imports | Pending |
| MUT13 | P1 | Partial | Strict native-only mutation projections | Pending |
| MUT14 | P2 | Missing | Native bulk ingestion and streaming export | Pending |
| MUT15 | P0 | Audit | Strict repository create-or-get; consolidate with REP11/12 | Pending |

### Schema and DDL (P07/P12)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| SCH01 | P1 | Partial | Typed index definitions | Pending |
| SCH02 | P1 | Missing | Partial and filtered indexes | Pending |
| SCH03 | P1 | Missing | Expression and functional indexes | Pending |
| SCH04 | P1 | Missing | Covering indexes and included columns | Pending |
| SCH05 | P1 | Partial | Index ordering, collation and operator classes | Pending |
| SCH06 | P2 | Missing | Native index methods: B-tree, GIN, GiST, BRIN, HASH | Pending |
| SCH07 | P2 | Missing | Full-text indexes | Pending |
| SCH08 | P2 | Missing | Spatial indexes | Pending |
| SCH09 | P2 | Missing | Vector indexes: HNSW and IVFFlat | Pending |
| SCH10 | P1 | Missing | Concurrent/online index creation and removal | Pending |
| SCH11 | P2 | Missing | Index visibility management | Pending |
| SCH12 | P1 | Missing | Deferrable foreign keys and unique constraints | Pending |
| SCH13 | P1 | Partial | Explicit constraint validation and enforcement controls | Pending |
| SCH14 | P1 | Missing | Native sequences | Pending |
| SCH15 | P1 | Missing | Views and materialized views | Pending |
| SCH16 | P1 | Missing | Schema/namespace creation and removal | Pending |
| SCH17 | P1 | Partial | Identity-column configuration | Pending |
| SCH18 | P2 | Missing | Table and column comments | Pending |
| SCH19 | P1 | Partial | Default alteration/removal | Pending |
| SCH20 | P1 | Partial | Collation and character-set alteration | Pending |
| SCH21 | P1 | Partial | Native table options including SQLite STRICT | Pending |
| SCH22 | P2 | Missing | Declarative native partitioning | Pending |
| SCH23 | P1 | Missing | Explicit verified SQLite reconstruction | Pending |
| SCH24 | P1 | Partial | Extended structured CHECK predicates | Pending |

### Schema introspection and semantic verification (P07)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| INT01 | P0 | Inherited | Native index member semantics (SEM-01) | Inherited; requalify |
| INT02 | P0 | Inherited | Native index and primary-key comparison (SEM-02) | Inherited; requalify |
| INT03 | P0 | Inherited | SQLite CHECK semantic verification (SEM-03) | Inherited; requalify |
| INT04 | P0 | Inherited | Network CHECK semantic verification (SEM-04) | Inherited; requalify |
| INT05 | P0 | Inherited | Five-engine catalog qualification (SEM-05) | Inherited; requalify |
| INT06 | P0 | Inherited | SEM documentation and QA/analysis; release performance remains pending (SEM-06) | Inherited; requalify |
| INT07 | P1 | Partial | Complete table schema descriptors | Pending |
| INT08 | P1 | Missing | Whole-schema snapshots | Pending |
| INT09 | P1 | Missing | Deterministic schema serialization | Pending |
| INT10 | P1 | Partial | Whole-schema drift comparison | Pending |
| INT11 | P1 | Missing | Read-only schema change planning | Pending |
| INT12 | P1 | Partial | Schema dependency graph inspection | Pending |
| INT13 | P2 | Missing | View, sequence and partition introspection | Pending |
| INT14 | P1 | Audit | Generated-column expression verification | Pending |
| INT15 | P1 | Audit | Default-expression semantic verification | Pending |
| INT16 | P1 | Partial | Identity and sequence verification | Pending |

### Migration infrastructure (P08)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| MIG01 | P0 | Missing | Explicit immutable migration checksums | Pending |
| MIG02 | P0 | Missing | Detect modified applied migrations | Pending |
| MIG03 | P1 | Missing | Explicit migration dependencies | Pending |
| MIG04 | P1 | Missing | Dependency cycle detection | Pending |
| MIG05 | P1 | Partial | Targeted execution by identifier | Pending |
| MIG06 | P1 | Partial | Per-operation transaction policy | Pending |
| MIG07 | P1 | Missing | Explicit irreversible migration contracts | Pending |
| MIG08 | P1 | Missing | Authorized migration baseline adoption | Pending |
| MIG09 | P1 | Missing | Schema snapshot bootstrapping | Pending |
| MIG10 | P1 | Partial | Impact/destructive-operation classification | Pending |
| MIG11 | P1 | Missing | Bounded checkpointed data migration contract | Pending |
| MIG12 | P0 | Partial | Post-migration semantic verification | Pending |
| MIG13 | P1 | Partial | Nontransactional online DDL lifecycle | Pending |

### Transactions, locks and concurrency (P06)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| TX01 | P1 | Missing | Transaction isolation-level API | Pending |
| TX02 | P0 | Partial | Strict verified read-only transactions | Pending |
| TX03 | P1 | Partial | Transaction-scoped native configuration | Pending |
| TX04 | P1 | Missing | SKIP LOCKED | Pending |
| TX05 | P1 | Missing | NOWAIT | Pending |
| TX06 | P1 | Partial | Additional native row-lock modes | Pending |
| TX07 | P2 | Missing | Table-targeted locking | Pending |
| TX08 | P1 | Missing | Native advisory/application locks | Pending |
| TX09 | P1 | Partial | Native lock-timeout management | Pending |
| TX10 | P1 | Partial | Transaction-wide execution budgets | Pending |
| TX11 | P1 | Missing | After-rollback callbacks | Pending |
| TX12 | P1 | Partial | Configurable transaction retry classification | Pending |
| TX13 | P0 | Partial | Typed native constraint/concurrency errors; consolidate with DRV05-11 | Pending |
| TX14 | P1 | Partial | Atomic conditional state transitions | Pending |
| TX15 | P1 | Partial | Strict compare-and-swap | Pending |

### Driver capabilities and native errors (P04)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| DRV01 | P0 | Partial | Server-version-aware capabilities | Pending |
| DRV02 | P1 | Partial | Operation-specific capabilities | Pending |
| DRV03 | P1 | Missing | Extension-dependent capabilities | Pending |
| DRV04 | P0 | Partial | Actual session capability verification | Pending |
| DRV05 | P0 | Partial | Unified native SQLSTATE classification | Pending |
| DRV06 | P0 | Partial | Typed unique violations | Pending |
| DRV07 | P0 | Missing | Typed foreign-key, CHECK and NOT NULL violations | Pending |
| DRV08 | P0 | Partial | Typed deadlock and serialization failures | Pending |
| DRV09 | P1 | Partial | Typed timeout and cancellation outcomes | Pending |
| DRV10 | P0 | Partial | Typed connection loss and unknown execution outcomes | Pending |
| DRV11 | P1 | Partial | Native constraint identity extraction | Pending |
| DRV12 | P1 | Partial | Accurate parameter, statement and payload limits | Pending |

### Parameter and database value contracts (P04)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| TYP01 | P1 | Partial | Explicit typed parameters | Pending |
| TYP02 | P1 | Partial | Portable temporal parameter normalization | Pending |
| TYP03 | P1 | Partial | Precision-safe decimal binding | Pending |
| TYP04 | P0 | Audit | Large/unsigned integer normalization | Pending |
| TYP05 | P1 | Partial | Binary and LOB contracts | Pending |
| TYP06 | P2 | Partial | Streaming large binary reads/writes | Pending |
| TYP07 | P1 | Partial | Native JSON encoding | Pending |
| TYP08 | P2 | Missing | PostgreSQL native arrays | Pending |
| TYP09 | P2 | Partial | Native enum types | Pending |
| TYP10 | P1 | Partial | Opt-in extensible type converters | Pending |
| TYP11 | P1 | Partial | Configurable temporal result normalization | Pending |
| TYP12 | P0 | Audit | Cross-driver numeric normalization | Pending |

### Explicit repositories and relations (P09)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| REP01 | P1 | Partial | Composite primary keys | Pending |
| REP02 | P1 | Partial | Composite foreign-key relation loading | Pending |
| REP03 | P1 | Partial | Composite-key persistence/deletion | Pending |
| REP04 | P1 | Missing | Explicit pivot attach | Pending |
| REP05 | P1 | Missing | Explicit pivot detach | Pending |
| REP06 | P1 | Missing | Atomic pivot synchronization | Pending |
| REP07 | P1 | Missing | Explicit pivot attribute updates | Pending |
| REP08 | P1 | Partial | Structured pivot filtering/ordering | Pending |
| REP09 | P1 | Partial | Nested relationship existence filters | Pending |
| REP10 | P1 | Partial | Nested relationship aggregates | Pending |
| REP11 | P0 | Partial | Strict database-backed create-or-get | Pending |
| REP12 | P0 | Partial | Strict atomic update-or-create | Pending |
| REP13 | P1 | Partial | Native mutation projections in repository | Pending |
| REP14 | P0 | Audit | Policy application across bulk mutations | Pending |
| REP15 | P1 | Audit | Commit-aware mutation hooks | Pending |
| REP16 | P0 | Audit | Tenant and scope enforcement for relation mutations | Pending |
| REP17 | P1 | Audit | Bounded relation memory and parameter usage | Pending |

### Connection and pooling (P10)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| CON01 | P0 | Partial | Supported native session sanitation | Pending |
| CON02 | P0 | Partial | Unsafe session-local object detection | Pending |
| CON03 | P0 | Partial | Stale connection reference protection | Pending |
| CON04 | P1 | Partial | Bounded acquisition waiting | Pending |
| CON05 | P1 | Partial | Deadline-aware acquisition | Pending |
| CON06 | P1 | Audit | Maximum native connection lifetime | Pending |
| CON07 | P1 | Partial | Graceful pool draining | Pending |
| CON08 | P1 | Partial | Safe credential rotation | Pending |
| CON09 | P1 | Partial | Explicit per-query read consistency | Pending |
| CON10 | P1 | Missing | Replica-lag-aware routing | Pending |
| CON11 | P2 | Missing | Replica consistency tokens/position barriers (native optional) | Pending |
| CON12 | P1 | Partial | Explicit primary endpoint failover policy | Pending |
| CON13 | P1 | Partial | Endpoint role validation | Pending |
| CON14 | P1 | Partial | Pool exhaustion and acquisition telemetry | Pending |

### Result cache correctness (P10)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| CAC01 | P1 | Partial | Structured subquery dependency extraction | Pending |
| CAC02 | P1 | Partial | CTE and union dependency extraction | Pending |
| CAC03 | P1 | Partial | Explicit raw mutation invalidation dependencies | Pending |
| CAC04 | P0 | Audit | Population vs concurrent invalidation race | Pending |
| CAC05 | P0 | Partial | Replica-lag-aware cache population | Pending |
| CAC06 | P0 | Audit | Invalidation failure recovery | Pending |
| CAC07 | P0 | Partial | Native role/session cache isolation | Pending |
| CAC08 | P0 | Audit | Cross-connection dependency consistency | Pending |

### Pagination and large datasets (P11)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| PAG01 | P1 | Partial | Composite-key chunking | Pending |
| PAG02 | P1 | Partial | Composite-key lazy iteration | Pending |
| PAG03 | P1 | Partial | Nullable keyset ordering | Pending |
| PAG04 | P1 | Partial | Explicit NULL ordering | Pending |
| PAG05 | P2 | Partial | Keyset over structured expressions | Pending |
| PAG06 | P0 | Audit | Cursor scope/filter identity | Pending |
| PAG07 | P1 | Audit | Cursor collations and native values | Pending |
| PAG08 | P1 | Audit | Bounded five-engine streaming | Pending |

### Security and integrity (P13 (continuous))

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| SEC01 | P0 | Audit | Raw/structured SQL provenance | Pending |
| SEC02 | P0 | Audit | Native SQL classification | Pending |
| SEC03 | P0 | Audit | Native prepared statement policy | Pending |
| SEC04 | P1 | Partial | Structured query complexity limits | Pending |
| SEC05 | P1 | Partial | Recursive query safeguards | Pending |
| SEC06 | P0 | Audit | Sensitive parameter redaction | Pending |
| SEC07 | P0 | Audit | Native TLS verification | Pending |
| SEC08 | P0 | Audit | Tenant/namespace isolation | Pending |
| SEC09 | P1 | Partial | Session role/privilege changes | Pending |
| SEC10 | P0 | Partial | Read-only connection enforcement; share TX02 | Pending |
| SEC11 | P0 | Audit | Raw PDO escape-hatch ownership boundaries | Pending |

### Monitoring and observability (P13)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| OBS01 | P1 | Partial | Cross-engine health descriptors | Pending |
| OBS02 | P1 | Partial | Pool acquisition and lease metrics | Pending |
| OBS03 | P1 | Partial | Lock-wait and contention metrics | Pending |
| OBS04 | P1 | Partial | Retry and error-class metrics | Pending |
| OBS05 | P1 | Partial | Replica lag metrics | Pending |
| OBS06 | P2 | Partial | Normalized execution plan representation (only if justified) | Pending |
| OBS07 | P2 | Missing | Native execution plan comparison | Pending |
| OBS08 | P1 | Audit | OpenTelemetry database semantic conventions | Pending |
| OBS09 | P1 | Partial | Migration and verification telemetry | Pending |

### Performance and native qualification (P00/P03/P15)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| PERF01 | P1 | Audit | Raw PDO comparison baseline | Pending |
| PERF02 | P1 | Audit | Illuminate query builder comparative benchmark | Pending |
| PERF03 | P1 | Audit | Doctrine DBAL comparative benchmark | Pending |
| PERF04 | P1 | Audit | Compiler allocation and memory profiling | Pending |
| PERF05 | P1 | Audit | Cold startup/autoload dependency costs | Pending |
| PERF06 | P0 | Audit | Persistent-worker memory stability | Pending |
| PERF07 | P0 | Audit | Concurrent transaction stress | Pending |
| PERF08 | P0 | Audit | Atomic persistence contention | Pending |
| PERF09 | P0 | Audit | Connection/network fault injection | Pending |
| PERF10 | P0 | Audit | Cache concurrency/invalidation | Pending |
| PERF11 | P0 | Audit | Migration interruption/recovery | Pending |
| PERF12 | P0 | Audit | Five-engine semantic conformance | Pending |
| PERF13 | P0 | Audit | Native driver/version matrix | Pending |
| PERF14 | P0 | Audit | PHP 8.4/8.5/8.6 qualification | Pending |
| PERF15 | P0 | Audit | Existing hot-path performance gates | Pending |

## 6. Domain-specific acceptance contracts

- **Query/expressions/mutations:** extend one existing structured payload/compiler pipeline; deterministic binding order, dialect identifier quoting, SQL provenance, read/write classification, query dependencies and cache invalidation preserved through child queries, set operations, expressions and mutations. No SQL-string splicing of untrusted values; native capability + explicit unsupported. Test null/three-valued logic, collations, duplicates, parameter/packet bounds, output order/shape, affected rows, empty input, native conflicts, SQL Server OUTPUT restrictions and driver-specific RETURNING. Avoid automatic per-row queries, read-back only when explicitly contracted. Streaming/bulk use bounded buffers and deterministic cleanup. Full-text/spatial/vector/type features reuse structured primitives; extension availability is deployment-owned and no new Composer requirement. No pretend equivalent cross-engine semantics.
- **Persistence/transactions:** preserve writer/frame ownership, savepoints, commit-aware invalidation/hooks, no replay after COMMIT starts. Strict create-or-get/update-or-create require proven conflict attribution and writer-owned read-back, scope/casts/hooks and native unique target; never swallow a generic QueryException or return an unpersisted payload as proof. Classify native errors centrally while preserving SQLSTATE/driver code/cause, distinguish deterministic conflicts, retryable pre-commit, unknown outcomes, post-commit callback errors. Use supported native lock/isolation/read-only modes; reject unsupported/unsafe cases, bounded deadlines/backoff and explicit release. No automatic database promotion or distributed transactions.
- **Schema/migrations:** preserve native semantic evidence and exact namespace/writer ownership. Read-only snapshots/change plans, no auto-repair. New DDL asset descriptors reuse existing Blueprint/dialects and semantic compare. Compare supported semantics only, explicit unknown/unsupported; no executing catalog expressions, stripping meaningful casts/collations, sample-based proof or production temporary DDL for verification. SQLite reconstruction is opt-in, explicit, audited for dependencies, triggers, indexes, foreign keys, copy integrity, transaction ownership, rollback and post-validation; refuse when not provable. Native online/concurrent DDL uses appropriate transaction policy and recovery ledger. Immutable explicit migration checksums (not reflection-based source discovery), dependency validation, authorized baselines, interrupted-recovery evidence and upgrade path. Checkpointed data migration support only if bounded core primitive suffices; no workflow engine. No silent destructive SQL.
- **Repositories/pagination:** preserve explicit bounded relations, scoped mutations, composite keys, casts, optimistic locking, soft deletes and DTO opt-in; no hidden I/O. Pivot sync uses explicit writer-owned transaction with uniqueness/tenancy and deterministic operations; cross-connection atomicity not promised. Keyset tokens bind scope/filter/order/type/collation and preserve signed security contract; no offset substitution. Test stable order, duplicates, NULLs, large data, scope bypass and concurrency.
- **Connection/cache/runtime:** physical-handle/session identity, lease generations, safe cleanup and explicit raw boundaries; fail closed/discard unsafe sessions where observable, document limits where not provable. No universal reset promise. Deadlines/cancellation truthful for synchronous PDO; no fake async. Replica routing only with proven consistency policy, no replay of uncertain writes. CacheLayer owns adapters/TTL/locks/stampede; DBLayer owns dependency identity/commit-safe invalidation; prove race/failure/replica boundaries, reject stale or ambiguous scope, external writes documented. Bound pools, metadata, log/telemetry, statement caches and worker state.
- **Security/observability:** prioritize structural SQL/provenance, native integrity, explicit trust/tenant boundaries over accumulating regex heuristics. Adversarial tests include injection, raw escape hatches, malformed metadata, session replacement, invalid identifiers, role/namespace collisions, hidden errors, secrets, TLS and isolation. Opt-in bounded metrics, no credentials/bindings leaked; instrumentation disabled should avoid expensive allocations, clocks, formatting and I/O unless required by contract. No dashboard or monitoring server.

## 7. Performance, resource and release gates

PHPForge PERF-01–07 authoritative. Baseline against pinned main and record latest approved baseline separately if needed; raw PDO, Illuminate Query Builder (not Eloquent) and Doctrine DBAL are comparison fixtures. Compare matched behavior, engine/server, native client, PHP build/version, OPcache/JIT, Composer production-only install, dataset/distribution, query, transaction isolation, cache state, runtime, hardware, concurrency and correctness. No comparing cached vs uncached, different durability or partial responses; avoid claiming full Laravel measurements from a DB component test. Use existing PHPBench and release-performance workflows/scripts; no new DBLayer dependencies. Benchmark references in isolated external fixture Composer manifests only.

| Workload | Required evidence |
| --- | --- |
| Cold bootstrap/autoload and first use | Wall time, CPU, heap/peak, RSS, loaded files/classes, OPcache memory and dependency initialization |
| Warm raw and structured point SELECT / write / compile | Throughput, latency, CPU per correct operation, allocation/heap, bindings, query counts and native I/O |
| Small/large result projections and 100k+ row streams | Peak/steady heap + RSS, bounded growth, throughput, bytes, cursor/connection occupancy, cleanup including early exit |
| Batch inserts/updates, native projections, claims under contention | Correct outcomes, latency p95/p99, rows/sec, CPU, memory, round trips, locks and transaction duration |
| Transactions, retries, rollback, lost connections/COMMIT | Valid completions, no duplicate effects, native error/ownership evidence, resource cleanup |
| Repository/relations and keyset pagination | Equivalent results, N+1/query count, bounded memory, transfer bytes, latency |
| Cache off/hit/miss/fill/invalidation races | Correctness, hit rate, latency, CPU/memory, dependency load, failure behavior |
| Pool warm/dedicated/checkouts, replica routing | Lease/sanitation cost, actual connections, wait/tail latency, saturation, bounded state |
| Native schema/migrations | Catalog calls, time, peak memory, lock duration, interrupted recovery and post-verification (cold path separate) |
| Persistent workers and FPM host workloads | Sustained successful RPM, p50/p95/p99, process CPU, RSS/heap trend, worker density, queue growth, connections, database CPU/locks/pressure, errors/timeouts |

- Establish A/A variance before A/B; repeat interleaved runs, control warmup and compare medians at several concurrency levels (at least existing 1/2/4, plus measured saturation if feasible), long enough for steady state and soak. Existing 2% default maximum median successful RPM regression for stable critical workloads; target variance <=2.5% where feasible, not a license to accept regression; noise or insufficient precision is inconclusive, rerun/resolve rather than lower gates. Adopt separate workload budgets for latency, CPU, memory, I/O, connections, errors and throughput from measured P00 baseline; document any exceptional bounded tradeoff with explicit approval. No fabricated numerical improvement or universal SLA.
- Require no material unused-feature overhead on ordinary queries; measure off vs on, cold vs warm. Baseline resource consumption or improve where practical; no unbounded growth, no memory-limit increases to hide defects, no hidden native queries or repeated full materialization. Measure heap and process RSS/peak/steady separately (shared RSS not unique physical memory; use PSS where available), CPU-seconds per correct operation, context switches/GC where relevant, network round trips and bytes, driver/native buffers and database resource pressure. Report per successful response and per worker, not only isolated requests.
- Optimize database algorithms/query count and resource transfer before cosmetic micro-optimization. Keep existing schema verification protections; metadata caching only with proven scope/lifetime/invalidation, not stale catalog evidence. No cost-shifting from PHP to overloaded database/cache. Benchmark lazy/eager choices realistically; no automatic warm-all, no unbounded memoization. Count only validated complete responses.
- Keep existing required QA/analysis and native integration checks on PHP 8.4/8.5/8.6 and five supported engines; record engine/driver versions and exact revision. CI gates: dependency declaration freeze, source-byte cap, relevant lint/static/security/formatting/tests, native positive/negative semantics, failure injection, docs/examples, benchmark/resource evidence. No weakening scans, test removal, fake baselines or treating pending checks as passed. Full release qualification required even if deferred during early non-hot-path batches.
- Security and feature superiority are claims requiring scoped evidence; document unsupported cases, attack/fault model, comparable SQL coverage and verified workloads. No blanket fastest/most secure claim from microbenchmarks or a green test suite.

## 8. Batch execution, rule checklist and evidence register

Use one commit per coherent batch, tracker included; no unrelated cleanup. Existing PHPForge commands first (FLOW-04), then repository tooling; review automated edits and keep deterministic bounded concurrency. Before work, identify scope, authorized breaks, affected callers, existing contracts and rule checklist; during work revise as findings change; before completion verify exact revision and record failures/limitations. A batch may remain pending CI; no completion claim until required validation applies to that head. Run independent next batches without repeatedly redoing reviewed paths; resolve failures promptly. Keep original IDs stable, add new IDs only for new findings.

| Batch | Inventory IDs / reviewed paths | Rule ID + ruling / boundary | Required evidence | Result / status | Commit / CI |
| --- | --- | --- | --- | --- | --- |
| PLAN-01 | Master plan, pinned main, Composer, PHPForge, SEM handoff | EXEC-01/03 scope and evidence; CORE-01 change discipline; CONFIG-02 dependency boundary | Branch ancestry, plan read-back, only plan changed | Plan recorded; verification via GitHub read-back after commit; no implementation/test claim | This planning commit |
| P00-01 | Baseline measurement and CI evidence | PERF-01–07, MEM-09, DATA-01, OPS-01, CONFIG-02 | Exact-head QA, existing benchmarks, A/A, resource budgets, dependency freeze | Pending | — |
| P01-01 onward | Full audit batches | All applicable 13 families, EXEC-01–03 | File inventory, findings and justified dispositions, exact-head checks | Pending | — |

Maintain phase state, per-ID disposition, source size and resource trend, affected APIs/engines, dependency freeze evidence, approved breaks and open risk register as part of tracker. For each candidate record canonical implementation batch and native support/unsupported matrix; do not mark all merely because a related method exists. For each blocking rule record verified/failed/blocked/pending and exact proof; no green claim from an unexecuted check. Reconcile every inventory item before final readiness. Remove temporary planning artifacts only once implementation and qualification complete and explicitly authorized; historical evidence remains in Git.

### Open decisions / risks

- Exact 7.0 source size and runtime improvement are unknown until measured; 5 MB maximum is accepted, preferred 2.5–3 MB, not an estimate.
- SEM release performance outstanding per merged commit; verify exact baseline and future candidate rather than treating implementation merge as publication.
- Strict repository contracts, typed errors, capabilities and schema/ledger evolution may require deliberate breaking changes; record exact upgrade procedures, no unnecessary legacy wrappers.
- Advanced P2 native features, replica barriers, resumable migration primitives and execution plan normalization require value/complexity and native safety proof. Document a raw/native path or seek explicit scope decision where dedicated abstractions are not justified.
- External server/extensions or runtime limitations cannot be erased by PHP. No new Composer dependencies or external repository changes; surface blockers honestly.
- No code changes, PR, release or merge authorized by PLAN-01. This branch is for the next 7.0 implementation.
