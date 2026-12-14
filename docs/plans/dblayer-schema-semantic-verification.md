# DBLayer native schema semantic verification

Status: OPEN — implementation not started. Branch `feature/schema-semantic-verification` created from DBLayer main at the baseline below. Foundation must not activate its target installer while required native semantic evidence is incomplete.

Baseline DBLayer main 6004f892f212f63bfd67ae6d7e1605c42acdcae3 (consumer dependency 6.41.1). Source inventory: SchemaIndexCatalog blob b8f1043ee7c6b8d8f2041031beb1d2e52620f888; SchemaCheckCatalog blob f2288ca985bb2d3b19ea44b28619911bf0bef2bf; SchemaManager at the same pinned baseline.
Engineering contract: [PHPForge principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), reviewed blob c1f68be02b22a4d3377b7be91f563b12e7f68955.

## Findings and acceptance

| ID | Native DBLayer work | State |
| --- | --- | --- |
| DBL-SEM-01 | Index member semantic inspection: collation, operator class/method, ordering, null uniqueness and visibility where applicable; explicit unknown state | Open |
| DBL-SEM-02 | Compare simple declared indexes against native semantics including primary keys, reject missing/ambiguous/unusable/partial/expression/prefix mismatch | Open |
| DBL-SEM-03 | Native compiler expectations for SQLite exact CHECK inventory, bounded binary and implicit engine constraints | Open |
| DBL-SEM-04 | Restricted network CHECK equivalence contract, exact/mismatch/unsupported evidence, no unsafe SQL rewriting | Open |
| DBL-SEM-05 | Positive/negative native catalog tests on all five engines, namespace/prefix and permissions, malformed/unknown metadata | Open |
| DBL-SEM-06 | Public API docs, mandatory QA and analysis PHP 8.4–8.6, released dependency and Foundation exact-head consumer verification | Open |

SQLite: pragma_index_xinfo coll/desc/key and pragma_index_list origin/partial, column vs index collation, implicit rowid PK. MySQL/MariaDB: information_schema.statistics INDEX_TYPE, COLLATION (direction, not character collation), column character collation, prefix and visibility/ignored state as supported. PostgreSQL: pg_index.indcollation, indclass, indoption, indnullsnotdistinct, pg_opclass and pg_am; exact collation namespace, default operator class, key vs included member. SQL Server: sys.indexes.type, is_unique, is_disabled, is_hypothetical, has_filter, ignore_dup_key; sys.index_columns and sys.columns.collation_name. Unknown evidence never inferred from driver alone.

CHECK native catalogs expose expression text, name and available enabled/validated flags; PostgreSQL pg_get_constraintdef, MySQL/MariaDB CHECK_CLAUSE and SQL Server definition can rewrite expressions. SQLite stored expression bytes are available. Require a supported structured subset, preserve grouping, casts, literals, NULL three-valued logic and collation; reject unsupported transformations. Never execute catalog-provided expressions or claim proof from sampled rows. If native canonicalization needs temporary DDL, it must be isolated and explicit, not a production readiness path. Include implicit bounded-binary and MariaDB JSON validity constraints.

Do not silently change existing result shapes; use a documented native contract. No duplicate Foundation schema engine, request-path metadata queries, gate weakening or automatic repair. Native read-only writer and namespace ownership preserved. Each batch tracked with tests, exact-head GitHub Actions acceptance. Foundation retains ready=false until both native semantic blockers qualify; legacy migration and service integration remain separate.

No version or release target assigned. No merge, tag or publication authorized.


## Scope and acceptance contract

Source handoff: [Foundation PR #24](https://github.com/infocyph/Foundation/pull/24), [pinned semantic handoff](https://github.com/infocyph/Foundation/blob/f5ad1f40cb61564c5bf87a866529f5f3c1a9eb95/qa/plans/dblayer-schema-semantic-handoff.md) (blob 8332c4d1d2bf8a5c99dc8cd8776af00822445c54).

The existing `SchemaManager::inspectIndexColumns()`, `compareIndexColumns()`, `inspectChecks()` and `compareCheck()` APIs provide structural/native-text evidence; they are not complete semantic certificates. Native migration execution is already supported. Preserve existing API contracts and native schema/connection ownership. The required new capability is read-only verification of the supported DBLayer Blueprint and CheckPredicate subset, not arbitrary SQL equivalence or a second migration engine.

Proposed result contract (final API names and shapes to be chosen after source review):

- Equivalent: all required semantic attributes proven for the supported declaration.
- Mismatch: a concrete difference, with expected and observed evidence.
- Unsupported: required metadata unavailable, ambiguous or outside the supported subset. Never treat unknown as equivalent.

Keep security-relevant attributes mandatory and distinguish optimization-only attributes where an engine's behavior permits. Establish actual comparison semantics rather than rejecting harmless catalog formatting. Preserve exact identifiers and literal values, SQL three-valued logic, operator meaning and grouping; never strip casts, collations or other semantic modifiers indiscriminately. No query execution of stored CHECK expressions, sample-row proof, production temporary DDL, automatic repair, or per-request metadata checks.

## Batch execution and evidence

One coherent batch per commit. Update this tracker with affected paths, PHPForge rule dispositions, exact revision and hosted CI evidence. Validate SQLite, MySQL, MariaDB, PostgreSQL and SQL Server with positive and adversarial negative cases. Retain mandatory QA/analysis on PHP 8.4–8.6; extended performance/smoke work is not a substitute for required catalog correctness. Use hosted GitHub Actions only. Do not weaken checks or claim acceptance while results are pending.

| Batch | Exit criteria | Evidence |
| --- | --- | --- |
| DBL-SEM-01 | Typed native metadata for relevant key semantics and explicit unknowns; namespace-safe writer reads | Pending |
| DBL-SEM-02 | Named/simple primary and unique/nonunique index comparisons; distinguish collation/opclass, invalid and filtered keys, unsupported semantics | Pending |
| DBL-SEM-03 | Exact SQLite supported CHECK inventory including compiler-generated binary constraints; reject missing, extra or altered constraints | Pending |
| DBL-SEM-04 | Restricted structured CHECK comparison for network engines; account for native formatting, implicit constraints, literal/cast/grouping/NULL semantics | Pending |
| DBL-SEM-05 | Five-engine native positive/negative regressions; same-name cross-namespace, prefixes, unknown and malformed metadata, enforcement state | Pending |
| DBL-SEM-06 | Document APIs and limits, reconcile PHPForge evidence, exact-head required CI green, maintainer-approved dependency publication and Foundation consumer acceptance | Pending |

Foundation adoption is a separate consumer batch: replace the staged semantic blockers with native evidence, retain fail-closed behavior for mismatch or unsupported states, and qualify installer/readiness before activation. No unrelated Auth service implementation belongs in DBLayer.

## Evidence register

- PLAN-01: scope transferred from Foundation's pinned handoff; DBLayer main baseline verified; branch created. Plan only, no production source edits or implementation claim.
