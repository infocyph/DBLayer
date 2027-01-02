# DBLayer 7.0 — master modernization plan and execution tracker

Status: **IN PROGRESS — see the batch register for verified work and open gates.**
Target: 7.0 major release. Merge, tag and publication remain maintainer decisions.
Repository: infocyph/DBLayer exclusively. Branch: `feature/dblayer-7`.
Base: `main` commit `01a1038e558d1c6469c8d71b3f966af710619ac0` (PR #45 merged).
Engineering authority: [PHPForge engineering principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), reviewed blob `c1f68be02b22a4d3377b7be91f563b12e7f68955`. Recheck current authoritative rules and repository instructions before each implementation phase; record revision and rule dispositions, do not silently weaken rules.

## 1. Objective and immutable project constraints

Build a comprehensive, framework-agnostic PHP database infrastructure library: feature-rich, resource-light, fast, secure, predictable and maintainable. Compete with Illuminate Query Builder on useful SQL coverage and Doctrine DBAL on practical abstraction, with native semantic verification and explicit production execution as differentiators. These are aspirations, not proven superlatives. Do not claim fastest, most secure or most feature-rich without reproducible comparative evidence and clearly defined scope. No Eloquent, Doctrine ORM, active-record expansion, identity map, unit of work, proxy entities, implicit relation queries or automatic object graph persistence.

- Correctness, security, authorization, integrity and operational stability are non-negotiable; explicit contracts and applicable specific PHPForge rules precede measured sustained successful RPM (CORE-01). Optimize speed first within hard resource/capacity limits; scale safely. When throughput is equivalent, prefer lower CPU/memory/I/O, complexity and operating cost. Do not trade safety for throughput or throughput for cosmetic source reduction.
- **Approved dependency alignment, then freeze:** keep the existing package/platform names and sections of Composer require, require-dev and suggest; update only the existing constraints and version-specific suggestion text to the explicit 7.0 target in §2A. The historical pinned baseline composer.json blob `431b648af4fb3eb3a7f68056bea638318b61bae1` remains unchanged for baseline comparisons; it is not the target manifest. Authorize only ArrayKit ^5.4 → ^5.5, CacheLayer ^4.2 → ^4.3, InterMix ^11.3 → ^12.0 and Runwire ^4.1.1 → ^5.0; keep PHP ^8.4, ext-filter *, ext-pdo *, psr/log ^3.0.2 and PHPForge dev-main@dev. Refresh existing InterMix and Runwire suggestion descriptions without changing optionality. No additions, removals, substitutions, dependency section promotion, exact commit revisions in Composer constraints, new required/suggested extensions, vendored third-party code, hidden executable/runtime dependencies or transitive dependency workarounds. After the approved dependency update, freeze the target declarations; CI compares the original key/section inventory and exact approved target values, not the old constraints. Record actual resolved package versions, PHPForge revision and platform/extension versions. Reference packages may be installed in isolated benchmark fixtures outside DBLayer's Composer graph and never required by production/QA.
- Five native engines: MySQL, MariaDB, PostgreSQL, SQLite, SQL Server. Use latest maintained engine versions supported by the documented contract; validate actual server, PDO/native-client and extension capabilities. PHP 8.4 baseline, test 8.4/8.5/8.6. No legacy engine workarounds or compatibility shims for deliberately approved 7.0 changes. Preserve unaffected contracts, document breaking APIs, data/ledger changes and upgrade paths; no silent semantic regression. Fail explicitly for unsupported/unknown behavior.
- No new Foundation, Webrick, Runwire, InterMix, CacheLayer, UID or other repository implementation tasks. Integrate existing contracts only; record external blockers without changing other packages. No authentication, queue implementation, framework CLI/discovery, cache adapters, identifier generation, backup engines, automatic primary promotion, distributed pool server, general SQL parser, automatic repair/tuning or NoSQL abstraction.
- DBLayer owns the tests for its package and its declared or optional dependencies. Other libraries own their DBLayer compatibility tests. Use isolated DBLayer fixtures for package checks and external packages only as benchmark comparators or declared dependencies.
- **Minimum practical production source and structural consolidation are mandatory release objectives.** The verified starting point is 1,582,284 raw tracked PHP source bytes in 213 files; aim for the smallest coherent implementation, preferably below that baseline where useful consolidation offsets new native capabilities. The previous 2.5–3 MB planning range and 5,000,000-byte maximum are guardrails, not targets or permission to grow. Every production file/class/interface/trait/enum/method, wrapper and unnecessary call hop must be reviewed (P01/P02/P14 and STR01–STR10). Consolidate truly overlapping responsibilities into existing cohesive owners, remove proven dead/internal redundant types/methods/files and avoid extra public aliases, pass-through layers, duplicated representations or interface-per-class. Prefer a private method or direct call over a new type when safe. Keep distinct native drivers, meaningful public/extension contracts, security/transaction/lease/semantic boundaries and measured fast paths. No arbitrary count quota, cosmetic folding, unrelated merge, blanket deletion or feature loss. A larger final source footprint is permissible only for concrete required capabilities or measured correctness/security/throughput benefit; justify all net additions and retain the hard 5,000,000-byte cap (decimal MB, tracked production PHP src/ bytes; exclude tests/docs/vendor/git history, no relocation to evade it). Measure exact bytes, LOC, files, symbols, public/internal methods, call depth, loaded classes/OPcache, package archive and installed dependency footprint separately; retain checks and tests.
- All features optional in cost where practical: no eager schema, migration, monitoring, cache, pool, advanced types or relation initialization on ordinary queries; no mandatory metadata discovery, I/O, reflection, container lookups, object hydration or diagnostic allocations for unused features. Native arrays/scalars by default; bounded explicit streaming, projections, batch operations, and opt-in instrumentation. Prefer simple direct paths and reuse rather than many wrappers or parallel engines.
- Native-first, no deceptive emulation; composable structured expressions/definitions, parameterized SQL and existing explicit raw escape hatches. Do not add a convenience API for every combination. Native features without sufficient shared value can be supported by documented raw SQL, with explicit disposition/evidence instead of silently dropping inventory items.
- Security: parameterization, identifier validation, strict provenance, tenant/namespace ownership, safe native transactions, TLS, secret redaction, bounded input and resources. Preserve unknown COMMIT outcomes and no unsafe replay. Use xxh128/xxh3 for non-security identities only where collision contract permits; SHA3-256 for cryptographic digests where appropriate; keyed/authenticated contracts require appropriate MAC, constant-time comparison and security-specific rules. Do not replace secure existing formats merely for speed.
- GitHub Actions owns release qualification and uses Ubuntu-latest where supported. Required development QA, native transport, analysis and archive checks run throughout development. Defer performance workflow workers, PHPBench workers and sustained performance soaks for the 7.0 feature branch until development through P14 is complete. P03 runs after P14. Representative performance evidence still gates release readiness in P15.
- Each phase from P00 through P16 is one batch and one commit. Update the tracker in that commit and push it to the feature branch before starting the next phase. Fix failures at their source, review affected callers and preserve evidence for the exact revision. No auto-merge, no unrequested PR merge, no publication.

## 2. Pinned baseline and prior work

| Measure | Baseline |
| --- | --- |
| Main revision | 01a1038e558d1c6469c8d71b3f966af710619ac0 |
| Latest published release rechecked 2027-01-01 | 6.41.1 |
| Production PHP bytes, src/ | 1,582,284 (213 files; rechecked on PR #46 head 2027-01-01) |
| All tracked blob bytes | 3,220,411 |
| Historical Composer blob (old ranges; do not mutate baseline) | 431b648af4fb3eb3a7f68056bea638318b61bae1 |
| PHPForge reviewed blob | c1f68be02b22a4d3377b7be91f563b12e7f68955 |

Earlier comparison snapshot: DBLayer main 6004f892f212f63bfd67ae6d7e1605c42acdcae3 had 1,517,371 source bytes/206 PHP files. Illuminate/database 13.x at 29fed4c52e4eb031d89bd01c31441b0d58e6474a had 1,734,604 PHP bytes (958,065 excluding Eloquent directory); this is not installed dependency size or feature-equivalent/runtime evidence. Benchmark rather than infer performance. Reference [Illuminate](https://github.com/illuminate/database), [Doctrine DBAL](https://github.com/doctrine/dbal), [Phinx](https://github.com/cakephp/phinx) and raw PDO; no copying code without license review, no dependencies added.

### 2A. Approved 7.0 dependency targets — verified 2027-01-01

DBLayer 7.0 follows the now-published Runwire 5.0, ArrayKit 5.5, CacheLayer 4.3 and InterMix 12.0 releases. The historical 7.0 plan froze outdated constraints before these releases; this section replaces only that conflicting dependency policy. No production code or Composer manifest is changed in this planning revision. All existing require/require-dev names and their existing sections remain; keep the minimum PHP 8.4 contract and real 8.4/8.5/8.6 qualification. Platform requirements are not separately versioned Composer packages.

| Section | Dependency | Historical declaration | 7.0 target declaration | Verified latest / rationale |
| --- | --- | --- | --- | --- |
| require | php | ^8.4 | **^8.4** | Preserve supported PHP 8.x floor; qualify actual installed PHP 8.4/8.5/8.6, current compatible patch releases, no PHP 9 claim. Runwire optional integration also needs 64-bit PHP. |
| require | ext-filter | * | `*` | Existing native platform capability; preserve. |
| require | ext-pdo | * | `*` | Existing platform capability; preserve; qualify actual five-engine native PDO drivers. |
| require | infocyph/arraykit | ^5.4 | **^5.5** | [5.5](https://github.com/infocyph/ArrayKit/releases/tag/5.5), `c2b714ac3e4ddaf2e8b3166a67662dbf603d996d`. |
| require | infocyph/cachelayer | ^4.2 | **^4.3** | [4.3](https://github.com/infocyph/CacheLayer/releases/tag/4.3), `e4f284569180773b39d43280fe5d026cf8ae1ccc`. |
| require | psr/log | ^3.0.2 | **^3.0.2** | [3.0.2](https://github.com/php-fig/log/releases/tag/3.0.2), `f16e1d5863e37f8d8c2a01719f5b34baa2b714d3`; latest published release verified, unchanged. |
| require-dev | infocyph/intermix | ^11.3 | **^12.0** | [12.0](https://github.com/infocyph/InterMix/releases/tag/12.0), `63f0372d8af085f5f37885ac9c30aa36109fa477`. |
| require-dev | infocyph/phpforge | dev-main@dev | **dev-main@dev** | No latest stable GitHub release available; existing intended rolling [main](https://github.com/infocyph/PHPForge/tree/main), observed `c04e4e6134d4365198a79e69d64557754dce5e1f`; record resolved revision per run, not a pinned Composer constraint. |
| require-dev | infocyph/runwire | ^4.1.1 | **^5.0** | [5.0](https://github.com/infocyph/Runwire/releases/tag/5.0), `4656d6263f4690e70301add8de3efe26b599ed37`. |

Existing suggest keys (ext-pcntl, ext-pdo_mysql, ext-pdo_pgsql, ext-pdo_sqlite, ext-pdo_sqlsrv, infocyph/intermix, infocyph/runwire) remain in suggest only. Update version descriptions to InterMix 12.0 optional parameter-to-model conversion through enableAutoBind()/fromBoundValue(), Runwire 5.0 optional host-owned cancellation/deadline/coroutine backoff/lazy iteration. Do not make Runwire/InterMix mandatory, add PDO driver requirements, introduce other ecosystem or transitive dependencies, or freeze exact Git revisions in dependency constraints. Composer caret ranges can resolve later compatible releases; the displayed releases are the verified minimum intended target, not predictions. Recheck stable releases and real compatibility before final release; any later change outside authorized targets requires a recorded decision and requalification.

#### Dependency migration / integration tracker (P00/P04/P09–P11/P15–P16)

| ID | Task and acceptance | State |
| --- | --- | --- |
| DEP01 | Update existing four constraints and the two existing version-specific suggestions in one scoped implementation batch; preserve all other manifest fields/key sets/sections. CI checks the exact approved target manifest against the historical inventory, records actual resolutions and PHPForge revision, validates Composer schema, minimum PHP and real PHP 8.4/8.5/8.6 no-dev/dev install from clean package. No committed lock/pin or vendor edits. | Pending |
| DEP02 | ArrayKit 5.5: inspect all Collection, LazyCollection, DotNotation, DTO/hydration and array operations actually used by DBLayer, including Query/Repository, Repository/RepositoryQuery, query results, pagination/streaming and Support/ArrayNormalizer. Prefer direct native arrays for simple paths and existing 5.5 single-pass/replayable, bounded materialization/guards or strict hydration only where the contract requires and measured benefit exists. Preserve key/null/false/zero, precision, SQL typing, lazy iterator ownership and cleanup; do not automatically materialize or reimplement ArrayKit. Qualify large rows, composite-key chunking, lazy cancellation and shape failures against packaged 5.5. | Pending |
| DEP03 | CacheLayer 4.3: inspect actual Cache/CacheInterface integration, query result caching, ConnectionCacheIdentity, PrivateQueryCacheLockProvider, QueryBuilderCaching, transaction commit hooks and invalidation. Evaluate bounded batch/retention, fenced resolution, request memo and tier recovery via native provider capabilities; reuse supported primitives instead of duplicate DBLayer cache adapters/locks where safe. Prove DBLayer-owned dependency identity, transaction/write/unknown-COMMIT invalidation, concurrent fill/tag/delete races, namespace/tenant/role, replica freshness and fail-open/strict behavior. Do not assume all backends support fencing or use stale/negative cache policy to weaken database consistency. Qualify real supported CacheLayer 4.3 providers incl absent optional Runwire; record native Redis Cluster phpredis >=6.3.0 and changed DSN/acknowledged-write restrictions only where applicable, not new DBLayer requirements. | Pending |
| DEP04 | Runwire 5.0: inspect Connection/Concerns/ConnectionRunwire.php, RunwireBindingPolicy, connection checkout and deferred iterator paths, release-runwire-soak and provider tests against released RuntimeContext, RequestContext, CoroutineScope, TaskLocal and CancellationToken APIs. Preserve caller-owned runtime and carrier, nested binding identity, deadlines and cancellation including active task, cooperative retry/backoff, lazy iteration, event-loop ownership and deterministic release. Synchronous PDO remains blocking and cannot promise interruptible in-flight queries; no runtime creation, hidden global bind, task/loop ownership, inherited-socket activation or removed dedicated PTY assumptions. Verify Runwire absent, supported present, wrong runtime/PID, completed/expired/cancelled request, task cancellation, nested borrowed contexts and persistent-worker churn. | Pending |
| DEP05 | Combined Runwire 5.0 + CacheLayer 4.3 bridge: CacheLayer's released share() accepts explicit optional RuntimeContext and InterMix 12.0 forwards borrowed context without a global worker binding. Inspect ConnectionRunwire::executeRunwireBinding (historically forwards only if CacheLayer's runtime matches); evaluate explicit borrowed context forwarding when appropriate, without globally binding/releasing/flush of host-owned runtime or relaxing mismatched-carrier/runtime/transaction guards. Verify isolated contexts, no global binding, owner/borrower, correct request identity, nested scopes and cancellation, failure restoration, cache memo and invalidation across mixed tasks and workers. | Pending |
| DEP06 | InterMix 12.0: retain optional enableAutoBind()/fromBoundValue() integration and documented parameter-to-model conversion, actual repository/DTO/scope semantics, explicit caller-supplied identifiers, scalar/null/false/zero and error propagation. Test with released dynamic, strict compiled/source-free and hybrid runtime where supported, real Runwire 5/CacheLayer 4.3 scoped contexts and compatible PHP; no container service locator injected into DBLayer business objects, no implicit I/O or ORM expansion. Rebuild InterMix 12 artifacts/preloads, account for strict fallback rejection and changed imx12 cache keys in consumer guidance; do not modify InterMix code. | Pending |
| DEP07 | PSR-3 / PHPForge: retain psr/log ^3.0.2; verify existing Support/Logger and PSR LoggerInterface, structured/redacted context, exceptions and disabled logging overhead. Retain PHPForge dev-main@dev and existing reusable workflow, capture resolved revision/current engineering rules, require supported analyzer/test versions and fix valid diagnostics at root. Check latest actual platform/engine/extension matrix; no adding workaround dependencies, weakening detectors or pretending unsupported lanes passed. | Pending |
| DEP08 | Full package matrix and handoff: no-dev install with only required runtime deps; core DBLayer paths without InterMix/Runwire, individual opt-ins and joint 5.5/4.3/12.0/5.0 combination on all relevant PHP/engine lanes, clean consumer constraint resolution, explicit supported/unsupported optional cases. Verify real dependency API behavior and archived package, all existing docs/README/examples/upgrade and suggestion versions synchronized, exact-head install/tree/QA evidence and no unexpected transitive/workload regression. | Pending |

Use the published release SHAs above as evidence references and comparator identities, not mandatory Composer revision pins. Source-specific integration leads are planning audit targets, not claims of defects or completed work. DEP01–DEP08 are new dependency alignment tasks; existing 212 feature/audit IDs and 30 OPT targets remain intact. Reuse related CAC/CON/REP/PAG/DRV/OPT acceptance evidence rather than double-implementing overlapping concerns.

### SEM handoff — do not repeat completed work

PR [#45](https://github.com/infocyph/DBLayer/pull/45) merged into the pinned main, superseding the previous proposal to finish SEM on a separate 6.42 branch. Merge commit records SEM-01–06 implementation/documentation/mandatory QA and analysis complete at 383d2a6, release performance pending. Historical plan intentionally removed and retained in Git/PR history. The 7.0 branch inherits native index semantics, SQLite and restricted network CHECK comparison, namespace/visibility guards, semantic tests and docs; preserve that contract. Re-qualify on exact 7.0 head, verify inherited evidence and outstanding performance before final release. INT01–06 are inherited, not open duplicate implementations. No assertion that 6.42 was published. Any subsequent main changes must be reconciled deliberately with fresh evidence; do not overwrite branch or regress existing protections.

Other inherited capabilities: strict native atomic claims, transaction/savepoint ownership and unknown COMMIT handling, guarded DDL/migration recovery, repository policies, polymorphic/through/one-of-many and nested eager relations, DTO mapping, pruning, composite cursor pagination, native monitoring, query cache and process-local lease pools. Verify against actual source before adding anything. Existing features stay unless explicitly justified and approved for removal; documentation and regression evidence mandatory.

## 3. Execution phases and dependencies

P0/P1/P2 in the inventory are priorities, distinct from phase IDs. Every phase is pending until exact evidence exists. P0 safety findings block affected work immediately, irrespective of phase. Start with the baseline, audit and independently safe removals. Consolidate code whose contracts are changing in the batch that owns those contracts. Reconcile overlapping entries into one owner and one evidence record. P1 and P2 additions require a concrete use case and a review of existing structured and native paths before expanding the public API.

| Phase | Work and exit contract | State |
| --- | --- | --- |
| P00 | Pin the baseline, record the dependency and engine matrix, qualify development checks and define performance budgets and the evidence format. Schedule comparative measurements in P03/P15. | Development baseline complete. Performance gates deferred. |
| P01 | Entire source and touched tests/config/docs PHPForge audit; review every production file/type/method and call path (STR01), use installed tools, classify actual findings and freeze scope | Inventory and triage recorded. Owning phases carry the named fixes and consolidation proofs. |
| P02 | Remove independently proven redundant code. Assign deeper consolidation to the domain batch that owns the affected contracts. Track footprint and behavioral evidence for each change under STR01–STR10. | Two wrapper classes removed. Local and hosted development checks passed. |
| P03 | Hot/cold path and resource optimization using OPT01–30; establish A/A variance and A/B matched baseline, no regressions | Deferred until P14 is complete |
| P04 | Native capability metadata, errors and binding/value contracts, one classification mechanism, DRV/TYP | Native operational diagnostics and numeric bindings verified. Hosted development checks passed. Session-dependent capability, attribution and bulk limits are tracked with their owners below. |
| P05 | Query and mutation completeness: QB/MUT; one structured representation/compiler/executor, native flags and binding/provenance/dependency propagation | Child payload and mutation scope safety fixes implemented. Native-only additions still listed below. |
| P06 | Transaction/locking/concurrency and strict claims: TX/MUT15/REP11–12; ownership, fault and contention proofs | Writer-owned claims and verified PostgreSQL read-only mode implemented. Advanced lock modes and isolation coverage remain in the inventory below. |
| P07 | Schema definitions, native assets, snapshots and semantic verification: SCH/INT; inherited SEM preserved, read-only planning and authorized DDL | Deterministic base-table snapshots and pinned catalog reads implemented. Inherited semantic checks requalified locally. Advanced native definitions remain listed below. |
| P08 | Migration integrity, dependencies, checksums, baseline and explicit online/data operation lifecycle: MIG; failure/recovery qualification | MIG01–MIG13 complete. Local and hosted checks passed on the replacement P08 revision. |
| P09 | Explicit repository and relation completeness: REP; composite keys, atomic persistence, policy-safe pivot operations, no ORM | REP01–REP17 complete. Local and hosted development checks passed. |
| P10 | Pooling, replica and cache correctness and efficiency: CON/CAC; bounded state, no stale scope, no unsafe failover | CON01–CON14 and CAC01–CAC08 implemented. Native boundaries are recorded below. |
| P11 | Pagination, streaming and bulk I/O: PAG/MUT14; bounded memory, parameter/packet limits and cursor lifecycle | Pending |
| P12 | Selective advanced native features (full-text, spatial, vector, partition, advanced index and type candidates); justify native-only surface or raw path | Pending |
| P13 | Security, monitoring and telemetry: SEC/OBS; continuously enforce P0 safety and bounded diagnostics | Pending |
| P14 | Full re-audit across source, tests, configuration and docs; reconcile all 213 baseline source files plus new files/types/methods and STR/DEP/feature/OPT IDs, dependency target and approved public contracts | Pending |
| P15 | All five engines, PHP matrix, DEP08 real optional/combined packaged consumers, fault injection, isolated matched dependency comparisons and sustained hosted resource/performance qualification | Pending |
| P16 | Complete docs, dependency-version/optional integration upgrade guide, examples, exact-head acceptance, archive/approved manifest/structural reduction checks, release readiness; human approval for merge/tag | Pending |

## 4. Architectural and resource optimization tracker

Apply the complete 13 PHPForge families CORE/FLOW/PERF/COMPAT/TYPE/STRUCT/REQUEST/MEM/SEC/DATA/OBS/CONFIG/OPS plus EXEC-01–03 (not just selected rules). Especially CORE-01/02, FLOW-01/02/04, PERF-01–07, TYPE-01, STRUCT-02–17 (in particular STRUCT-02–06 for minimal cohesive types and STRUCT-08–13 for methods and call paths), REQUEST-01/02, MEM-01/07/09, DATA-01/02/03/06, CONFIG-01–06 and OPS-01/02/10/11. Structural review thresholds are review triggers, not proof of defects; no splitting merely to satisfy a metric, no arbitrary detector weakening. Document genuine rule conflicts and get explicit decisions. Inspect existing PHPForge commands before custom tooling.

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

### 4A. Mandatory whole-source structural consolidation tracker (P01/P02/P14)

User-directed objective: source code as minimal as possible, consolidate/remove classes, methods and files wherever justified. The production tree baseline on the unchanged 7.0 branch (before plan edits) is 213 src/ PHP files and 1,582,284 bytes. Total source byte cap remains 5,000,000; target minimum practical source, not 5 MB or a predetermined 2.5–3 MB build. Prefer net reduction from baseline where possible; if real useful feature additions offset reductions, distinguish removed redundant code from necessary added code and justify net delta.

| Existing source owner | Files | Raw tracked bytes | Primary review targets |
| --- | ---: | ---: | --- |
| Concerns | 2 | 3,695 | Shared helper reuse, remove no-value traits |
| Connection | 24 | 254,474 | Policy/lease/session/cache/stream/Runwire ownership; no unsafe pooling merges |
| DB.php | 1 | 54,291 | Facade forwarding and duplicate entry points |
| Driver | 25 | 164,078 | Compiler/driver shared semantics, native capability boundaries |
| Events | 8 | 17,614 | Event allocation/dispatch and meaningful notification contracts |
| Exceptions | 11 | 23,221 | Genuine typed error contracts, redundant wrappers |
| Migration | 13 | 58,193 | Ledger ownership, execution and native distinctions |
| Monitoring | 8 | 32,333 | Bounded diagnostics, eliminate redundant collectors |
| Pagination | 6 | 20,278 | Cursor/offset common machinery, preserve ordering/token security |
| Query | 22 | 265,598 | Payload, compiler/executor and result/cache flow |
| Repository | 26 | 277,890 | Explicit data operations, mutation/relations, common casts and policies |
| Schema | 48 | 300,900 | Catalog/semantic/DDL ownership and shared comparisons; preserve engine-specific proof |
| Security | 5 | 30,219 | Trust/validation, rate limiting and parameterization boundaries |
| Support | 12 | 52,441 | Helpers/normalization/bridges, avoid redundant types |
| Transaction | 2 | 27,059 | Transaction/savepoint/unknown-COMMIT ownership |
| **Total** | **213** | **1,582,284** | All production files receive a disposition; record actual type/method counts during P01. |

| ID | Consolidation task and acceptance | State |
| --- | --- | --- |
| STR01 | Inventory every tracked src file, class/interface/enum/trait/function, public/protected/private method, real callers/callees, generated/reflection/extension uses, public-contract status, hot/cold path and owning subsystem. Record exact raw bytes/LOC, files and symbols/methods, call depth/hops, duplicate responsibilities. Classify each retain (why), merge into cohesive owner, inline/remove, simplify, or measured keep. New files also enter ledger; no unclassified baseline file. | Pending |
| STR02 | Query/Driver compiler and executor consolidation: examine QueryBuilder, QueryPayload, query concerns, compiler and driver support types, structured expression bindings and source provenance. Reuse one canonical representation, shared validation and execution pipeline; remove trivial helper/forwarding layers and duplicated conversion where equivalent. Preserve distinct dialect-native syntax, bind/quote, classification, cache dependencies and every native capability test. Link QB/MUT/DRV/TYP and OPT01–08/25/26/29. | Pending |
| STR03 | Connection/DB/transaction/pool review: consolidate redundant facade-to-manager-to-owner dispatch and duplicated transaction/cache/retry/stream execution logic; retain real physical lease, writer/session/frame, native error/unknown COMMIT, Runwire optional and resource/security ownership boundaries. Remove dead internal methods only after callers migrated; link CON/TX/CAC/DEP04–05 and OPT19/26/29. | Pending |
| STR04 | Repository/relations/pagination review: reconcile overlapping repository wrappers, duplicated mutation/aggregate/through/filter/load paths and cast/normalization/iterator logic. Use cohesive owners and direct bounded operations where equivalent, retain explicit relation policies, composite key semantics, atomic/native guarantees and array-first results. No service locator, active record or ORM expansion. Link REP/PAG/MUT/DEP02/06. | Pending |
| STR05 | Schema/migration review: audit all 48 schema and 13 migration files, catalog/query/comparison/dialect/writer, SQLite scanners and network native semantic owners. Reuse genuinely shared metadata/value normalization and DDL primitives, collapse redundant pass-throughs or one-off helpers; retain SEM-01–06/native proof, exact namespaces, session/writer/transaction and dialect-specific syntax or comparison differences. No generic SQL parser or unsafe abstraction blanket. Link SCH/INT/MIG and OPT13/27/29. | Pending |
| STR06 | Security/Support/Events/Exceptions/Monitoring/Concerns review: consolidate duplicated helpers, one-use wrappers/validators/results/notifications and no-value interfaces/traits/enums only when their ownership and security contracts permit. Prefer cohesive private methods and typed constants to gratuitous new classes; preserve PSR-3 boundary, error semantics, opt-in bounded diagnostics, secret isolation and meaningful independent responsibilities. Link SEC/OBS/DEP07 and OPT12/15–18. | Pending |
| STR07 | Remove proven unused/duplicate internal symbols, methods, files, branch paths and obsolete API shims. Verify all real callers (including generated artifacts, reflective/dynamic calls, downstream/public consumers and tests), update callsites and docs, identify intentionally approved public changes with replacements and migration. No unnecessary compatibility wrappers for approved breaking changes; no deletion solely to reduce count. | Pending |
| STR08 | Apply a strict new-type/method/file budget across all implementation phases: document independent responsibility, caller and purpose for each added type/interface/enum/trait/public method. Use existing cohesive owner or private method/direct call by default; do not split merely to meet local complexity thresholds, merge unrelated owners or remove real extension/security/transaction boundaries. Use native PHP/SPL only where correct and measured; no class proliferation, redundant DTO conversions or redundant validation after proven trusted normalization. | Pending |
| STR09 | After each consolidation batch, verify equivalent behavior and affected caller coverage using actual hosted tests/QA/analysis, same native-engine parity and faults; profile representative hot-path changes, record per-batch source bytes/file/type/method and call-hop deltas. Maintain tracker, review full tree in coherent 50–100-file groups if feasible, one scoped task/batch per commit, no generic duplicate audits or superficial renaming. | Pending |
| STR10 | Final structural audit: account for every baseline and added production file and type/method disposition, report before/after raw source bytes, LOC, file/class/interface/trait/enum/function counts, public/protected/private method counts, call hops, archive and loaded symbols/OPcache/RSS separately. Target minimum practical source with net reduction in unnecessary abstractions; every retained/new type and any material net growth requires justification. Verify exact candidate within original 5,000,000-byte maximum and no correctness, security, feature, native engine or measured RPM sacrifice. | Pending |

STR01–STR10 are tracked structural obligations, not a separate feature expansion. Use OPT01–OPT30 and domain tasks as the canonical implementation evidence for overlapping work so structural consolidation does not duplicate already-completed work. No size win may be claimed merely from deletion of tests/docs or moving production code out of src/.

## 5. Complete feature and engineering inventory

The original conversation described 201 candidates, but the enumerated IDs total **212** (15 groups); all are retained below, plus 30 optimization audit targets. The 8 DEP and 10 STR obligations in §2A and §4A are tracked separately; do not renumber or duplicate the existing inventory. The 212 candidates are NOT 212 verified missing features. Missing/Partial/Audit are initial hypotheses from API/source/doc review, not final classifications; verify on current exact revision, especially inherited/changed APIs. Inherited = already implemented per PR #45, requalification remains pending. P0 blocks affected implementation/release; P1 practical core scope; P2 advanced candidate subject to measured value and native support. State for non-inherited entries is Pending. All must receive a final disposition: implemented, already covered with evidence, consolidated into canonical ID, satisfied by documented native/raw path, or explicitly approved out-of-scope with rationale. No silent deletion. No new packages or ORM to satisfy any row. Method names illustrative, not prescribed.

### Query builder (P05)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| QB01 | P1 | Partial | Scalar SELECT subqueries | Derived FROM sources verified. Scalar predicates share the same child payload. Scalar SELECT-list projections remain open. |
| QB02 | P1 | Missing | Structured scalar subquery comparisons | A builder operand in `where()` compiles through the same child payload. Native single-row and single-column rules apply. Verified on five engines. |
| QB03 | P1 | Partial | IN and NOT IN subqueries | `whereIn()` and `whereNotIn()` accept a builder operand. Verified on five engines. |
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
| QB23 | P2 | Partial | Structured query component replacement/removal | Verified projection and source replacement discard their superseded bindings. Attached child queries and join conditions now use read-only components. |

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
| MUT09 | P1 | Partial | Joined UPDATE/DELETE | Structured mutations reject ignored join scopes before issuing SQL. Documented explicit SQL route for dialect-specific joined writes. |
| MUT10 | P1 | Partial | CTE-backed mutations | Structured mutations reject ignored CTE scopes before issuing SQL. Documented explicit SQL route for dialect-specific CTE writes. |
| MUT11 | P2 | Audit | DEFAULT VALUES and per-column DEFAULT | Pending |
| MUT12 | P2 | Missing | Explicit identity override for imports | Pending |
| MUT13 | P1 | Partial | Strict native-only mutation projections | Pending |
| MUT14 | P2 | Missing | Native bulk ingestion and streaming export | Pending |
| MUT15 | P0 | Audit | Strict repository create-or-get; consolidate with REP11/12 | Reuses the existing native claim path and verifies the visible row inside the writer transaction. |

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
| INT01 | P0 | Inherited | Native index member semantics (SEM-01) | Inherited behavior requalified in the local native suite. |
| INT02 | P0 | Inherited | Native index and primary-key comparison (SEM-02) | Inherited behavior requalified in the local native suite. |
| INT03 | P0 | Inherited | SQLite CHECK semantic verification (SEM-03) | Inherited behavior requalified in the local native suite. |
| INT04 | P0 | Inherited | Network CHECK semantic verification (SEM-04) | Inherited behavior requalified in the local native suite. |
| INT05 | P0 | Inherited | Five-engine catalog qualification (SEM-05) | Local coverage passed across five engines. |
| INT06 | P0 | Inherited | SEM documentation and QA/analysis; release performance remains pending (SEM-06) | Strict documentation and local checks passed. Exact release qualification remains P15. |
| INT07 | P1 | Partial | Complete table schema descriptors | Snapshot combines native columns, primary key, physical indexes, foreign keys and CHECK rows with a verified writer and physical table. |
| INT08 | P1 | Missing | Whole-schema snapshots | `SchemaManager::snapshot()` enumerates current visible base tables or captures an explicit table list. DDL must be quiescent during the capture. |
| INT09 | P1 | Missing | Deterministic schema serialization | Sorted qualified table keys and native member order. JSON serialization order verified across five engines. |
| INT10 | P1 | Partial | Whole-schema drift comparison | Snapshot arrays expose observed differences. Native semantic equivalence continues to use the specialized comparison APIs. |
| INT11 | P1 | Missing | Read-only schema change planning | Existing `toSql()` compiles an explicit Blueprint change for review. A generated drift-to-DDL plan remains open. |
| INT12 | P1 | Partial | Schema dependency graph inspection | Ordered foreign-key edges are included in snapshots. Other native object dependencies remain open. |
| INT13 | P2 | Missing | View, sequence and partition introspection | Pending |
| INT14 | P1 | Audit | Generated-column expression verification | Pending |
| INT15 | P1 | Audit | Default-expression semantic verification | Pending |
| INT16 | P1 | Partial | Identity and sequence verification | Pending |

### Migration infrastructure (P08)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| MIG01 | P0 | Missing | Explicit immutable migration checksums | Implemented. A deployment-supplied SHA3-256 digest is stored with every checksum-enabled applied row and durable apply marker. Canonical IDs preserve the original physical key for legacy ledgers. |
| MIG02 | P0 | Missing | Detect modified applied migrations | Implemented. Mismatched and omitted recorded digests fail before migration callbacks. Status distinguishes pending, verified, mismatched, and unverified checksum-enabled history. Legacy adoption takes explicit authorization and proof. |
| MIG03 | P1 | Missing | Explicit migration dependencies | Implemented. The manifest orders registered prerequisites before dependents. Apply skips branches behind unmet conditions. Rollback validates the selected dependency closure and reverses its order. |
| MIG04 | P1 | Missing | Dependency cycle detection | Implemented. Manifest compilation rejects missing prerequisites, duplicates, self-dependencies, and cycles before the runner opens a ledger. |
| MIG05 | P1 | Partial | Targeted execution by identifier | Implemented. `run(target: $id)` selects the target and its transitive prerequisites. Stepped mode keeps their rollback batches distinct. |
| MIG06 | P1 | Partial | Per-operation transaction policy | Implemented. Apply and rollback accept independent transaction requirements. Unsupported transactional DDL fails in preflight. Nontransactional paths require verified writer autocommit. |
| MIG07 | P1 | Missing | Explicit irreversible migration contracts | Implemented. A rollback selection containing an irreversible migration or an adopted baseline fails before invoking any rollback callback. |
| MIG08 | P1 | Missing | Authorized migration baseline adoption | Implemented. Authorized adoption records a dependency-closed baseline into an empty ledger in one DML transaction. MySQL-family adoption verifies an InnoDB ledger. Legacy applied checksum adoption also remains supported. |
| MIG09 | P1 | Missing | Schema snapshot bootstrapping | Implemented. Adoption compares a supplied native snapshot for explicit logical tables on the pinned writer. A mismatch creates no history. The contract covers the snapshot’s table metadata and requires operator verification of other effects. |
| MIG10 | P1 | Partial | Impact/destructive-operation classification | Implemented. Direction-specific destructive declarations require explicit authorization for the selected set before schema changes. Existing reset, refresh, and fresh authorization is preserved. |
| MIG11 | P1 | Missing | Bounded checkpointed data migration contract | Implemented. `MigrationContext::runChunks()` limits attempts and commits each DML batch with its cursor. Interrupted work requires operator recovery. The application owns the cursor table and resumable callback. |
| MIG12 | P0 | Partial | Post-migration semantic verification | Implemented. Apply and rollback can verify their postconditions on the original writer before ledger finalization. A false proof rolls back transactional work or retains the durable marker. |
| MIG13 | P1 | Partial | Nontransactional online DDL lifecycle | Implemented. Native DDL runs on a pinned autocommit writer through the existing schema execution and cache invalidation path. PostgreSQL concurrent index create/drop, writer loss at dispatch, and direction-specific recovery are covered. |

### Transactions, locks and concurrency (P06)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| TX01 | P1 | Missing | Transaction isolation-level API | Pending |
| TX02 | P0 | Partial | Strict verified read-only transactions | PostgreSQL mode verified on the writer before event or callback dispatch. Native writes fail with SQLSTATE 25006. Nested requests and other drivers fail before callback execution. |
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
| TX13 | P0 | Partial | Typed native constraint/concurrency errors; consolidate with DRV05-11 | Transaction failures retain native diagnostics. Repository race handling uses the native claim outcome and writer visibility. |
| TX14 | P1 | Partial | Atomic conditional state transitions | Pending |
| TX15 | P1 | Partial | Strict compare-and-swap | Pending |

### Driver capabilities and native errors (P04)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| DRV01 | P0 | Partial | Server-version-aware capabilities | INSERT and UPSERT projection checks use the active writer version; P05 owns remaining query-operation coverage. |
| DRV02 | P1 | Partial | Operation-specific capabilities | INSERT and UPSERT are distinguished. Mutation expansion belongs to P05. |
| DRV03 | P1 | Missing | Extension-dependent capabilities | Pending |
| DRV04 | P0 | Partial | Actual session capability verification | Projection checks use PDO metadata from the writer. Claim eligibility remains catalog- and session-dependent in P06. |
| DRV05 | P0 | Partial | Unified native SQLSTATE classification | Structured constraint and operational diagnostics share the existing driver profile and DBException metadata. |
| DRV06 | P0 | Partial | Typed unique violations | Verified across five native engines. |
| DRV07 | P0 | Missing | Typed foreign-key, CHECK and NOT NULL violations | Verified across five native engines, including the shared SQL Server FK/CHECK classification. |
| DRV08 | P0 | Partial | Typed deadlock and serialization failures | Structured classifications verified for the native metadata fixtures. P06 owns live contention and replay checks. |
| DRV09 | P1 | Partial | Typed timeout and cancellation outcomes | Live PostgreSQL timeout verified as `cancelled_or_timeout`. SQL Server and MySQL-family metadata fixtures cover specific lock and client outcomes. |
| DRV10 | P0 | Partial | Typed connection loss and unknown execution outcomes | Native diagnostic kinds verified with metadata fixtures. P06/P10 own execution-context and physical-session failure proofs. |
| DRV11 | P1 | Partial | Native constraint identity extraction | P06 owns claim attribution. Generic PDO SQLSTATE and error numbers identify failure kinds, with target identity requiring additional evidence. |
| DRV12 | P1 | Partial | Accurate parameter, statement and payload limits | Existing conservative parameter and SQL bounds reviewed. P11 owns actual session and bulk payload qualification. |

### Parameter and database value contracts (P04)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| TYP01 | P1 | Partial | Explicit typed parameters | Pending |
| TYP02 | P1 | Partial | Portable temporal parameter normalization | Pending |
| TYP03 | P1 | Partial | Precision-safe decimal binding | Float binding preserves binary64 precision on five engines. Native DECIMAL(38,18) string casts verified on four engines. SQLite exact decimal storage uses TEXT. |
| TYP04 | P0 | Audit | Large/unsigned integer normalization | Signed BIGINT boundary verified on five engines. MySQL-family unsigned bounds verified with explicit SQL character-to-unsigned conversion. |
| TYP05 | P1 | Partial | Binary and LOB contracts | Pending |
| TYP06 | P2 | Partial | Streaming large binary reads/writes | Pending |
| TYP07 | P1 | Partial | Native JSON encoding | Pending |
| TYP08 | P2 | Missing | PostgreSQL native arrays | Pending |
| TYP09 | P2 | Partial | Native enum types | Pending |
| TYP10 | P1 | Partial | Opt-in extensible type converters | Pending |
| TYP11 | P1 | Partial | Configurable temporal result normalization | Pending |
| TYP12 | P0 | Audit | Cross-driver numeric normalization | Native float, integer and decimal contracts verified under low PHP precision. Native numeric types, SQL affinity and PDO fetch semantics remain explicit. |

### Explicit repositories and relations (P09)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| REP01 | P1 | Partial | Composite primary keys | Composite metadata uses the database’s declared ordered key columns. Lookups require the full named tuple. |
| REP02 | P1 | Partial | Composite foreign-key relation loading | Direct paired-column relations use full tuples for eager loading and grouped aggregates. Same-connection filters correlate every pair. |
| REP03 | P1 | Partial | Composite-key persistence/deletion | Find, create, claim, optimistic update, save, delete, and restore use the complete primary key. Scalar cursor and pruner limits are documented. |
| REP04 | P1 | Missing | Explicit pivot attach | Attaches through the native exact-key claim path with declared pivot payload, fixed scope, and visible endpoints. |
| REP05 | P1 | Missing | Explicit pivot detach | Detaches the exact parent and related key within the pivot and endpoint scope. |
| REP06 | P1 | Missing | Atomic pivot synchronization | Atomic bounded synchronization verifies endpoint visibility, locks the parent on supported engines, and reconciles additions, deletions, and attributes under the writer transaction. |
| REP07 | P1 | Missing | Explicit pivot attribute updates | Updates only declared pivot attributes, with ownership columns and fixed filters reserved. |
| REP08 | P1 | Partial | Structured pivot filtering/ordering | Structured bound equality and order share one pivot owner. Same-connection existence uses the native subquery path. |
| REP09 | P1 | Partial | Nested relationship existence filters | Dotted existence and absence paths preserve each supported direct relation’s constraints. Relation predicates bind at the leaf. |
| REP10 | P1 | Partial | Nested relationship aggregates | Same-connection direct paths aggregate leaf rows through native joins and group by the root relationship keys. |
| REP11 | P0 | Partial | Strict database-backed create-or-get | Connection and table repositories share writer-owned native claim and strict scoped read-back. Table metadata, casts, and commit hooks apply on creation. |
| REP12 | P0 | Partial | Strict atomic update-or-create | Table and fluent update-or-create reuse the writer transaction, row lock, exact identity update, and strict scoped read-back. |
| REP13 | P1 | Partial | Native mutation projections in repository | Repository INSERT projection returns the named native field with write policy and hooks. Unsupported drivers fail before the write. |
| REP14 | P0 | Audit | Policy application across bulk mutations | Grouped read and write predicates preserve tenant and repository constraints. Scoped by-ID writes and pruning retain selection predicates. Set-based updates reuse shared cast and tenant checks. |
| REP15 | P1 | Audit | Commit-aware mutation hooks | Atomic claim and projected create share create lifecycle and commit callbacks. Existing nested-rollback and counted-operation hook cases are requalified. |
| REP16 | P0 | Audit | Tenant and scope enforcement for relation mutations | Pivots require same-connection visible endpoints and matching tenant scope. The writer rejects protected key changes and rolls back on partial failure. |
| REP17 | P1 | Audit | Bounded relation memory and parameter usage | Tuple batches account for column count and fixed bindings. Pivot sync caps both input and current links. Native same-connection existence avoids materializing keysets, and fallback filters enforce the binding budget. |

### Connection and pooling (P10)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| CON01 | P0 | Partial | Supported native session sanitation | Baselines compare native identity and effective session settings on all five engines. Supported enforcement switches are restored before comparison. |
| CON02 | P0 | Partial | Unsafe session-local object detection | Retire handles for observed session mutations, supported catalog checks, or explicit `markSessionChanged()`. Opaque PDO use requires explicit notification or a dedicated handle. |
| CON03 | P0 | Partial | Stale connection reference protection | Tokenized release permanently retires the logical connection. A new lease can reuse the same sanitized physical handle. Legacy bare checkouts remain strictly scoped. |
| CON04 | P1 | Partial | Bounded acquisition waiting | Checkout can wait for the same bounded pool with a caller-owned pause function. Immediate exhaustion remains the default. |
| CON05 | P1 | Partial | Deadline-aware acquisition | A finite monotonic deadline bounds slot waiting and is checked again after an idle health probe. Native driver calls retain their own I/O timeouts. |
| CON06 | P1 | Audit | Maximum native connection lifetime | Monotonic expiration applies to idle acquisition and release. Moving a native handle to a new logical checkout preserves its slot age. |
| CON07 | P1 | Partial | Graceful pool draining | Draining closes idle capacity and rejects new acquisitions for that name while existing owners finish. |
| CON08 | P1 | Partial | Safe credential rotation | Future acquisitions use a new configuration generation. Old active handles count toward capacity and retire at release. |
| CON09 | P1 | Partial | Explicit per-query read consistency | `onWriter()` pins materialized reads, including structured children requiring a stricter route. Iterators reject explicit routing before opening a cursor until P11 qualifies streaming. |
| CON10 | P1 | Missing | Replica-lag-aware routing | Optional bounded native lag evidence on PostgreSQL, MySQL, and MariaDB. Unknown, non-streaming, or excessive lag falls back to the writer. |
| CON11 | P2 | Missing | Replica consistency tokens/position barriers (native optional) | PostgreSQL captures system, timeline, and WAL position on the writer. A physical standby must prove the requested position. An unrelated position is rejected on both routes. |
| CON12 | P1 | Partial | Explicit primary endpoint failover policy | `primary_only` and role-validated `ordered` writer strategies preserve the existing random default. Native disconnect during a write blocks query replay even under a custom retry policy. |
| CON13 | P1 | Partial | Endpoint role validation | Native role verification is optional on the four network engines. PostgreSQL standby and writer roles were exercised with physical replication. SQLite rejects this option. |
| CON14 | P1 | Partial | Pool exhaustion and acquisition telemetry | Bounded counters distinguish immediate exhaustion, a checkout that waited, and deadline expiry. |

### Result cache correctness (P10)

| ID | Priority | Initial assessment | Candidate / acceptance scope | State |
| --- | --- | --- | --- | --- |
| CAC01 | P1 | Partial | Structured subquery dependency extraction | Recursively extracts logical dependencies from derived sources, joins, and structured WHERE and HAVING queries. |
| CAC02 | P1 | Partial | CTE and union dependency extraction | Traverses structured UNION arms and CTE bodies while respecting CTE aliases and visibility. |
| CAC03 | P1 | Partial | Explicit raw mutation invalidation dependencies | `statementWithDependencies()` accepts explicit logical table dependencies and defers invalidation to the commit boundary. |
| CAC04 | P0 | Audit | Population vs concurrent invalidation race | Native integration proof verifies that CacheLayer's generation check prevents stale publication when a dependency is invalidated during the SELECT. |
| CAC05 | P0 | Partial | Replica-lag-aware cache population | Replica-routed and position-guarded queries bypass result caching. An explicit writer read can cache only inside its eligible result scope. |
| CAC06 | P0 | Audit | Invalidation failure recovery | A failed invalidation is surfaced and queued within the cache instance's bounded recovery state. Reads fall back to SQL until recovery. An overflow requires cache namespace recovery. |
| CAC07 | P0 | Partial | Native role/session cache isolation | Versioned keys include effective writer endpoint, role and schema. Observed or explicitly declared session drift bypasses population and reuse. |
| CAC08 | P0 | Audit | Cross-connection dependency consistency | An explicit shared deployment scope invalidates across independently named connections. SQLite memory handles remain isolated. Foreign or opaque scope requires explicit tags. |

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
- **Schema/migrations:** preserve native semantic evidence and exact namespace/writer ownership. Read-only snapshots/change plans, no auto-repair. New DDL asset descriptors reuse existing Blueprint/dialects and semantic compare. Compare supported semantics only, explicit unknown/unsupported; no executing catalog expressions, stripping meaningful casts/collations, sample-based proof or production temporary DDL for verification. SQLite reconstruction is opt-in, explicit, audited for dependencies, triggers, indexes, foreign keys, copy integrity, transaction ownership, rollback and post-validation; refuse when not provable. Native online/concurrent DDL uses appropriate transaction policy and recovery ledger. Immutable explicit migration checksums (not reflection-based source discovery), dependency validation, authorized baselines, interrupted-recovery evidence and upgrade path. Treat existing rows without historical checksums as unverified until explicit adoption. Test upgrade and recovery from legacy ledgers with both interrupted apply and interrupted rollback markers. Checkpointed data migration support only if bounded core primitive suffices; no workflow engine. No silent destructive SQL.
- **Repositories/pagination:** preserve explicit bounded relations, scoped mutations, composite keys, casts, optimistic locking, soft deletes and DTO opt-in; no hidden I/O. Pivot sync uses explicit writer-owned transaction with uniqueness/tenancy and deterministic operations; cross-connection atomicity not promised. Keyset tokens bind scope/filter/order/type/collation and preserve signed security contract; no offset substitution. Test stable order, duplicates, NULLs, large data, scope bypass and concurrency.
- **Connection/cache/runtime:** use the approved CacheLayer 4.3 + optional Runwire 5.0 integration and DEP03–DEP05 ownership/cancellation matrix; physical-handle/session identity, lease generations, safe cleanup and explicit raw boundaries; fail closed/discard unsafe sessions where observable, document limits where not provable. No universal reset promise. Deadlines/cancellation truthful for synchronous PDO; no fake async. Replica routing only with proven consistency policy, no replay of uncertain writes. CacheLayer owns adapters/TTL/locks/stampede; DBLayer owns dependency identity/commit-safe invalidation; prove race/failure/replica boundaries, reject stale or ambiguous scope, external writes documented. Bound pools, metadata, log/telemetry, statement caches and worker state.
- **Security/observability:** prioritize structural SQL/provenance, native integrity, explicit trust/tenant boundaries over accumulating regex heuristics. Adversarial tests include injection, raw escape hatches, malformed metadata, session replacement, invalid identifiers, role/namespace collisions, hidden errors, secrets, TLS and isolation. Opt-in bounded metrics, no credentials/bindings leaked; instrumentation disabled should avoid expensive allocations, clocks, formatting and I/O unless required by contract. No dashboard or monitoring server.

## 7. Performance, resource and release gates

PHPForge PERF-01–07 authoritative. Baseline against pinned main and separately record the published package baseline. Keep historical manifest intact and use separate clean baseline/candidate dependency installations: baseline Runwire ^4.1.1 / InterMix ^11.3 constraints may not resolve against the new 5.x/12.x targets; do not force incompatible versions or pretend those dependency versions match. Calibrate A/A on the exact baseline with the same resolved dependencies twice; compare end-to-end old supported stack vs new stack, and isolate DBLayer changes using matched compatible dependencies/feature settings where resolvable within declared constraints. Record dependency-only impact or mark inseparable comparisons explicitly. Do not edit baseline manifests/vendor or misattribute upstream changes to DBLayer source gains; raw PDO, Illuminate Query Builder (not Eloquent) and Doctrine DBAL are comparison fixtures. Compare matched behavior, engine/server, native client, PHP build/version, OPcache/JIT, Composer production-only install, dataset/distribution, query, transaction isolation, cache state, runtime, hardware, concurrency and correctness. No comparing cached vs uncached, different durability or partial responses; avoid claiming full Laravel measurements from a DB component test. Use existing PHPBench and release-performance workflows/scripts; no new DBLayer dependencies. Benchmark references in isolated external fixture Composer manifests only.

Record three comparison points: the pinned 6.x source and old stack, the dependency-only 7.0 revision and new stack, and the candidate on the same new stack. Verify resolved dependency identities before attributing performance changes to DBLayer source. Calibrate runner variance before source optimization.

The existing matched host workload allows up to 2% median paired successful-RPS regression per concurrency. The median p95 ceiling is the greater of 115% of baseline and baseline plus 1 ms. The median peak RSS ceiling is the greater of 120% of baseline and baseline plus 8 MiB. Workload and worker-process errors must remain zero. Other workloads retain their own resource budgets and acceptance evidence.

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
- Keep existing required QA/analysis and native integration checks on PHP 8.4/8.5/8.6 and five supported engines; record engine/driver versions and exact revision. CI gates: approved 7.0 dependency declaration freeze (exact DEP01 target values, unchanged package keys/sections), standalone/optional/joint package matrix (DEP08), structural consolidation and source-byte cap (STR01–10), relevant lint/static/security/formatting/tests, native positive/negative semantics, failure injection, docs/examples, benchmark/resource evidence. No weakening scans, test removal, fake baselines or treating pending checks as passed. Full release qualification required even if deferred during early non-hot-path batches.
- Security and feature superiority are claims requiring scoped evidence; document unsupported cases, attack/fault model, comparable SQL coverage and verified workloads. No blanket fastest/most secure claim from microbenchmarks or a green test suite.

## 8. Batch execution, rule checklist and evidence register

Use one commit for each phase. Collect its implementation, verification and tracker updates in that commit, then push before starting the next phase. Existing PHPForge commands come first (FLOW-04). Identify scope, approved changes, affected callers, preserved contracts and applicable rules before work. Review automated edits, keep verification concurrency bounded and record failures or limitations against the revision tested. The tracker identifies validation still pending for a pushed phase. Keep original IDs stable and add IDs for new findings.

| Batch | Inventory IDs / reviewed paths | Rule ID + ruling / boundary | Required evidence | Result / status | Commit / CI |
| --- | --- | --- | --- | --- | --- |
| PLAN-01 | Master plan, pinned main, Composer, PHPForge, SEM handoff | EXEC-01/03 scope and evidence; CORE-01 change discipline; CONFIG-02 dependency boundary | Branch ancestry, plan read-back, only plan changed | Plan recorded; verification via GitHub read-back after commit; no implementation/test claim | This planning commit |
| PLAN-02 | 2027-01-01 ecosystem alignment and minimal-source consolidation plan; DEP01–08/STR01–10 | EXEC-01/03, CORE-01, CONFIG-02, STRUCT-02–06 | Verified releases/declarations and source tree baseline; branch plan read-back, only plan changed | Plan revision recorded; implementation and QA not started | This plan update |
| P00-02 | Remove third-party downstream-library CI; record ownership and review decisions | CORE-01, FLOW-02, EXEC-03 | Workflow and its dedicated test removed. The remaining DBLayer workflow setup test passes locally (1 test, 6 assertions). DBLayer package qualification remains a release gate. | Verified locally; hosted pending | — |
| P00-03 | Benchmark comparison inputs | PERF-03/07, EXEC-03 | The release workflow uses the pinned 7.0 base, accepts an exact comparison SHA and records production package identities. The local diagnostic matched all six dependencies. Median absolute A/A variation at 1/2/4 workers was 3.2%/1.8%/2.5%. The initial hosted A/B budget step failed. The hosted A/A budget step passed. | Repeat and qualify performance after P14 | [A/B run](https://github.com/infocyph/DBLayer/actions/runs/53128901236), [A/A run](https://github.com/infocyph/DBLayer/actions/runs/53129055982) |
| P00-01 | Baseline and development CI evidence | PERF-01–07, MEM-09, DATA-01, OPS-01, CONFIG-02 | Recorded the pinned source inventory, original and target manifest, native versions, package checks and development QA. Automatic DBLayer 7 PR performance jobs and PHPForge benchmark workers are deferred by maintainer direction. | Development baseline complete. See P03/P15 for open performance gates. | This phase commit |
| DEP01–DEP08 | Existing dependency alignment and integration matrix | CONFIG, COMPAT, CORE, DATA, OPS, EXEC | Exact resolved versions and clean installs, actual provider/host tests, target freeze | Pending | — |
| DEP01-01 | Approved Composer declarations and integration docs | CONFIG-02, COMPAT-01, EXEC-03 | PHP 8.5.4 resolved ArrayKit 5.5, CacheLayer 4.3, InterMix 12.0, Runwire 5.0 and PHPForge `c04e4e6134d4365198a79e69d64557754dce5e1f`. Added a test for exact package ranges and optional dependency names. Strict Sphinx and standalone DBLayer archive installs passed in core, Runwire, InterMix and combined modes. | PHP 8.4/8.6 and hosted qualification pending | — |
| DEP05-01 | Borrow the explicit DBLayer host context in CacheLayer | DATA, OPS, STRUCT-11 | The new regressions reproduced missing CacheLayer context and foreign runtime acceptance. Local Runwire and InterMix tests passed after the change (18 tests, 148 assertions). | Hosted soak and complete DEP05 matrix pending | — |
| STR01–STR10 | Whole-source minimality, all file/type/method dispositions | STRUCT-02–17, PERF, CORE, EXEC | Exact before/after source/symbol/method/call-depth counts, approved removals, behavioral and hosted performance evidence | Pending | — |
| P01-01 | Bring the baseline into compliance with installed PHPForge | FLOW-02, TYPE-01, COMPAT, EXEC-03 | Record PDO statement row types, generate per-test cursor keys and apply checked Rector corrections. PHPStan, Psalm and Rector passed in local PHPForge runs. | Verified locally; hosted pending | — |
| P02-01 | Consolidate facade event handling and immutable capability copies | STRUCT-02/05/06/08/11, OBS, EXEC-03 | Two facade bridge classes removed. One observable dispatch path remains in the existing support owner. Graphify verified the prior bridge relationships. Seven immutable driver flag copies share one constructor path. Focused regression suite passed (117 tests, 2,090 assertions). | Verified locally; hosted equivalence and performance pending | — |
| P04-01 | Native constraint kinds and transaction error classification (DRV05–08, TX13) | TYPE-01, DATA-01, STRUCT-11 | Graphify traced the exception-to-driver dependency. Five native engines reproduced the constraint codes. Reused the classifier for SQLite extended codes, preserved SQL Server ambiguity and shared the deadlock/retry dispatch. Focused native and retry suite passed (150 tests, 1,083 assertions). | Hosted qualification pending; timeout, unknown execution and constraint identity tracks remain open | — |
| DEP08-01 | DBLayer package workflow | CONFIG-01/02, COMPAT-01, EXEC-03 | Build the actual Composer archive, verify its runtime file inventory and install it in DBLayer-owned fixtures with each optional dependency combination. | All four archive lanes passed locally on PHP 8.5.4. Hosted PHP 8.4/8.5/8.6 matrix pending. | — |
| P02-02 | STR03-01 and STR06-01 | STRUCT-03/05/07/11, FLOW-02, EXEC-03 | Graphify and source search confirmed the ownership and callers. Cancellation and deadlines now run in `ConnectionInternals`. The `DB` facade owns the replacement guard for both entry points. The focused suite passed 250 tests and 3,488 assertions. SQLite probes passed both active-transaction guard paths and successful replacement. Source is 209 PHP files and 1,575,820 bytes, down two files and 1,121 bytes from P01. | Verified locally. Performance qualification deferred to P03/P15. | This phase commit |
| P04-02 | DRV05–10, TYP03/04/12, native PDO binding and SQL Server plan literals | TYPE-01, DATA-01, STRUCT-11, EXEC-03 | Graphify confirmed DBException and DriverProfile ownership. Default PDO coercion rounded a binary64 value at PHP precision 14 before the fix. Five native engines passed the low-precision float and BIGINT regressions. Four verified exact decimal strings and two verified unsigned BIGINT. PostgreSQL generated SQLSTATE 57014 on a live query timeout. Focused tests passed 23 cases and 74 assertions. | Verified locally. Extension and advanced value contracts remain open. Performance qualification is deferred to P03/P15. | This phase commit |
| P05-01 | QB01–03/23, MUT09–10, STR02, OPT03/04 | DATA-01, STRUCT-05/11, TYPE-01, EXEC-03 | Graphify traced eager binding capture and late child compilation. Child SELECT, JOIN, CTE, UNION, EXISTS and nested WHERE registrations now retain snapshots. Scalar and membership predicates reuse that path. Complex joins share the structured compiler. Unsupported structured UPDATE and DELETE scopes fail before SQL execution. Repository read ordering still works with single-table mutations. Production source fell by 391 bytes. | Focused native and query suite passed 377 tests and 5,982 assertions. Strict Sphinx passed. Hosted qualification pending. | This phase commit |
| P02/P04 hosted | Exact-revision development checks | EXEC-03, FLOW-02 | Documentation, native transport, Security & Standards and package lanes completed on the pushed commits. Both performance runs were skipped as scheduled. | Verified. | [P02 QA](https://github.com/infocyph/DBLayer/actions/runs/53157287066), [P04 QA](https://github.com/infocyph/DBLayer/actions/runs/53158571572) |
| P06-01 | TX02/13, MUT15, REP11/12, DBLayer writer and native claim scope | DATA-01/03/06, STRUCT-11, EXEC-03 | Graphify traced repository mutation and claim ownership. Existing claim code replaces generic exception recovery. Managed writer transactions bypass cached and replica reads. All five engines roll back a hook-deleted claim or update. PostgreSQL verifies read-only mode and rejects writes to ordinary tables. The other four drivers reject unsupported mode before running the callback. | Focused repository, replica and transaction suites passed 138 tests and 1,882 assertions. Strict Sphinx passed. Hosted qualification pending. | This phase commit |
| P05 hosted | Exact-revision development checks | EXEC-03, FLOW-02 | Documentation, native transport and Security & Standards passed. Performance skipped as scheduled. | Verified. | [P05 QA](https://github.com/infocyph/DBLayer/actions/runs/53160060198) |
| P07-01 | INT01–12, pinned catalog ownership and passive schema snapshots | DATA-01/02/06, STRUCT-11, EXEC-03 | Graphify traced native catalog reads and comparison owners. Snapshot reuses column visibility and ordered native metadata. The same index rows supply primary-key evidence without a repeat index query. Pinned reads verify writer and frame again after observers. SQLite default enumeration resolves each physical main table even in the presence of a temporary shadow. | Local schema and semantic suite passed 390 tests and 2,976 assertions across five engines. Hosted qualification pending. | This phase commit |
| P06 hosted | Exact-revision development checks | EXEC-03, FLOW-02 | Documentation, native transport and Security & Standards passed. Performance skipped as scheduled. | Verified. | [P06 QA](https://github.com/infocyph/DBLayer/actions/runs/53161814407) |
| P08-01 | MIG01/02 and MIG01-01 | DATA-01/03/06, STRUCT-11, EXEC-03 | Graphify traced ledger and transition ownership. New rows use one normalized ID. Legacy rows retain their stored key through both recovery directions. Ambiguous canonical rows fail before execution. Explicit checksums survive native markers and are immutable after authorized, verified adoption. | Focused migration and schema suite passed 229 tests and 2,724 assertions. Hosted qualification pending. | This phase commit |
| P07 hosted | Exact-revision development checks | EXEC-03, FLOW-02 | Documentation, native transport, package and six QA lanes passed. All three Analysis lanes reported existing exception PHPDoc omissions under newly resolved Psalm 7.63.0. P07's local hook used 7.62.0. Performance skipped as scheduled. | Analysis remediation tracked in P08. | [P07 QA](https://github.com/infocyph/DBLayer/actions/runs/53233996083) |
| P08-02 | Hosted analysis compatibility | FLOW-02, COMPAT-04, EXEC-03 | Aligned the installed development Psalm to hosted 7.63.0 through Composer. Reviewed the required exception annotations and compared PHP tokens to confirm that 32 PHP files outside the migration implementation and its tests changed only in PHPDoc. The exact hosted Psalm command finished with zero errors locally. | Verified locally. Hosted confirmation pending. | This phase commit |
| P08-03 | MIG03–MIG13 | DATA-01/02/03/06, CORE-01, STRUCT-08/11, EXEC-03 | Graphify traced runner, ledger, native schema, and cache invalidation ownership. One internal manifest class owns both dependency traversals and operation contracts. The existing writer, transaction, and ledger code serves ordinary and online DDL, snapshot adoption, and checkpointed DML. Native tests verify failed proof, missing dependencies, unsafe rollback, legacy baseline upgrade, failed baseline writes, checkpoint rollback, and PostgreSQL concurrent DDL after writer replacement. | 252 focused tests and 3,116 assertions passed across five native engines. Strict Sphinx and Psalm 7.63.0 security analysis passed locally. Hosted qualification is tracked on the phase revision. Performance remains deferred. | This phase commit |
| P08 hosted | Exact-revision development and package checks | EXEC-03, FLOW-02 | Documentation, native transport, package, all six QA lanes, and all three Analysis lanes passed on `269f3d8`. Performance skipped as scheduled. | Verified. | [P08 QA](https://github.com/infocyph/DBLayer/actions/runs/53288787426) |
| P09-01 | REP01–REP17 and REP11-01 | CORE-01, DATA-01/03/06, STRUCT-08/11, EXEC-03 | Graphify traced the legacy metadata-specific write path and shared claim owner. A single writer claim path now applies table metadata and commit callbacks. Added compound lookup/grouping, scoped pivot synchronization, nested existence and native grouped aggregates, and native insert projections. Consolidated the set-based caster into the shared repository path. | 162 focused tests and 2,179 assertions passed across five native engines. Strict Sphinx and Psalm security analysis passed locally. Hosted qualification follows the phase push. | This phase commit |
| P09 hosted | Exact-revision development and package checks | EXEC-03, FLOW-02 | Documentation, native transport, package, QA, and analysis passed on `d85fb9b`. Performance skipped as scheduled. | Verified. | [P09 QA](https://github.com/infocyph/DBLayer/actions/runs/53290438613) |
| P10-01 | CON01–CON14 and CAC01–CAC08 | CORE-01, DATA-01/03/06, STRUCT-11, EXEC-03 | Graphify traced session snapshots, replica selection, and cache identity. The existing pool and connection owners share validated endpoint selection, lease retirement, and session sanitation. CacheLayer retains generation handling. DBLayer owns recursive dependency extraction, commit timing, cache visibility, and bounded recovery. | 222 focused tests and 2,457 assertions passed, including the PostgreSQL standby, lease reuse on all five engines, and invalidation races. Strict Sphinx and Psalm security analysis passed. Hosted qualification follows the phase push. | This phase commit |
| P01-01 onward | Full audit batches | All applicable 13 families, EXEC-01–03 | File inventory, findings and justified dispositions, exact-head checks | Pending | — |

### P08 footprint

- Against the P07 parent, P08 adds one internal class and 30 declared methods across the existing owners and the manifest. The tree has 210 production PHP files and 1,614,362 source bytes, up 32,211 bytes. The phase includes the exception PHPDoc required by hosted Psalm 7.63.0. It reuses the existing schema snapshot, cache invalidation, writer guard, transaction manager, and durable ledger markers for the new lifecycle contracts.
- The initial checksum revision passed hosted documentation, native transport, and Security & Standards. Its remaining migration items are included in the replacement P08 commit. [Initial P08 QA](https://github.com/infocyph/DBLayer/actions/runs/53235922569)
- The full P08 candidate passed the package, documentation, native transport, analysis and prefer-stable QA jobs. All three prefer-lowest jobs used Pest 5.3.7 and rejected the rollback test's exception interface argument even though the expected database error occurred. The regression now asserts the concrete transaction exception, the error message and the empty ledger after rollback. [P08 compatibility evidence](https://github.com/infocyph/DBLayer/actions/runs/53287553514)

### P09 footprint

- Production remains at 210 PHP files. The phase deletes the duplicate set-based write caster and adds one internal writer for pivot transactions. Composite keys, nested SQL, and scoped mutation contracts increase production source by 29,322 bytes to 1,643,684 bytes and add 36 declared methods.

### P10 footprint

- Production remains at 210 PHP files with no new types. The phase has 1,669,837 production source bytes and adds 37 declared methods. Session policy and baseline checks reuse their existing owners. Pool eligibility checks share one post-probe decision, and native endpoints share the same configuration assembly.

### P00 candidate evidence

- Revision `07224b944eebaf8ceb23daa22d27581918f42d8c` passed the local PHPForge release guard with 1,768 tests and 18,404 assertions on PHP 8.5.4. The disposable native fixtures reported MySQL 26.10.0, MariaDB 13.0.2, PostgreSQL 19.0, SQLite 3.55.0 and SQL Server 17.00.5065. Strict Sphinx passed locally.
- The 300-second local Runwire soak validated 272,876 requests with 6 MiB of PHP heap growth and an 18 MiB peak. Lease, socket, RSS, queue and recovery checks passed.
- The candidate has 211 production PHP files, 1,576,941 tracked source bytes, 176 named classes and 2,518 methods. The pinned baseline has 213 files, 1,582,284 bytes, 178 named classes and 2,524 methods. PHPForge counted defined symbols. Graphify refreshed the source call graph with 6,121 nodes and 14,745 edges.
- DBLayer served cache hits, retained cached data through rollback and invalidated it after commit with the Array, File, APCu, SQLite PDO and standalone Redis CacheLayer providers. The host has phpredis 6.2.0. Redis Cluster needs a separate runner with the planned phpredis version.
- The archive matched all 211 tracked runtime files. DBLayer-owned core, InterMix-only, Runwire-only and combined package fixtures passed on the hosted PHP 8.4, 8.5 and 8.6 lanes. [Security & Standards](https://github.com/infocyph/DBLayer/actions/runs/53128901797)
- Native transport and documentation passed on the same candidate. [Native Transport](https://github.com/infocyph/DBLayer/actions/runs/53128901260) · [Documentation](https://github.com/infocyph/DBLayer/actions/runs/53128901306)
- Before performance was deferred, the hosted A/B run measured a 4.67% median paired regression at four workers against the 2% budget. The one- and two-worker comparisons passed. The same-revision A/A run had a 0.31% signed median regression at four workers. Both runs used matching production packages. Rerun the comparison in P03/P15 before drawing a performance conclusion. [A/B job](https://github.com/infocyph/DBLayer/actions/runs/53128901236/job/164520708516) · [A/A job](https://github.com/infocyph/DBLayer/actions/runs/53129055982/job/164521158855)

### P01 source audit

The audit starts from `a6c610cb1989661dbf8b07634e151e22c476b87e`. PHPForge indexed all 211 tracked production files and 2,518 defined methods. Graphify traces relationships between runtime owners and their regression tests. Dynamic calls and inferred relations require confirmation in the source. Source counts below describe declarations. Public visibility alone does not establish a supported extension contract.

`composer ic:kb:build -- src` provides the file, symbol and reference inventory. `graphify update .` refreshes the call graph used for owner review. The index accounts for 1,509 public, 135 protected and 874 private methods and 15,365 edges. The disposition for existing declarations is to retain their owner and behavior until a verified change in the owning phase supersedes it. The named exceptions are recorded below. Dynamic dispatch and extension paths require caller evidence before a removal. P14 reconciles actual changes against the inventory and the documented contracts.

| Subsystem | PHP files | Raw bytes | Public methods | Protected | Private | Owners to review |
| --- | ---: | ---: | ---: | ---: | ---: | --- |
| Concerns | 2 | 3,695 | 1 | 0 | 4 | Batch execution and query thresholds |
| Connection | 24 | 255,024 | 211 | 0 | 162 | Native session, statement, cancellation and lease ownership |
| DB.php | 1 | 53,538 | 93 | 2 | 19 | Facade entry points, shared wiring and query observers |
| Driver | 25 | 162,388 | 89 | 102 | 64 | Native PDO adapters, dialect compilation and error metadata |
| Events | 8 | 17,616 | 31 | 0 | 5 | Event contracts and dispatch |
| Exceptions | 11 | 23,738 | 80 | 2 | 2 | Catchable error contracts and structured native metadata |
| Migration | 13 | 58,193 | 51 | 0 | 35 | Durable ledger, writer ownership, migration and seed lifecycles |
| Monitoring | 8 | 32,333 | 55 | 4 | 2 | Native provider monitoring and optional snapshots |
| Pagination | 6 | 20,278 | 45 | 0 | 11 | Cursor validation, order state and bounded results |
| Query | 22 | 265,598 | 239 | 8 | 150 | Builder state, structured payload, executor and result cache |
| Repository | 26 | 277,898 | 189 | 13 | 172 | Explicit persistence, casts, relation loading and scopes |
| Schema | 48 | 300,900 | 308 | 4 | 178 | Dialect definitions, catalogs, writer and semantic verification |
| Security | 5 | 30,219 | 36 | 0 | 11 | Raw/structured trust boundaries, parameter limits and rate limits |
| Support | 10 | 48,464 | 50 | 0 | 32 | Logging, observability, value normalization and connection guards |
| Transaction | 2 | 27,059 | 31 | 0 | 27 | Managed frames, savepoints and commit outcome |

| Finding | Verified behavior | Implementation phase |
| --- | --- | --- |
| QB01-01 | `QueryBuilder::fromSub()` retains the child builder while collecting its bindings immediately. Adding a predicate to that child before compiling the parent produced two placeholders and just one binding. Review the same ownership pattern in `joinSub()`, CTEs and unions. Keep SQL, binding order, cache dependencies and raw provenance in a single child snapshot. | P05, STR02, OPT03/04 |
| MIG01-01 | `MigrationRunner::normalize()` keys its manifest by the trimmed ID. Apply and rollback use the raw ID again. An ID containing surrounding whitespace was applied, then reported as unapplied and entered `up()` again on the next run before failing on the duplicate ledger entry. Resolve IDs once and define how existing rows using the raw ID are handled. | P08, MIG01/02/12 |
| REP11-01 | `Repository::firstOrCreate()` returned the supplied row when an `afterCreate` hook removed the inserted row and both read-backs were empty. The helper also catches a general `QueryException` for its conflict fallback. The strict contract needs writer-owned persisted results and native conflict attribution, with scope, casts and hooks covered. | P06/P09, REP11/12, MUT15 |
| STR03-01 | `QueryRuntimePolicy` has one production caller, `ConnectionInternals`, and no documented extension use. The owning trait already has private cancellation and deadline methods. Consolidate the two checks into those methods and verify cancellation, deadline and exception behavior. | P02, STR03, OPT26 |
| STR06-01 | `ConnectionReplacementGuard` is used by two methods on the `DB` facade. Both paths perform the same transaction guard and disconnect operation. Consider one private facade method while preserving replacement order and the current exceptions. | P02, STR06, OPT26 |

The clone scan reported 47 groups across 245 scanned PHP files. Keep transaction, lease, catalog writer and native fetch boundaries where repeated syntax protects distinct lifetimes. Examine join construction and child binding registration in P05, migration transition plumbing in P08, and cast and relation lookup shapes in P09. Give each proposed consolidation behavioral evidence at its public and native entry points. The code review and reproductions above supplement the whole-source static checks and define the next implementation work.

Maintain phase state, per-ID disposition (212 feature/audit + 30 OPT + 8 DEP + 10 STR; no duplicate implementation credit), source bytes/files/LOC/symbols/methods/call-hop and resource trend, affected APIs/engines, approved target dependency freeze and actual resolutions, approved breaks and open risk register as part of tracker. For each candidate record canonical implementation batch and native support/unsupported matrix; do not mark all merely because a related method exists. For each blocking rule record verified/failed/blocked/pending and exact proof; no green claim from an unexecuted check. Reconcile every inventory item before final readiness. Remove temporary planning artifacts only once implementation and qualification complete and explicitly authorized; historical evidence remains in Git.

### Open decisions / risks

- Exact 7.0 source reduction and runtime improvement are unknown until measured. The existing 1,582,284-byte/213-file baseline is the minimization reference; target smallest justified source, no 2.5–3 MB size quota and no reason to fill 5 MB. Meaningful net growth requires evidence and the 5 MB absolute cap still applies.
- The 7.0 Composer declarations and optional combinations passed the package matrix. Broader provider qualification and exact hosted QA remain release gates.
- SEM release performance outstanding per merged commit; verify exact baseline and future candidate rather than treating implementation merge as publication.
- Strict repository contracts, typed errors, capabilities and schema/ledger evolution may require deliberate breaking changes; record exact upgrade procedures, no unnecessary legacy wrappers.
- Advanced P2 native features, replica barriers, resumable migration primitives and execution plan normalization require value/complexity and native safety proof. Document a raw/native path or seek explicit scope decision where dedicated abstractions are not justified.
- External server/extensions or runtime limitations cannot be erased by PHP. No new Composer dependencies or external repository changes; surface blockers honestly.
- PR #46 tracks DBLayer 7 work. The maintainer authorized implementation in batches and removed qualification of external consumer libraries from scope.
