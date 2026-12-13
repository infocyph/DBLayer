Query Builder
=============

Introduction
------------

The query builder is the primary SQL composition interface. It is designed to
stay explicit: you can always inspect generated SQL and bindings before
execution.

When to Use QueryBuilder
------------------------

Use QueryBuilder when query shape changes often or is naturally SQL-heavy:

- endpoint-specific filtering and sorting
- joins across multiple tables
- ad-hoc reporting queries
- CTE/subquery composition

If you keep repeating the same tenant/soft-delete/default-order rules for one
table, switch to ``repository`` and keep QueryBuilder as an escape hatch.

.. contents:: On This Page
   :depth: 2
   :local:

Basic Select
------------

.. code-block:: php

   $rows = DB::table('users')
       ->select('id', 'name', 'email')
       ->where('active', '=', 1)
       ->orderBy('id', 'desc')
       ->limit(20)
       ->get();

Use ``toSql()`` + ``getBindings()`` during debugging to verify generated SQL:

.. code-block:: php

   $query = DB::table('users')->where('active', '=', 1);
   $sql = $query->toSql();
   $bindings = $query->getBindings();

Result Shapes and Opt-In Cache
------------------------------

``get()`` returns a plain row list. ``collect()`` returns ArrayKit 5's
``Collection`` directly, while ``lazyCollection()`` adapts bounded keyset
iteration to ArrayKit's ``LazyCollection`` transformations.

.. code-block:: php

   $rows = DB::table('users')->where('active', '=', 1)->collect();
   $lazy = DB::table('users')->orderBy('id')->lazyCollection(500);

   $cached = DB::table('users')
       ->where('active', '=', 1)
       ->cacheFor(120)
       ->cacheTags('users')
       ->get();

Caching is strictly opt-in. See ``caching`` for transaction-safe invalidation
and automatic bypass rules.

Writes
------

.. code-block:: php

   $id = DB::table('users')->insertGetId([
       'name' => 'Alice',
       'email' => 'alice@example.test',
   ]);

   DB::table('users')->where('id', '=', $id)->update(['name' => 'Alice Updated']);

For bulk conflict handling, use ``upsert()``. Inserts, ignored inserts, upserts,
and returning upserts automatically split oversized parameter sets into safe,
transactional batches. For read-back behavior, use ``upsertReturning()`` and
rely on capability-aware fallback. Unsupported insert-ignore or upsert behavior
raises ``QueryException``; DBLayer never degrades either operation to plain
``INSERT``.

Atomic claim (since 6.3)
~~~~~~~~~~~~~~~~~~~~~~~~

``insertIfAbsent($values, $uniqueBy)`` accepts one associative row and a nonempty
list of unique-key columns. Since 6.4, ``insertIfAbsentAny($values)`` accepts one
associative row and uses any native unique-key conflict on an eligible table.
Targetless claims check that the table has a visible native unique key. For a
claim to prevent duplicates, a native unique constraint must cover the
inserted row. Rows outside a partial or filtered unique index predicate can
repeat, as can keys containing NULL on engines where those values are
distinct for uniqueness.

PostgreSQL and SQLite use native conflict clauses rather than a preceding
lookup or a no-op update. PostgreSQL claims require origin replication role,
validated foreign-key and CHECK constraints, and no row-level security on the
target table. This conservative eligibility rule does not affect ordinary
INSERTs or establish a complete existing-data integrity audit.
PostgreSQL targetless claims reject tables with
exclusion indexes because targetless native ON CONFLICT could otherwise
suppress a non-unique exclusion violation.

Both SQL Server claim modes require enabled and trusted foreign-key and CHECK
constraints. Re-enabling with CHECK alone may leave existing data unvalidated;
use WITH CHECK CHECK CONSTRAINT after remediation to restore trust.

SQL Server targetless claims use strict INSERT/OUTPUT and native duplicate
codes. Tables with dependent unique indexed views are rejected in targetless
mode because duplicate codes cannot distinguish the view's uniqueness
constraint from the base table's. Unmanaged implicit transactions are rejected.
PDO-owned manual-commit transactions are permitted when XACT_ABORT is off;
the native transaction must remain committable with the same nesting count
after a duplicate. With XACT_ABORT on inside a caller transaction, use an
eligible explicit target. DBLayer does not change session settings.

Use an explicit target when only the specified unique conflict should return
false:

.. code-block:: php

   $claimed = DB::table('claims')->insertIfAbsent(
       ['tenant_id' => 7, 'claim_id' => 'request-1'],
       ['tenant_id', 'claim_id'],
   );

Use ``insertIfAbsentAny()`` when any native unique-key conflict should return
false:

.. code-block:: php

   $claimed = DB::table('claims')->insertIfAbsentAny(
       ['tenant_id' => 7, 'claim_id' => 'request-1'],
   );

A true result means insertion in the current transaction, not durable commit.
A false result means a proven conflict under the selected mode; it leaves the
existing row unchanged. Native unrelated errors and
contention propagate rather than being treated as duplicates. A managed outer
transaction retains ownership of commit and rollback. Claims reject an
observable writer or transaction ownership change before native execution;
raw same-handle transaction replacement that leaves native state unchanged
cannot be detected portably. If immediate cache or
recorder processing fails after the native outcome is known, the exception's
``atomicClaimInserted()`` is true or false for that outcome; null means no
proven outcome. Inspect the transaction state and repair cache state before
recovery rather than retrying the mutation. A deferred after-commit callback
failure is a separate transaction-level error.

.. warning::

   Atomic claims require PDO exception error mode on the actual write handle.
   Claims also require schema-level eligibility: a real native conflict
   key, no insert-suppressing or key-rewriting trigger/rule, and native
   constraint/null semantics appropriate to the application. Zero affected rows
   cannot distinguish an expected conflict from an insert-suppressing trigger.
   DBLayer checks the native table catalog before executing a claim,
   rejecting user triggers, rewrite rules and non-ordinary tables. PostgreSQL
   rejects replication-role sessions and disabled/replica-only internal triggers.
   SQLite
   requires 3.37 or later for its table catalog and supports main/TEMP tables;
   attached schemas are not eligible. CHECK enforcement must be enabled;
   tables with foreign keys also require native foreign-key enforcement.
   Schema migrations and session schema
   changes must be quiescent during claims; the catalog preflight is not a
   concurrent-DDL synchronization protocol. The integration suite exercises
   eligible schemas on PostgreSQL, SQLite, MySQL, MariaDB and SQL Server.
   MySQL/MariaDB use strict INSERT only for a trigger-free InnoDB base table
   with a full-column unique key exactly matching the requested columns for
   targeted claims. Targetless claims do not need key-name attribution.
   Strict mode and constraint checks must be enabled, and direct schema/table
   TRIGGER metadata visibility must be provable. Targeted claims on tables
   with multiple unique keys require simple index/table identifiers, an English
   native diagnostic and exact catalog-verified key-name attribution. An ambiguous,
   unrecognized, quoted or non-ASCII duplicate diagnostic propagates as an error.
   Temporary tables and ambiguous grants fail explicitly. SQL Server targeted
   claims use conditional INSERT/OUTPUT with an exact enabled unique B-tree key containing
   nonnullable, noncomputed, nonidentity native integer, bounded character or
   uniqueidentifier columns. Integers require exact PHP integers; character
   keys currently require printable ASCII within the catalog length, and UUID
   keys require canonical 36-character hex format. Native casts and catalog
   collation are shared by the locked comparison and insertion projection. It rejects triggers, row-level security, IGNORE_DUP_KEY indexes,
   disabled CHECK/foreign-key constraints, unsupported table types, incomplete
   metadata visibility and sessions with ANSI_WARNINGS OFF. Nullable keys and
   other unqualified native types remain outside the targeted claim contract.

   Each claim requires native metadata preflight: one catalog execution for
   PostgreSQL, SQLite and SQL Server; MySQL/MariaDB require two. These checks
   are outside DBLayer logical query counters and add to end-to-end latency.
   The qualification fixture measures targeted and targetless catalog paths
   separately on all five engines. SQL Server targetless duplicates inside a
   caller transaction also verify that the native transaction remains committable
   with its original count. The release workload reports expected PostgreSQL
   catalog executions separately from the logical counters; these are not
   server-observed network round-trip measurements. Live preflight is retained
   rather than caching potentially stale schema or session eligibility.

``truncate()`` has one conservative cross-driver contract: remove every row,
preserve the current identity/sequence position, never cascade to dependent
tables, and invalidate the table cache dependency only after durable commit.
MySQL and SQLite compile this operation as ``DELETE FROM``; PostgreSQL uses
``TRUNCATE TABLE`` without ``RESTART IDENTITY`` or ``CASCADE``. Rollback follows
the active engine's transaction guarantees.

Running SQL Queries
-------------------

For cases where fluent chaining is not required, use raw SQL helpers:

.. code-block:: php

   $rows = DB::select('select * from users where active = ?', [1]);
   $count = DB::scalar('select count(*) from users');

Dynamic Filtering Pattern
-------------------------

.. code-block:: php

   $rows = DB::table('users')
       ->select('id', 'email', 'role', 'active')
       ->when($onlyActive, fn ($q) => $q->where('active', '=', 1))
       ->when($role !== null, fn ($q) => $q->where('role', '=', $role))
       ->when($search !== null && $search !== '', function ($q) use ($search) {
           $term = '%' . $search . '%';

           return $q->whereNested(function ($inner) use ($term) {
               $inner->where('email', 'like', $term)
                   ->orWhere('name', 'like', $term);
           });
       })
       ->orderBy('id', 'desc')
       ->forPage($page, 20)
       ->get();

Result projections
------------------

``pluck(column, key)`` accepts exact result labels. For a single, unambiguous
source with a wildcard or simple identifier projection, a qualified column
matching the source name or alias also resolves to its PDO output label.
For joins, unions or computed/aliased projections, select explicit output aliases
with ``addSelectAs()`` and use those labels. Qualified names do not authorize or
change the underlying SQL or its filters.

Advanced SQL
------------

- CTE: ``with()``, ``withRecursive()``

For recursive queries, compose the anchor and recursive members using builders
and ``unionAll()``; bind tenant/root/depth values through predicates. Use
``joinComplexAs()`` for tenant-correlated recursive joins and ``selectRaw()``
only for trusted constant expressions such as ``0 AS depth`` and
``p.depth + 1 AS depth``. Raw expressions remain subject to the configured raw
SQL policy. A complete raw UNION string may be rejected by the injection
heuristic even when its values are bound; do not disable security to bypass it.

.. code-block:: php

   $anchor = $db->table('tree')->select('id', 'tenant_id')
       ->selectRaw('0 AS depth')->where('id', $root)->where('tenant_id', $tenant);
   $step = $db->table('tree')->as('t')->select('t.id', 't.tenant_id')
       ->selectRaw('p.depth + 1 AS depth')
       ->joinComplexAs('descendants', 'p', static function ($join): void {
           $join->on('t.parent_id', '=', 'p.id')->on('t.tenant_id', '=', 'p.tenant_id');
       })->where('p.depth', '<', $maxDepth);
   $rows = $db->query()->withRecursive('descendants', $anchor->unionAll($step))
       ->from('descendants')->select('id', 'depth')->orderBy('id')->get();

The bound depth predicate limits recursion even when the data contains a cycle.
Validate the maximum depth as a nonnegative, application-bounded integer before
building the query. Depth zero returns only the anchor. Repeated nodes are
possible with UNION ALL; depth limiting does not detect or eliminate cycles,
bound total rows in a branching graph, or serialize concurrent graph changes.
Native recursion limits and query deadlines still apply. DBLayer does not infer
a termination condition from an arbitrary recursive query.

Other advanced query helpers:

- Subquery source: ``fromSub()``
- Derived-table joins: ``joinSub()``, ``leftJoinSub()``, ``rightJoinSub()``
- Window helper: ``selectWindow()`` (structured parameterless functions or explicit ``Expression`` for other developer-owned SQL)
- Upsert returning: ``upsertReturning()``
- Native execution plans: ``explain()``
- Structured source aliases: ``as()``
- Structured join aliases: ``joinAs()`` / ``leftJoinAs()`` / ``rightJoinAs()``

Aliases are separate validated identifiers; do not put ``"orders as o"`` in a
table argument:

.. code-block:: php

   $rows = DB::table('orders')->as('o')
       ->joinAs('users', 'u', 'o.user_id', '=', 'u.id')
       ->addSelectAs('o.id', 'order_id')
       ->addSelectAs('u.email', 'user_email')
       ->get();

Example CTE:

.. code-block:: php

   $rows = DB::table('orders')
       ->with('big_orders', function ($q): void {
           $q->from('orders')->select('id', 'amount')->where('amount', '>', 1000);
       })
       ->from('big_orders')
       ->selectRaw('count(*) as c')
       ->get();

Reporting Scenario
------------------

.. code-block:: php

   $rows = DB::table('orders')
       ->join('users', 'orders.user_id', '=', 'users.id')
       ->select('users.email')
       ->selectRaw('sum(orders.amount) as total_amount')
       ->selectRaw('count(*) as order_count')
       ->groupBy('users.email')
       ->having('order_count', '>=', 3)
       ->orderBy('total_amount', 'desc')
       ->get();

For selective reporting queries, aggregate detail rows before joining them:

.. code-block:: php

   $totals = DB::table('orders')
       ->select('customer_id')
       ->selectRaw('sum(total_amount) as total_spent')
       ->where('order_date', '>=', $start)
       ->where('order_date', '<', $end)
       ->groupBy('customer_id');

   $rows = DB::table('customers')
       ->leftJoinSub(
           $totals,
           'order_totals',
           'customers.id',
           '=',
           'order_totals.customer_id',
       )
       ->where('customers.status', '=', 'active')
       ->get();

Use ``explain()`` before and after changing the query or its indexes:

.. code-block:: php

   $plan = $query->explain();

   // PostgreSQL only; executes the SELECT:
   $measured = $query->explain(analyze: true, buffers: true);

See ``performance-optimization`` for driver options, safety constraints, index
design, and benchmark acceptance.

Pagination and Streaming
------------------------

- ``paginate()``
- ``simplePaginate()``
- ``cursorPaginate()``
- ``chunk()`` / ``chunkById()``
- ``lazyById()`` / ``lazy()``
- ``cursor()`` / ``stream()`` / ``unbufferedStream()``

Prefer ``chunkById()`` over offset-based chunking for large or changing tables.
It is more stable when rows are inserted/deleted during iteration.

Composite Cursor Pagination
~~~~~~~~~~~~~~~~~~~~~~~~~~~

Use a stable business order followed by a unique tie-breaker:

.. code-block:: php

   $page = DB::table('events')
       ->where('tenant_id', '=', $tenantId)
       ->orderBy('created_at', 'desc')
       ->cursorPaginate(
           perPage: 100,
           cursor: $requestCursor,
           uniqueColumn: 'id',
           direction: 'asc',
       );

   $next = $page->nextCursor();
   $previous = $page->previousCursor();

Existing order clauses are retained. If ``id`` is absent it is appended as the
final order, preventing equal ``created_at`` values from being skipped.
Ordered columns must be selected, non-null scalar values. Cursors are bound to
the filter bindings and order definition, so changing tenant, filters, or order
invalidates the token.

Cursor pagination accepts at most eight order columns. If a joined projection
contains qualified columns with the same output name (for example
``users.id`` and ``orders.id``), select ordered columns with ``addSelectAs()``;
ambiguous cursor result keys are rejected before execution.

Keyset speed still depends on the database index. Put equality filters first,
then the ordered cursor columns in the same sequence. The example above
normally needs ``(tenant_id, created_at, id)``. Verify production shapes with
the database's ``EXPLAIN`` output; cursor syntax cannot compensate for a
sequential scan or filesort.

For resumable jobs, ``lazyById($size, 'id', $checkpoint)`` executes bounded
keyset batches and releases each statement between batches. ``cursor()`` and
``stream()`` hold one PDO statement. ``unbufferedStream()`` adds a driver-level
bounded-memory guarantee but also occupies the connection while active.

.. warning::

   A streaming or lazy iterator is connection-bound for its full lifetime. Do
   not return ``cursor()``, ``stream()``, ``unbufferedStream()``, ``lazy()`` or
   another connection-backed ``Traversable`` from ``PoolManager::using()``.
   That callback releases its lease before the iterator can be consumed and
   DBLayer rejects the escape. For pooled streaming, hold an explicit
   ``ConnectionLease`` until iteration finishes and release it in ``finally``.

Cursor pagination tolerates ordinary concurrent inserts and deletes, but it is
not a historical snapshot. When an export requires one fixed view of the data,
run the traversal inside an explicitly configured repeatable-read transaction.
Long snapshots retain database history and occupy a connection, so prefer
checkpointed ``lazyById()`` jobs when exact snapshot consistency is unnecessary.

Branching Queries Safely
------------------------

QueryBuilder is mutable. Use ``cloneBuilder()`` when you branch from the same
base query.

.. code-block:: php

   $base = DB::table('orders')->where('status', '=', 'paid');

   $today = $base->cloneBuilder()
       ->where('created_at', '>=', $todayStart)
       ->count();

   $thisMonth = $base->cloneBuilder()
       ->where('created_at', '>=', $monthStart)
       ->count();

Locks
-----

- ``lockForUpdate()``
- ``sharedLock()``

Lock syntax is compiled per driver. You can inspect SQL via ``toSql()`` if you
need to verify emitted dialect-specific lock clauses. SQLite has no row-level
locking clauses; both methods throw instead of silently compiling an unlocked
SELECT. Use an atomic conditional write or an explicit SQLite write transaction.

Structured locking reads, including compiled child queries, select the writer
rather than a read replica and bypass query-result caching even with explicit
cache tags. ``get()``, ``stream()`` and ``unbufferedStream()`` preserve this
intent without marking the read as a write. Native SQL syntax restrictions
still apply to locks inside derived sources, CTEs and UNION branches. A grouped
WHERE predicate cannot specify an independent row lock.

For locks that must survive a statement or iterator, use an explicit managed
transaction and consume the complete iterator inside it. Autocommit does not
provide a portable transaction-scoped locking guarantee. Raw SQL entry points
do not infer structured locking intent.

.. note::

   Use ``chunkById()`` + deterministic ordering for long-running jobs. It is
   safer than offset pagination under concurrent writes.

See Also
--------

- ``choosing-api`` for DB vs QueryBuilder vs Repository decisions.
- ``repository`` for reusable table policy features.
