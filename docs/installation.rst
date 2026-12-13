Installation
============

Requirements
------------

- PHP ``^8.4``
- ``ext-filter``, ``ext-pdo``
- ``infocyph/arraykit`` ``^5.4``
- ``infocyph/cachelayer`` ``^4.2``
- ``psr/log`` ``^3.0.2``
- Optional per driver:
  - ``ext-pdo_mysql`` (MySQL and MariaDB)
  - ``ext-pdo_pgsql`` (PostgreSQL)
  - ``ext-pdo_sqlsrv`` (Microsoft SQL Server)
  - ``ext-pdo_sqlite`` (SQLite)
- Optional identifier generation: ``infocyph/uid``. DBLayer's ``uuid`` and
  ``ulid`` schema helpers declare storage and do not require a generator.

DBLayer keeps CacheLayer as a direct dependency because query-result caching
and migration locking integrate with CacheLayer contracts. Ordinary database
paths remain cache-cold until a cache-backed feature is selected.

Optional integrations use Runwire ``^4.1.1`` for host-owned runtime context and
InterMix ``^11.3`` for automatic repository parameter binding. Install them
only when the application uses those capabilities; DBLayer does not start
workers or event loops.

Driver Notes
------------

DBLayer can be installed once and used across multiple engines, but each
runtime environment must have the extension for the active driver enabled.

- Local/dev usually uses ``pdo_sqlite`` for fast setup. Native SQLite ALTER
  CHECK and nullability operations require SQLite 3.53.0 or later; no hidden
  table rebuild is used. Native immediate/exclusive transaction modes require
  PHP 8.5+ with the corresponding PDO attribute.
- Production MySQL requires ``pdo_mysql`` and uses DBLayer's dedicated ``mysql`` pathway.
- Production MariaDB requires ``pdo_mysql`` but remains the independent ``mariadb`` pathway.
- Production PostgreSQL requires ``pdo_pgsql``; ``psql``/``postgresql`` are aliases of ``pgsql``.
- Production Microsoft SQL Server requires Microsoft's ``pdo_sqlsrv`` extension;
  ``sqlsrv``/``sqlserver`` aliases normalize to the ``mssql`` pathway.

Install
-------

.. code-block:: bash

   composer require infocyph/dblayer

Quick Verification
------------------

After install, verify autoload + extension availability:

.. code-block:: bash

   composer show infocyph/dblayer
   php -m

Check the output for PDO and the required native driver module.

If you see only ``PDO`` but not a driver module, connection creation will fail
for that specific driver.

Development Dependencies
------------------------

The Linux release-workload and process-isolation tests require ``ext-pcntl``.
It is not required by applications consuming DBLayer.

.. code-block:: bash

   composer install

Useful local quality checks:

.. code-block:: bash

   composer ic:test:syntax
   composer ic:test:code
   composer ic:tests
