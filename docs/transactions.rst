Transactions
============

Introduction
------------

DBLayer supports manual and closure transactions, including nested transaction
levels where savepoints are available for the active driver.

.. contents:: On This Page
   :depth: 2
   :local:

Closure Transaction
-------------------

.. code-block:: php

   DB::transaction(function (): void {
       DB::table('accounts')->where('id', '=', 1)->update(['balance' => 900]);
       DB::table('accounts')->where('id', '=', 2)->update(['balance' => 1100]);
   });

If an exception is thrown inside the callback, DBLayer rolls back its owned
frame and rethrows. The callback must return with the same frame active;
complete or roll back any nested transactions before returning.

Manual Transaction
------------------

.. code-block:: php

   DB::beginTransaction();
   try {
       DB::table('orders')->insert(['user_id' => 1, 'total' => 100]);
       DB::commit();
   } catch (Throwable $e) {
       DB::rollBack();
       throw $e;
   }

Native PDO Transaction Ownership
--------------------------------

DBLayer-managed transactions and externally owned native PDO transactions have
different ownership contracts. If application code begins a transaction directly
on the underlying PDO handle, DBLayer does not own that commit lifecycle.

While an externally owned native transaction is active:

- query-result caching is bypassed;
- ``Connection::afterCommit()`` is rejected because DBLayer cannot know when the
  external owner will commit;
- cache-aware structured DBLayer writes are rejected rather than pretending that
  invalidation can be deferred safely.

Use ``DB::transaction()`` or ``Connection::transaction()`` when DBLayer should
own commit-aware cache invalidation and after-commit callbacks. If the application
owns the native PDO transaction, it must also own the corresponding cache and
commit side-effect policy.

Managed Frame Ownership
-----------------------

Every managed transaction/savepoint has a distinct frame identity. The
callback executor verifies the original physical writer and frame before
running the callback, committing or rolling back. Nested transactions use
distinct native savepoint names rather than reusing names at the same depth.

If a callback or observer commits its owned transaction early, starts a
replacement, or leaves nested frames unbalanced, the executor rejects
completion. It does not automatically finalize the replacement or unbalanced
frame and does not replay the callback. Explicitly resolve outstanding frames
or discard the connection. A pool will not reuse a connection with an active
managed or native transaction. Previously committed changes are not undone.

Do not call native PDO transaction-control methods or issue raw transaction
control SQL inside managed transaction callbacks. PDO has no portable native
transaction identity across supported engines; a direct commit and begin on
the same handle can bypass managed identity tracking. Unique native savepoints
reduce accidental name reuse but are not a universal native transaction
sentinel. DBLayer makes no guarantee against arbitrary raw PDO transaction
replacement. This boundary also applies to migrations and guarded DDL.

Retry Attempts
--------------

Use retry attempts for transient failures:

.. code-block:: php

   DB::transaction(function (): void {
       // critical write path
   }, attempts: 3);

When retries are enabled, write logic must be idempotent or safely repeatable.
Prefer transaction-level retry for deadlocks/serialization failures over
retrying standalone non-idempotent statements. Automatic callback replay is
limited to failures before the commit phase. Once commit starts, DBLayer
propagates a failure without replaying the callback, even when its message
resembles a transient conflict. An uncertain top-level commit discards the
native connection. Reconcile the durable result using an application-owned
idempotency key before retrying; after-commit callbacks may not have run.
DBLayer conservatively invalidates pending query-cache tags when a commit
outcome is ambiguous.
Manual DBLayer-managed top-level commits also discard the connection and clear
pending callbacks for recognized connection-loss or unknown-completion errors.
They surface a TransactionException (preserving the original PDO exception
when thrown). Deterministic native failures retain the existing managed state
for caller-directed recovery. A successful rollback is not proof that an
ambiguous COMMIT was rejected.

Failed prepared statements are reset before query retry or transaction recovery,
including when exception traces retain their arguments. Cursor cleanup preserves
an execution failure as the primary exception. This does not make ambiguous
writes safe to retry; use idempotency and the appropriate transaction boundary.

After-Commit Callbacks
----------------------

Use ``DB::afterCommit()`` to defer side effects until the surrounding
top-level transaction commits successfully:

.. code-block:: php

   DB::transaction(function ($connection): void {
       $connection->table('orders')->insert(['reference' => 'order-42']);

       DB::afterCommit(function (): void {
           // Publish an event, invalidate a cache entry, or notify another system.
       });
   });

Callbacks registered outside a transaction run immediately. Nested callbacks
are promoted when their savepoint commits and discarded when their savepoint
rolls back. If a retry attempt rolls back, its callbacks are discarded before
the next attempt starts.

After-commit callbacks run only after the database commit is durable. If one
fails, DBLayer still runs the remaining callbacks and rethrows the first
failure; the already committed database write cannot be rolled back. Design
callbacks to be idempotent and send operational failures to your retry or
monitoring system.

Read-Only Transactions
----------------------

.. code-block:: php

   DB::readOnlyTransaction(function ($connection): int {
       return (int) $connection->scalar('select count(*) from reports');
   });

DBLayer sets and checks PostgreSQL's native read-only mode before the
transaction-begin event and the callback. PostgreSQL applies its native
read-only rules, including its handling of temporary tables.

Read-only transactions require a top-level PostgreSQL transaction. Nesting
this mode or selecting another driver raises a transaction exception before
the callback runs.

Execution Budgets
-----------------

Combine transaction logic with query-level timeout/deadline wrappers:

.. code-block:: php

   DB::withQueryTimeout(500, function (): void {
       DB::transaction(function (): void {
           DB::select('select 1');
       });
   });

.. note::

   Timeouts and deadlines are query-execution controls, not transaction-level
   lock-time guarantees. Database engine behavior still applies.

Introspection
-------------

- ``DB::transactionLevel()``
- ``DB::transactionStats()``

Transaction lifecycle notifications observe published managed ownership. The
outer beginning notification follows the level update. The committed
notification follows all after-commit callbacks (including query-cache
invalidation), and is still emitted if one of those callbacks fails. A
committed event indicates native commit, not success of every callback.

SQLite write transaction mode
-----------------------------

SQLite does not support row-level SELECT locks. On PHP 8.5 and newer, set
``transaction_mode`` to ``immediate`` in the SQLite connection configuration
to acquire the database write reservation when PDO begins a managed transaction.
Use a separately named connection for write-intensive operations when readers
should keep the default deferred mode. ``exclusive`` is also supported and can
block readers in rollback-journal mode. Explicit non-deferred modes are rejected
on runtimes without the native PDO attribute; no raw SQL transaction emulation
is used. The named option takes precedence over the same native PDO option.

.. code-block:: php

   DB::addConnection([
       'driver' => 'sqlite',
       'database' => '/path/to/database.sqlite',
       'transaction_mode' => 'immediate',
   ], 'sqlite_writer');

   DB::transaction(function ($connection): void {
       // Read and write without a separate row-lock clause.
   }, 1, 'sqlite_writer');
