API: Pooling
============

Classes:

- ``Infocyph\DBLayer\Connection\Pool``
- ``Infocyph\DBLayer\Connection\PoolManager``
- ``Infocyph\DBLayer\Connection\ConnectionLease``

DBLayer pooling is process-local. One pool belongs to one PHP process/worker
generation; it is not a cross-worker connection pool.

Pool
----

- ``addConfig()``, ``rotateConfig()``, ``drain()``
- ``getConnection()``, ``releaseConnection()``, ``removeConnection()``
- ``warmUp()``
- ``healthCheck()``, ``getStats()``, ``resetStats()``
- ``closeAll()``

``min_connections`` creates lazy wrappers rather than eagerly opened PDO
handles. ``warmUp()`` is the explicit host-controlled readiness operation for
opening distinct primary handles. It is synchronous, respects
``max_connections``, and does not install a timer or own worker lifecycle.

PoolManager
-----------

- ``checkout()``
- ``using()``
- ``get()``, ``release()``
- ``warmUp()``
- ``getPool()``

``checkout()`` is the preferred API for persistent, interleaved, Fiber-based,
or DI-owned runtimes because it returns an explicit ownership token.
Optional ``deadline`` uses monotonic seconds and ``pause`` receives
microseconds. ``getStats()`` includes exhaustion, wait, and timeout counts.

``using()`` is callback-scoped. It releases the lease when the callback
returns and rejects a ``Traversable`` result that would escape after release.
For streams, cursors, lazy iteration, or another deferred connection-bound
result, use ``checkout()`` and retain the lease until iteration completes.
A callback failure remains primary if lease cleanup also fails; the cleanup
failure is recorded in the database event diagnostics.

ConnectionLease
---------------

- ``connection()``
- ``name()``
- ``isReleased()``
- ``release()``

A lease represents exactly one checkout generation. Access after release,
double release, stale release, and release through a bare connection while an
active tokenized checkout exists are rejected. The low-level pool also rejects
manager-owned releases and duplicate idle releases. A failed release consumes
the lease. A new tokenized checkout has a distinct logical connection even
when it reuses the same sanitized PDO. Direct low-level checkouts are for
strictly scoped callers.

Worker Lifecycle
----------------

Create or retain one pool per worker generation after any fork. During
host-controlled drain, settle active work and call ``Pool::closeAll()``. Never
carry opened PDO handles across a fork.

Before an eligible connection returns to idle reuse, the pool invokes
``Connection::resetRuntimeStateForReuse()``. If sanitation fails, an active
iterator remains, the connection is unhealthy, or lifetime limits are exceeded,
the wrapper is discarded instead of reused. Configuration replacement is
rejected by ``addConfig()`` while a wrapper is checked out or reserved for
health inspection. Use ``rotateConfig()`` to admit future checkouts with
new credentials while current leases finish. ``drain()`` closes idle
capacity for a name and retires active handles on release. Health checks
probe idle connections only, reserving each during the probe.

Native session integrity
------------------------

Pool registration rejects native persistent PDO settings on every endpoint.
Reuse restores supported native enforcement switches and compares observable
session identity and settings against the recorded baseline. Detected drift or
unverifiable state discards the wrapper. This is not a complete reset of all
server-side state: use a dedicated nonpooled connection for untracked temporary
objects, native advisory/application locks or arbitrary session changes unless
you explicitly clean and verify them. Discarding an in-memory SQLite handle
also discards its data. See :doc:`limitations` for backend-specific boundaries.
