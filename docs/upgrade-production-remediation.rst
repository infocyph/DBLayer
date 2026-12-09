Upgrading to DBLayer 6.2
========================

DBLayer 6.2.0 is the production-hardening, security and performance release
following 6.1.4. This guide describes the approved release target and required
migration checks; publication is tracked separately.

Dependencies and runtime
------------------------

The PHP floor remains 8.4. Resolve ArrayKit ``^5.4``, CacheLayer ``^4.2``
and PSR Log ``^3.0.2``. The optional host integration now targets Runwire
``^4.0.1`` and InterMix ``^11.3`` for automatic binding. The Runwire
integration remains host-owned; DBLayer does not start a runtime. Do not
assume an older Runwire integration remains compatible.

Structured SQL boundaries
-------------------------

- Use plain qualified identifiers in structured INSERT/UPDATE targets and
  WHERE, HAVING and JOIN columns. Each segment uses ASCII letters, digits
  and underscores. Table prefixes use the same alphabet without dots.
  Expression-shaped targets are rejected even with permissive builder
  identifier settings.
- Use supported structured comparison operators. Raw predicates must carry
  an actual nonempty SQL string. Direct QueryPayload bindings must be lists
  and row components must be string-keyed maps.
- Pass a Closure or invokable object for nested WHERE callbacks. Convert a
  trusted callable with Closure::fromCallable() if necessary; never resolve
  user-controlled strings as callable names.
- Structured window functions accept the supported parameterless functions.
  For other developer-owned window SQL, use an explicit Expression.
  Aggregate function names must be plain function identifiers.
- Expression objects passed to select() or addSelect() are checked against
  the same raw SQL policy as selectRaw(). Keep user data in bindings;
  explicit raw APIs are not a means of accepting untrusted SQL.

Use structured builders for recursive CTEs and tenant-correlated joins rather
than placing a complete recursive UNION string in a raw fragment. Virtual CTE
names are not prefixed as physical tables. See :doc:`query-builder`.

A qualified pluck resolves a simple single-source projection to its actual
result label. Use explicit aliases for joins, unions and computed projections.
Replacing SELECT or FROM replaces the corresponding placeholder bindings;
other binding buckets remain intact.

Transactions and caches
-----------------------

Automatic callback replay stops at the commit phase. A lost or uncertain
top-level COMMIT response is not proof of rollback. DBLayer discards the native
connection and surfaces failure; the application must reconcile the durable
result using an idempotency key or another authoritative record. After-commit
callbacks may not have run. Recognized connection-loss or unknown-completion
errors during explicit DBLayer-managed top-level commits also discard the
handle and surface TransactionException; deterministic native errors retain
their existing recovery contract. A pool handle with unknown native
transaction state is discarded rather than returned idle. See :doc:`transactions`.

PoolManager-owned checkouts must be released through the corresponding
lease or manager, not directly through Pool. Duplicate idle releases are
rejected. A failed lease release consumes that lease. Scoped callback cleanup
preserves the primary exception if release also fails. Use checkout() for
interleaved workers and never retain bare references beyond release.
See :doc:`api-pooling`.

In 6.2, prepared statement caching uses bounded LRU ordering and SHA-256
statement identity. The 6.3 candidate uses SHA3-256 instead. Active streaming cursors remain protected. No cache migration is
required for this private statement map.

For a PostgreSQL pooler rejecting startup search path options, use
``schema_startup=false`` with the default public schema and a trusted
server-managed role/database search path. Explicitly qualify tenant-specific
tables and isolate shared query-result cache visibility using
``cache_scope``; use ``cache_dependency_scope`` when invalidation
deployments must be distinct. TLS settings are independent of schema startup.
See :doc:`configuration` and :doc:`caching`.

Release compatibility
---------------------

The approved release target is 6.2.0. The primary APIs and PHP 8.4 floor
remain unchanged. This minor release deliberately tightens some previously
accepted structured SQL and callback inputs, changes unsafe commit-phase retry
behavior, and targets a newer optional Runwire integration. Do not assume that
all applications using a 6.x Composer constraint are unaffected: review these
migration requirements before upgrading.

Before deploying, migrate affected expressions/callbacks and exercise the
application's own database, transaction, role, and cache contracts. Library
CI and native transport fixtures do not certify every external topology.

Performance and memory
----------------------

The execution path avoids unnecessary configuration normalization, payload
allocations and inactive lifecycle work. Ordinary scalar reads fetch only the
first row; specialized fetch modes and SQL Server retain their compatible
result handling. Prepared-statement cursor ownership and SQL provenance checks
remain enforced. Matched workload measurements use production-only dependency
profiles; the separate Runwire soak validates persistent-worker behavior.

Deployment checklist
--------------------

- Verify supported native PDO drivers, dependency versions and TLS peer
  identity; exercise negative certificate/hostname controls.
- Migrate raw recursive CTE consumers to structured queries and give
  ambiguous result projections explicit aliases.
- Confirm transaction idempotency/reconciliation and pool ownership under
  worker reuse, including failures and deferred iteration.
- Verify schema migrations, constraints, prepared statements, role/search-path
  isolation and cache scopes using real consumer data.
- Run matched application workload and sustained worker qualification; verify
  external proxy/HA modes separately. Do not infer a consumer certification
  from a successful library CI run.
