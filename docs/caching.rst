Caching
~~~~~~~

DBLayer uses ``infocyph/cachelayer`` ``^4.3``. Query-result caching is opt-in
and ordinary database-only paths do not need to initialize a cache adapter.

The important runtime rule is ownership: a ``QueryBuilder`` uses the cache
attached to its exact ``Connection`` instance. Result reads and post-commit
invalidation therefore do not depend on process-static ``DB`` registration.

Instance-Owned Cache
--------------------

For DI containers, scoped runtimes, workers, Fibers, or other execution-owned
connection lifecycles, attach the CacheLayer backend directly to the connection:

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;
   use Infocyph\DBLayer\Connection\Connection;
   use Infocyph\DBLayer\Connection\ConnectionConfig;

   $connection = new Connection(
       ConnectionConfig::fromArray([
           'driver' => 'sqlite',
           'database' => __DIR__ . '/../storage/app.sqlite',
       ]),
       'main',
   );

   $connection->setQueryCache(
       Cache::file('dblayer-query', __DIR__ . '/../storage/cache'),
   );

   $users = $connection->table('users')
       ->where('active', '=', 1)
       ->cacheFor(120)
       ->get();

``setQueryCache()`` binds or clears the backend for that exact connection.
``queryCache()`` lazily creates a private in-memory backend when a direct
``Connection`` user opts into ``cacheFor()`` without supplying one explicitly.

To keep an unused backend uninitialized, bind a resolver instead:

.. code-block:: php

   $connection->setQueryCacheResolver(
       static fn () => Cache::file('dblayer-query', __DIR__ . '/../storage/cache'),
   );

The resolver runs on the first query-cache operation, including write
invalidation, and its successful result is retained for that connection.
Ordinary uncached reads, connection setup, reuse cleanup, and disconnect do
not invoke it. ``hasQueryCache()`` reports a configured resolver without
resolving it, so writes still invalidate shared entries before the first
cached read. Failed resolutions can be retried; recursive resolution is rejected.
``setQueryCache()`` replaces or clears a pending resolver. Resolved external
backends retain the existing external-ownership behavior across disconnects;
callers must keep the connection and resolver within the backend's lifetime.

Facade Cache Topology
---------------------

The static facade remains a convenience API for applications that intentionally
use process-level ``DB`` orchestration:

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Cache;
   use Infocyph\DBLayer\DB;

   DB::setCache(Cache::file('dblayer', __DIR__ . '/../storage/cache'));

   DB::setCache(Cache::tiered([
       ['driver' => 'memory', 'namespace' => 'application-l1'],
       ['driver' => 'file', 'namespace' => 'application-l2', 'dir' => '/var/cache/app'],
   ]));

Adapter selection, storage, locking, stampede protection, metrics, TTL, and tag
versions remain CacheLayer responsibilities. DBLayer does not duplicate
adapter-specific configuration.

For execution-scoped runtimes, prefer explicit ``Connection`` ownership over
using ``DB::cache()`` as the correctness boundary.

Direct CacheLayer Usage
-----------------------

CacheLayer can still be used directly for application-owned cache entries:

.. code-block:: php

   $cache = DB::cache();

   $activeUsers = $cache->remember(
       'users.active',
       fn (): array => DB::table('users')->where('active', '=', 1)->get(),
       ttl: 120,
       tags: ['users'],
   );

   $cache->invalidateTag('users');
   $metrics = $cache->exportMetrics();

Query Result Cache
------------------

The database-integrated form is opt-in on ``QueryBuilder``:

.. code-block:: php

   $activeUsers = DB::table('users')
       ->where('active', '=', 1)
       ->cacheFor(120)
       ->cacheTags('users')
       ->get();

   $dashboard = DB::table('users')
       ->where('active', '=', 1)
       ->cacheKey('dashboard.active-users')
       ->cacheFor(new DateInterval('PT2M'))
       ->get();

   $fresh = DB::table('users')->cacheFor(120)->withoutCache()->get();

Automatic result identities include a versioned logical cache scope: connection
name, driver, database, table prefix, effective schema, database username/role
identity, optional ``cache_scope``, the dependency fingerprint (including
``cache_dependency_scope``), result mode, the exact compiled SQL, and
normalized scalar bindings. They do not contain passwords, TLS material, or
physical replica indexes. Result-scope, binding and query digests use SHA3-256.
DBLayer 7 rotates result identities and dependency tags. Existing cache
entries expire independently. Separate SQLite in-memory databases receive
distinct cache identities.

Use ``cache_scope`` when result visibility depends on application/session state
such as RLS or role/tenant policy that is not otherwise represented by the
connection identity. Changing this scope intentionally produces a cold cache
boundary. With PostgreSQL ``schema_startup=false``, DBLayer does not discover
an arbitrary server-managed search path on every query. Qualify non-public
table names, and configure ``cache_scope`` and, where deployments must not
share invalidation tags, ``cache_dependency_scope``. Do not reuse a cache
identity after changing a role or its effective search path.

When multiple independent database deployments deliberately share the same
CacheLayer backend, give those deployments distinct CacheLayer namespaces and/or
logical DBLayer connection identities. Do not rely on credentials or physical
replica addresses to partition result-cache entries.

Tags and Invalidation
---------------------

Builder reads receive tags for their source tables and structured child
queries, including joins, CTEs, unions, and derived tables.
Repository reads also add record and tenant tags where applicable. DBLayer's
internal tags are database-scoped hashes, while caller tags are validated
exactly and rejected when empty, longer than 64 bytes, or outside CacheLayer's
documented tag alphabet.

SQLite uses the same dependency tag for qualified and unqualified references
with the same table name. Tables with the same name across attached databases
can therefore cause extra evictions. The compiled SQL still distinguishes
qualified result keys.

Structured writes schedule invalidation on the owning connection.
Invalidation runs after a successful top-level commit and after an ambiguous
commit outcome, when changes may have persisted. DBLayer discards pending
invalidations for a normal rollback, a rolled-back savepoint, or a failed
attempt that is retried before commit.

Two connection instances may intentionally share the same CacheLayer backend.
When they identify the same database/table dependency, a structured write from
one instance invalidates cached results populated by the other. Configure the
same ``cache_dependency_scope`` to share invalidation across aliases for the
same deployment. Separate cache backends have separate invalidation state.

CacheLayer captures tag generations before resolving a miss. An invalidation
during the SELECT prevents the old result from repopulating the new generation.
A failed invalidation is signaled after the write. DBLayer retries its pending
tags before serving another result from the same cache instance and bypasses
that instance if the retry fails. Pending recovery is bounded to 128 tags.
When recovery exceeds that limit, clear the affected cache namespace and
replace the cache instance. Deployments using independent processes or cache
clients must coordinate backend outage and recovery policy.

Consistency Bypasses
--------------------

Result caching supports associative PDO results. Dry runs via ``pretend()``
bypass cache reads, writes, and invalidation. Existing results are repopulated
on demand when upgrading to the new key format.

Result caching is also bypassed for active managed transactions, sticky
read-after-write state, locking reads, cursors, streaming, lazy/chunked reads,
unsupported resource bindings, raw fragments without explicit tags, and
structured queries composed across connections without explicit tags.
Connections with replicas cache materialized reads sent explicitly to the
writer with ``onWriter()``. Replica-position reads bypass the result cache.

Observed native session changes such as SET ROLE and temporary DDL bypass
result caching until disconnect. Call ``markSessionChanged()`` after changing
the session through an external PDO handle. The application owns raw native
handle lifetimes and session changes made outside DBLayer.

These paths continue to execute normally; they simply do not read or populate
the result cache.

Pass logical tables to ``statementWithDependencies($sql, $bindings, $tables)``
to schedule raw mutation invalidation through the owning connection. For
application-owned tags, use ``DB::invalidateCacheTags()`` or the attached
CacheLayer backend. Structured QueryBuilder and schema DDL mutations schedule
their table-tag invalidation automatically after commit.

Repository Policy
-----------------

Repositories expose the same opt-in policy:

.. code-block:: php

   $user = DB::repository('users')
       ->forTenant(10)
       ->cacheFor(120)
       ->find(42);

Instance-first repositories inherit the cache from their exact connection:

.. code-block:: php

   final class UserRepository extends \Infocyph\DBLayer\Query\ConnectionRepository
   {
       protected function table(): string
       {
           return 'users';
       }
   }

   $users = (new UserRepository($connection))->cacheFor(120);

The repository adds table, tenant, and primary-key record tags while retaining
the transaction and sticky-read consistency rules above.
