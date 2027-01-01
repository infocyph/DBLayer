API: Driver Capabilities
========================

Class: ``Infocyph\DBLayer\Driver\Support\Capabilities``

Capabilities make SQL feature branching explicit. Instead of guessing by driver
name in application code, query capability flags and choose the correct path.

Read capabilities via:

.. code-block:: php

   $caps = DB::capabilities();

Fields
------

- ``supportsReturning``
- ``supportsInsertIgnore``
- ``supportsUpsert``
- ``supportsSavepoints``
- ``supportsSchemas``
- ``supportsJson``
- ``supportsWindowFunctions``
- ``supportsTargetedInsertConflict`` (native targeted claim pathway; not a guarantee of schema eligibility or server-version support)
- ``supportsStrictInsertClaim`` (strict native INSERT claim pathway)

Built-in Driver Matrix
----------------------

.. list-table::
   :header-rows: 1

   * - Driver
     - Returning
     - Insert Ignore
     - Upsert
     - Savepoints
     - Schemas
     - JSON
     - Window Functions
   * - MySQL
     - no
     - yes
     - yes
     - yes
     - yes
     - yes
     - yes
   * - MariaDB 10.5+
     - yes
     - yes
     - yes
     - yes
     - yes
     - yes
     - yes
   * - PostgreSQL
     - yes
     - no
     - yes
     - yes
     - yes
     - yes
     - yes
   * - Microsoft SQL Server
     - yes (``OUTPUT``)
     - no
     - yes (``MERGE``)
     - yes
     - yes
     - yes
     - yes
   * - SQLite
     - no
     - yes
     - yes
     - yes
     - no
     - yes
     - yes

The public ``Returning`` capability is semantic. PostgreSQL/MariaDB emit
``RETURNING`` while SQL Server emits its native ``OUTPUT INSERTED`` form. The
five canonical built-in pathways are ``mysql``, ``mariadb``, ``pgsql``,
``mssql``, and ``sqlite``.

The targeted conflict flag is true for PostgreSQL, SQLite and SQL Server.
MySQL and MariaDB instead declare ``supportsStrictInsertClaim`` for the
restricted strict INSERT path. ``Capabilities::supportsAtomicClaim()``
combines the two strategies. These flags describe an available pathway, not
universal schema eligibility. See :doc:`query-builder` for the claim contracts.
The targetless ``insertIfAbsentAny()`` method uses the same capability flags.
Custom drivers default to false and must preserve the
selected native conflict semantics before advertising a claim pathway.

Native constraint failures
--------------------------

``DBException::nativeConstraintKind($driver)`` reports ``unique``,
``foreign_key``, ``check`` or ``not_null`` when the driver's SQLSTATE and
native code establish the kind. SQL Server's shared error code for foreign keys
and CHECK constraints returns ``foreign_key_or_check``. Unclassified failures
return ``null``. SQLite may need extended result codes to distinguish the kinds.
The classification does not identify a specific constraint or imply that an
operation is safe to retry.

Custom Driver Contract
----------------------

Custom ``DriverInterface`` implementations compile their native plan syntax
through ``compileExplain()``. Unsupported option combinations must be rejected
explicitly rather than silently ignored. The method receives the SELECT SQL, the
``analyze``, ``buffers``, and ``verbose`` booleans, and an optional server
version. SQL Server is the one built-in exception: its session-scoped
SHOWPLAN/STATISTICS modes require connection-level coordination rather than one
portable compiled statement.

The base ``DriverInterface`` remains compatible with DBLayer 4.0. Managed
transactions use the native PDO lifecycle, so custom drivers do not need a
separate transaction-start capability.

Native mutation projections
---------------------------

``Connection::supportsNativeReturning(QueryType::INSERT, $upsert)`` resolves
native INSERT or UPSERT projection syntax against the current write server
version. Version metadata is memoized per native PDO handle. It returns false
for UPDATE and DELETE because those projections are not implemented by the
current structured mutation pipeline, even when the database supports them.
This is an explicit capability query, not a change to the legacy declared
``supportsReturning()`` flag or existing emulation/fallback contracts.
SQLite requires 3.35 or later; MariaDB requires 10.5 or later. MySQL remains
unsupported. Table-specific restrictions such as SQL Server trigger rules
still apply.
