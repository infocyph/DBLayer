API: QueryBuilder
=================

Class: ``Infocyph\DBLayer\Query\QueryBuilder``

``QueryBuilder`` is mutable and chainable. Compose clauses first, then execute
with ``get()``, ``first()``, ``update()``, ``delete()``, and related methods.
Use ``cloneBuilder()`` or ``newQuery()`` when branching logic needs isolation.
Use ``as()`` and the explicit join alias methods rather than embedding aliases
in structured table identifiers. See :doc:`query-builder` for native locking,
recursive-query and iterator ownership contracts.

For API selection guidance, see ``choosing-api`` and ``api-table-repository``.

Select/Read
-----------

- ``table()``, ``from()``, ``fromSub()``, ``as()``
- ``select()``, ``addSelect()``, ``addSelectAs()``, ``selectRaw()``, ``selectWindow()``
- ``get()``, ``first()``, ``find()``, ``firstWhere()``, ``exists()``
- ``collect()``, ``lazyCollection()``
- ``value()``, ``pluck()``, ``count()``, ``min()``, ``max()``, ``avg()``, ``sum()``, ``aggregate()``
- ``explain()``

Filters
-------

- ``where()``, ``orWhere()``
- ``whereIn()``, ``whereNotIn()``
- ``whereBetween()``, ``whereNotBetween()``
- ``whereNull()``, ``whereNotNull()``
- ``whereRaw()``, ``whereExists()``, ``whereNested()``

Pass a builder that selects one column as the value in ``where()``,
``whereIn()``, or ``whereNotIn()``. A scalar comparison also requires a
single-row result. Membership predicates use the database's native NULL
semantics.

Join and Set Operations
-----------------------

- ``join()``, ``leftJoin()``, ``rightJoin()``, ``crossJoin()``, ``joinComplex()``
- ``joinAs()``, ``leftJoinAs()``, ``rightJoinAs()``, ``crossJoinAs()``, ``joinComplexAs()``
- ``joinSub()``, ``leftJoinSub()``, ``rightJoinSub()``
- ``union()``, ``unionAll()``

CTE
---

- ``with()``
- ``withRecursive()``

String inputs to ``fromSub()``, ``joinSub()``, ``with()`` and
``withRecursive()`` are SQL fragments and always follow the raw SQL policy,
even if they match a PHP function name. Pass a builder or a callable object
for structured composition. Nested WHERE callbacks must be closures or
invokable objects; convert trusted callable descriptors with
``Closure::fromCallable()`` explicitly.

Structured child queries capture SQL structure, bindings and provenance when
attached to the parent. Complete child builders before attaching them. A
subsequent edit to the original builder or to a retained JOIN callback object
affects only the original object.

Writes
------

- ``insert()``, ``insertGetId()``, ``insertIgnore()``, ``insertReturning()``
- ``insertIfAbsent($values, $uniqueBy)`` (since 6.3; explicit unique-key columns)
- ``insertIfAbsentAny($values)`` (since 6.4; see :doc:`query-builder` for native eligibility and conflict semantics)
- ``update()``, ``delete()``, ``truncate()``
- ``upsert()``, ``upsertReturning()``

``truncate()`` preserves identity state and never cascades. Cache invalidation
is deferred until the outer transaction commits.

Structured ``update()`` and ``delete()`` accept one unaliased target table
with optional WHERE predicates. Read ordering does not affect these writes.
Joined, CTE-based and limited mutations require the explicit SQL statement API
and its raw SQL policy.

Pagination/Streaming
--------------------

- ``paginate()``, ``simplePaginate()``, ``cursorPaginate()``
- ``chunk()``, ``chunkById()``, ``lazyById()``
- ``cursor()``, ``stream()``, ``unbufferedStream()``

Streaming and lazy iterators remain bound to their connection for the full
iterator lifetime. They must not escape ``PoolManager::using()``; pooled callers
should retain an explicit ``ConnectionLease`` until iteration completes.

``cursorPaginate()`` retains existing ordering and appends the supplied unique
column as its final tie-breaker. Returned ``next_cursor`` and
``previous_cursor`` tokens are opaque and query-bound. It supports at most eight
order columns. In joined queries, colliding qualified result columns must use
``addSelectAs()`` so every cursor value maps to one output key.

Caching
-------

- ``cacheFor()``, ``cacheTags()``, ``cacheKey()``, ``withoutCache()``

Caching is opt-in. ``cacheKey()`` adds caller identity but never replaces the
compiled SQL and binding identity.

Read routing
------------

``onWriter()`` pins a materialized SELECT to the writer. For PostgreSQL,
``afterReplicaPosition($token)`` permits a standby that has replayed the
position returned by ``Connection::replicaPosition()``. Otherwise DBLayer
requires a writer that can prove the same position. See :doc:`connections`
for the permissions and replication coverage.

Other
-----

- ``lockForUpdate()``, ``sharedLock()`` (writer-routed, cache-bypassing; SQLite rejects row-level locks)
- ``when()``, ``unless()``
- ``toSql()``, ``toSelectSql()``, ``toPayload()``
- ``getBindings()``, ``getComponents()``

The read-only ``getComponents()`` snapshot exposes structured children as
``QueryPayload`` values and complex joins as component arrays.
