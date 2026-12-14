DBLayer Documentation
=====================

DBLayer is a high-performance PHP database layer for PHP ``^8.4`` focused on
predictable SQL behavior, safe defaults, and practical performance features.

This manual is written for backend engineers who want a lightweight library
that still provides:

- A fluent query builder
- Repository-level conveniences
- Multi-driver support (MySQL, MariaDB, PostgreSQL, Microsoft SQL Server, SQLite)
- Read/write splitting with replica strategies
- Transaction and retry controls, writer-owned locks and native SQLite transaction modes
- Structured schema constraints, native catalog inspection, drift comparison and restricted key/CHECK semantic verification
- Durable interrupted migration recovery and guarded destructive DDL
- Native session integrity checks and tokenized pooling
- Security checks, telemetry, profiling, and on-demand database-system monitoring

For the 6.41 release, review :doc:`upgrade-schema-integrity` before deploying
against an existing database or persistent worker fleet.

How To Read This Documentation
------------------------------

If you are new to the project, follow this order:

1. ``installation`` for environment setup.
2. ``quickstart`` for a working end-to-end flow.
3. ``choosing-api`` to choose DB vs QueryBuilder vs Repository.
4. ``configuration`` and ``connections`` to move from local to production use.
5. ``table-repository`` for static repositories and optional bound instances.
6. ``examples-cookbook`` for ready-to-use snippets across all layers.
7. ``query-builder`` and ``repository`` for day-to-day application code.
8. ``relation-loading`` for bounded, explicit relationship projection.
9. ``schema-migrations`` for DDL, deployment migrations, and seeding.
10. ``security``, ``observability``, and ``monitoring`` before deploying.

The API reference sections are intentionally method-oriented and are best used
as lookup pages after reading the guides.

.. toctree::
   :maxdepth: 2
   :caption: Getting Started

   installation
   quickstart
   upgrade-6.0
   upgrade-production-remediation
   upgrade-schema-integrity
   architecture

.. toctree::
   :maxdepth: 2
   :caption: Guides

   configuration
   connections
   choosing-api
   table-repository
   examples-cookbook
   query-builder
   repository
   relation-loading
   schema-migrations
   transactions
   caching
   performance-optimization
   security
   limitations
   observability
   monitoring
   events-helpers
   benchmarks

.. toctree::
   :maxdepth: 2
   :caption: API Reference

   api-facade
   api-table-repository
   api-repository-relations
   api-query-builder
   api-repository
   api-connection
   api-pooling
   api-connection-config
   api-driver-capabilities

Source
------

- GitHub: https://github.com/infocyph/DBLayer
- Package: https://packagist.org/packages/infocyph/dblayer
