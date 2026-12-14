Known Limitations
=================

Scope Boundaries
----------------

- DBLayer provides static repositories and optional bound repository instances
  with explicit ``save()`` / ``delete()``. It does not provide lazy relationship
  properties, identity maps, a unit of work, or a full ORM entity lifecycle.
  Its relation loader is explicit and array-based.
- SQLite cannot add foreign keys or primary keys to existing tables through
  native ``ALTER TABLE``. Current SQLite supports guarded native removal of
  named foreign keys; older engines without native DROP CONSTRAINT cannot
  perform it. DBLayer does not silently rebuild tables.
- SQLite cannot natively change a column definition or rename an index.
  DBLayer fails explicitly instead of using a hidden table-copy operation.
- MySQL/MariaDB cannot guarantee transactional DDL. A failed migration can
  require operator inspection and repair before retry.
- ``geography`` and ``vector`` are PostgreSQL-specific in DBLayer and require
  PostGIS/pgvector provisioning. ``geometry`` requires a native MySQL spatial
  type or PostgreSQL PostGIS. SQLite spatial extensions are not assumed.
- ``set`` is a MySQL/MariaDB-specific type. PostgreSQL and SQLite reject it
  rather than silently changing its data-integrity semantics.
- ``uuid`` and ``ulid`` schema helpers declare storage only. DBLayer does not
  generate values. PostgreSQL/MySQL database defaults are version- and
  driver-specific, while portable ULID generation belongs in the application.
- DBLayer does not create partitions or change database statistics and server
  settings automatically. Apply evidence-backed maintenance through explicit
  application migrations/deployment procedures.

Native Semantic Verification Boundaries
---------------------------------------

- Opt-in key and CHECK verification is restricted to the documented
  Blueprint subset, not all column attributes, foreign keys, historical
  rows or external function/collation implementations.
- SQLite CHECK comparison is exact-text. Native network casts, arrays,
  expanded membership and other rewrites may reject equivalence.
- Catalog reads require an exclusively owned writer and quiescent DDL
  and session state. MySQL/MariaDB require exact table spelling and no
  temporary shadow; SQL Server requires effective VIEW DEFINITION.
- MySQL-family key comparison requires visible InnoDB B-tree keys;
  PostgreSQL operator classes have a restricted built-in compatibility
  subset. See :ref:`native-schema-semantic-verification` for contracts.

Atomic Claim Boundaries
-----------------------

- Both atomic claim methods insert one row in the current transaction.
  ``insertIfAbsent()`` returns false on a proven conflict with the requested
  target. ``insertIfAbsentAny()`` (since 6.4) can return false on any native
  unique-key conflict. Unsupported or ambiguous schemas fail explicitly.
  Targetless claims require a visible native unique key. Duplicate detection
  depends on which constraints the database enforces for the inserted row.
- PostgreSQL and SQLite use native conflict clauses; SQLite requires 3.37+.
  MySQL/MariaDB support eligible multi-key InnoDB schemas; targeted claims
  require provable native key attribution. SQL Server targeted claims support
  eligible integer, bounded printable ASCII character and canonical UUID keys,
  with ``ANSI_WARNINGS ON``. PostgreSQL targetless claims reject exclusion
  indexes; SQL Server targetless claims reject dependent unique indexed views
  and unmanaged implicit transactions. SQL Server caller transactions require
  XACT_ABORT OFF for targetless claims.
- Native catalog preflight requires schema and session changes to be quiescent;
  concurrent DDL, trigger-bearing tables and disabled applicable native integrity
  constraints are outside the contract. See :doc:`query-builder` for details.
- Claim catalog checks add database round trips. Do not infer the new API's
  latency from the legacy INSERT benchmark or logical query counters.

Connection and Consistency Notes
--------------------------------

- Connection pooling is most useful in long-running workers and daemons. In
  classic PHP-FPM request lifecycles, pooled reuse is usually less impactful.
- Native pooled network sessions are compared against their initial namespace,
  transaction defaults and selected session settings before reuse. Detected
  drift discards the wrapper rather than blindly resetting transaction state.
  PostgreSQL rejects sessions retaining native temporary relations or advisory
  locks. SQLite rejects temporary objects and changed attachment mappings or
  query-only state; discarding an in-memory database also discards its data.
  MariaDB also rejects sessions retaining catalog-visible temporary tables.
  This is not a complete native session reset: MySQL and SQL Server temporary
  objects, MySQL-family and SQL Server advisory locks, untracked settings, indistinguishable
  SQLite attachments and external driver/proxy pooling remain outside the
  guarantee. DBLayer pools reject native persistent PDO configuration on the
  base connection and every read/write endpoint. Use dedicated, nonpooled
  connections for workloads that create untracked session-local objects, hold
  native advisory/application locks, or mutate arbitrary native session state,
  unless the caller explicitly cleans and verifies that state before release.
  DBLayer does not revoke retained raw PDO references or guarantee a complete
  reset of external driver/proxy pools.
- Pools and replica selection state belong to the owning PHP process and
  connection instance. DBLayer does not provide a pool shared across workers,
  per-query redistribution over live replicas, or automatic primary promotion.
- Read-replica failover and fallback to the write PDO do not provide
  health-aware writer failover. Writes are not automatically replayed after a
  connection failure.
- External proxy/listener compatibility depends on deployment configuration.
  Native PgBouncer session and transaction fixtures cover the tested prepared
  statement and search-path configuration; statement pooling cannot support
  multi-statement transactions. SQL Server Always On and other external HA
  topologies still require deployment-specific qualification. See
  :ref:`external-database-proxies`.
- Read-replica consistency is not guaranteed by default. For read-after-write
  behavior, use sticky mode, transactions, or force reads to write PDO.
- Read-only transaction mode is best-effort and driver-dependent.
  SQLite and Microsoft SQL Server are effectively no-ops for transaction
  read-only flags, while MySQL, MariaDB, and PostgreSQL use best-effort
  session/transaction commands.

Performance Notes
-----------------

- Statement cache is intentionally disabled by default. Enable it only after
  benchmark and lifecycle validation for your driver/workload.
- Query comments are useful for tracing, but still add SQL text overhead.
  Measure with comments on/off before enabling at high throughput.
