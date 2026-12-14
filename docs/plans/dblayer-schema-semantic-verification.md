# DBLayer native schema semantic verification

Status: OPEN — DBL-SEM-01 through DBL-SEM-03 implemented; hosted verification pending. Scope exclusively DBLayer; external consumer qualification is excluded.

Baseline DBLayer main 6004f892f212f63bfd67ae6d7e1605c42acdcae3. Source inventory: SchemaIndexCatalog blob b8f1043ee7c6b8d8f2041031beb1d2e52620f888; SchemaCheckCatalog blob f2288ca985bb2d3b19ea44b28619911bf0bef2bf; SchemaManager at the same pinned baseline.
Engineering contract: [PHPForge principles](https://github.com/infocyph/PHPForge/blob/main/resources/engineering-principles.md), reviewed blob c1f68be02b22a4d3377b7be91f563b12e7f68955.

## Findings and acceptance

| ID | Native DBLayer work | State |
| --- | --- | --- |
| DBL-SEM-01 | Index member semantic inspection: collation, operator class/method, ordering, null uniqueness and visibility where applicable; explicit unknown state | Implemented; CI pending |
| DBL-SEM-02 | Compare simple declared indexes against native semantics including primary keys, reject missing/ambiguous/unusable/partial/expression/prefix mismatch | Implemented; CI pending |
| DBL-SEM-03 | Native compiler expectations for SQLite exact CHECK inventory, bounded binary and implicit engine constraints | Implemented; CI pending |
| DBL-SEM-04 | Restricted network CHECK equivalence contract, exact/mismatch/unsupported evidence, no unsafe SQL rewriting | Open |
| DBL-SEM-05 | Positive/negative native catalog tests on all five engines, namespace/prefix and permissions, malformed/unknown metadata | Open |
| DBL-SEM-06 | Public API docs, mandatory QA and analysis PHP 8.4–8.6, DBLayer release qualification | Open |

SQLite: pragma_index_xinfo coll/desc/key and pragma_index_list origin/partial, column vs index collation, implicit rowid PK. MySQL/MariaDB: information_schema.statistics INDEX_TYPE, COLLATION (direction, not character collation), column character collation, prefix and visibility/ignored state as supported. PostgreSQL: pg_index.indcollation, indclass, indoption, indnullsnotdistinct, pg_opclass and pg_am; exact collation namespace, default operator class, key vs included member. SQL Server: sys.indexes.type, is_unique, is_disabled, is_hypothetical, has_filter, ignore_dup_key; sys.index_columns and sys.columns.collation_name. Unknown evidence never inferred from driver alone.

CHECK native catalogs expose expression text, name and available enabled/validated flags; PostgreSQL pg_get_constraintdef, MySQL/MariaDB CHECK_CLAUSE and SQL Server definition can rewrite expressions. SQLite stored expression bytes are available. Require a supported structured subset, preserve grouping, casts, literals, NULL three-valued logic and collation; reject unsupported transformations. Never execute catalog-provided expressions or claim proof from sampled rows. If native canonicalization needs temporary DDL, it must be isolated and explicit, not a production readiness path. Include implicit bounded-binary and MariaDB JSON validity constraints.

Do not silently change existing result shapes; use a documented native contract. No duplicate schema engine, request-path metadata queries, gate weakening or automatic repair. Native read-only writer and namespace ownership preserved. Each batch tracked with tests, exact-head GitHub Actions acceptance.

No version or release target assigned. No merge, tag or publication authorized.


## Scope and acceptance contract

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
| DBL-SEM-01 | Typed native metadata for relevant key semantics and explicit unknowns; namespace-safe writer reads | Five native catalogs, effective SQLite column collation, logical primary evidence and pinned writer reads implemented; hosted qualification pending |
| DBL-SEM-02 | Named/simple primary and unique/nonunique index comparisons; distinguish collation/opclass, invalid and filtered keys, unsupported semantics | Comparison APIs and native/unknown/ambiguous evidence regressions present; exact-head hosted verification pending |
| DBL-SEM-03 | Exact SQLite supported CHECK inventory including compiler-generated binary constraints; reject missing, extra or altered constraints | Compiler-derived inventory, comparison, pinned enforcement and native/negative regression tests implemented; CI pending |
| DBL-SEM-04 | Restricted structured CHECK comparison for network engines; account for native formatting, implicit constraints, literal/cast/grouping/NULL semantics | Pending |
| DBL-SEM-05 | Five-engine native positive/negative regressions; same-name cross-namespace, prefixes, unknown and malformed metadata, enforcement state | Pending |
| DBL-SEM-06 | Document APIs and limits, reconcile PHPForge evidence, exact-head required CI green, DBLayer release qualification | Pending |

## Evidence register

- PLAN-01: DBLayer main baseline verified; branch created. Plan only.

- DBL-SEM-01a: `SchemaIndexCatalog`, `SchemaManager`, `SchemaMigrationIntegrationTest`: opt-in SQLite physical index metadata (collation, direction, origin); existing shape preserved and rowid PK not invented. EXEC-01/CORE-01/COMPAT (scope, preserve contracts), TYPE (strict catalog scalar validation), DATA (qualified writer reads), FLOW-02/EXEC-03 (native positive/negative regression and exact-head hosted QA pending). No new dependencies, writes or request-path changes. Network engine support and primary semantics remain open.

- DBL-SEM-01b–d: shared structural/semantic SQL projections in `SchemaIndexQueries`, typed descriptor in `SchemaIndexCatalog`, `SchemaManager` and five-engine integration regression. MySQL visibility, MariaDB ignored state, PostgreSQL namespace-qualified collation/opclass plus ordering/NULL/deferral/exclusion flags, SQL Server index type, ordering and duplicate-key policy. Fixed NULL uniqueness rules are projected only for applicable native unique index kinds; nonapplicable/unexposed options remain null. EXEC-01/CORE-01/COMPAT/TYPE/DATA: existing structural shape retained, native scalar validation, qualified read-only catalog SQL; FLOW-02/EXEC-03: hosted validation pending. Prior 7505ce2 CI had successful completed checks and no reported failures when reviewed, mandatory QA remained in progress.

- DBL-SEM-01e: `SchemaColumnCatalog`, `SchemaIndexCatalog`, `SchemaManager`, `SchemaIndexQueries` and integration regressions: pin writer during qualified column/index/primary inspection; reject mixed or duplicate column identities; preserve old column collation shape; resolve effective SQLite column collation only for located declarations; distinguish implicit rowid aliases from physical primary members and absent PK. MySQL exact catalog identity comparison uses explicit binary casts. EXEC-01/CORE-01/COMPAT/TYPE/DATA: scope, existing public shapes, scalar/identity boundary and pinned writer; FLOW-02/EXEC-03: hosted QA and exact-head verification pending. Read sequence is not an atomic schema snapshot against concurrent external DDL; use administrative coordination. No automatic repair or request-path metadata work.

- DBL-SEM-01f: adversarial native integration fixtures for MySQL/MariaDB invisible/ignored descending prefix index, PostgreSQL collation override/nondefault operator class/NULLS NOT DISTINCT/included member/deferrable uniqueness, and SQL Server IGNORE_DUP_KEY/disabled index. FLOW-02/EXEC-03: exact-head hosted evidence pending. Previous implementation commits 66bfaa8 and 859aac6 published; workflows triggered. SEM-01 code complete, certification pending mandatory hosted QA and analysis; SEM-02 not started.

- SEM-01 QA remediation: all six QA jobs at 878353e reported the same SQLite prefix fixture error and Pint ordered_class_elements in three classes; 1705 tests passed per job, analysis PHP 8.4–8.6/PHPStan/Psalm passed. Existing TablePrefixMapper explicitly treats qualified names as physical, so exercise unqualified logical prefix mapping and qualified physical names without modifying that contract. Reorder methods per PHPForge Pint configuration. FLOW-02 root-cause remediation, no gate/assertion relaxation; exact-head hosted rerun pending.

- SEM-02a: extend the new semantic descriptor (unreleased) with explicit inherited-collation evidence, conservative PostgreSQL operator input-type compatibility, MySQL/MariaDB storage engine and writer unique-check state, and physical key column nullability. SQLite comparison uses native index collation and parsed effective column collation; PostgreSQL compares native collation OIDs, not names alone. Old structural contracts remain unchanged. TYPE/DATA/CORE-01: unknown or unsupported metadata stays nullable; no additional round trips, no write or runtime request changes. Hosted verification pending.

- SEM-02b: add `compareIndexSemantics()` and `comparePrimaryKeySemantics()` with a typed result (`status`, `differences` with reason/attribute/ordinal/expected/actual); concrete mismatch takes precedence over unsupported evidence, never overrules a mismatch to report equivalent. Supported declaration is nonempty, full-column, ascending, simple native key; collation is relative to current column (column declaration certification is separate). Primary key checks physical nullability or proven SQLite rowid alias. PostgreSQL built-in default operator class and compatible input type, index usability, NULL ordering/uniqueness, immediate enforcement; SQL Server rowstore (clustering is optimization-only), usable state and duplicate policy; MySQL/MariaDB visible InnoDB BTREE and writer unique-check state for uniqueness; SQLite native index origin and collation. Unknown required evidence and ambiguous catalog identity fail closed; no expression execution or repairs. EXEC-01/CORE-01/TYPE/DATA/COMPAT: preserve prior structural methods, one opt-in comparison path, no writes or extra catalog round trips. FLOW-02/EXEC-03 regression and hosted verification pending.

- SEM-02c: five-engine positive primary/unique/nonunique comparisons; negative order, uniqueness, missing key and invalid expectations; extend native adverse fixtures for collation, partial/expression keys, MySQL/MariaDB visibility, prefix and unique-check state, PostgreSQL opclass/NULL/deferral/included keys, SQL Server duplicate/disabled policy, SQLite rowid and nullable physical PK, and namespace/prefix isolation. Unit regression distinguishes unknown from false and rejects duplicate/gapped member ordinals. SEM-01 remediation d8b2b8a passed completed analysis jobs (8.4/8.6), PHPStan/Psalm; remaining jobs superseded by branch concurrency, not accepted as green. FLOW-02/EXEC-03 mandatory latest-head QA and analysis pending. SEM-03 not started.

- SEM-02 QA remediation: six QA jobs at 603bd13 passed Pest but failed Comment Policy (three native/PHPDoc signature mismatches in SchemaIndexSemanticComparison) and Pint (blank line before break). Use analyzer-specific parameter refinements without changing native signatures; correct spacing. PHPStan/Psalm and PHP 8.4–8.6 analysis passed. Exact-head qualification pending; no gate weakening.

- SEM-03a: derive SQLite full expected CHECK inventory from the real CREATE compiler through `SchemaGrammar::sqliteCheckExpectations()` and existing lexical extraction (including qualified CREATE table identifiers). This automatically includes bounded binary and enum column CHECKs rather than maintaining parallel expression templates. Pin session integrity reads via optional writer parameter; existing callers unchanged. No DDL execution or runtime-path work. CORE-01/COMPAT/DATA/TYPE: single compiler source and qualified catalog boundary. Hosted validation pending.

- SEM-03b: `SchemaManager::compareCheckSemantics()` compares the entire CREATE Blueprint CHECK inventory using the existing stored-definition scanner and pinned writer session enforcement. `SQLiteCheckInventoryComparison` reports exact named expression/name drift, missing/extra unnamed checks by multiplicity, ambiguous duplicate names as unsupported, missing declared column bindings, and disabled/unknown enforcement. Non-SQLite is explicitly unsupported until SEM-04. Catalog definition errors fail closed; native execution errors propagate. Exact expression bytes except outer whitespace are intentionally conservative; column attributes, function/collation implementation and historical data validation are outside the CHECK inventory certificate. No execution of catalog expressions, temporary DDL, or changes to existing structural APIs. Tests and hosted evidence pending.

- SEM-03c: native tests cover exact compiler-generated bounded binary, unbounded binary (no implicit CHECK), enum literals, structured nested predicates, byte length and float precision, default-text decoys, no writes, disabled/re-enabled enforcement, altered named and unnamed checks, duplicate names, missing table/bindings, prefixed and shadowed attached tables, network unsupported. Unit tests cover order-independent inventory multiplicity, unknown enforcement and exact expression byte differences (casts, grouping, operator, literal and formatting). FLOW-02/EXEC-03: exact-head hosted QA and analysis pending; prior fixes superseded by concurrency, no claim of green. SEM-04 not started.

- SEM-03 QA remediation: analysis on PHP 8.4–8.6 reported one identical Psalm UnusedClosureParam in the network unsupported regression; remove unused parameter (the test still throws if invoked). PHPStan and native transport passed. QA jobs were still in progress at review; further failures require exact-head evidence.

- SEM-04a: compiler-derived explicit CHECK expectations plus existing column compiler enum/binary clauses and MariaDB engine-generated JSON validity. Separate pinned network catalog reads preserve old result shapes; exact MySQL-family identity, MariaDB writer enforcement, PostgreSQL native validation/enforcement (including newer conenforced) and external-dependency rejection, SQL Server trust/disabled/replication state. TYPE/DATA/COMPAT/CORE-01: read-only and existing compiler reused. Hosted validation pending.

- SEM-04b: bounded network expression grammar: dialect-specific identifier quoting, exact literal types/bytes, numeric lexemes, comparison/NULL/membership, boolean precedence and grouping, limited direct-column native functions. Unknown tokens, casts, charset/collation modifiers, arbitrary functions, ambiguous column bindings, depth/size limits return unsupported. No SQL evaluation or general SQL rewriting. Native CHECK deparsing can still be outside the supported subset; explicit rejection is intentional. Hosted verification pending.

- SEM-04c: integrate all four network engines through existing compareCheckSemantics API; explicit names matched exactly, implicit generated names matched by one unambiguous expression tree, and complete inventory checked for missing/extra constraints and column bindings. Concrete differences take precedence; unsupported expression trees/dependencies/unknown required flags never certify. PostgreSQL and SQL Server require validated/trusted flags; MySQL and MariaDB report present/session enforcement but do not certify historical rows. Native catalog read failures fail closed; no execution or mutation. Hosted tests pending.
