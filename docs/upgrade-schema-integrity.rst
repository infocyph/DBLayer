Schema Integrity Upgrade
========================

This guide covers the schema-integrity candidate following DBLayer 6.4.
The release version is not yet assigned. PHP 8.4 remains the package floor,
and the production dependency ranges are unchanged.

Review behavior changes before deployment
-----------------------------------------

- Structured table sources require plain qualified identifiers. Replace
  inline aliases such as ``table('items as i')`` with
  ``table('items')->as('i')``. Explicit developer-owned raw source APIs
  remain subject to raw SQL policy.
- SQLite row-lock requests now fail instead of silently omitting the lock.
  Use a suitable transaction mode on a dedicated connection. Native
  immediate/exclusive mode requires PHP 8.5 or newer; see :doc:`transactions`.
- Native writer initialization and pool reuse now enforce supported
  integrity controls. Existing data must satisfy the intended constraints.
  Do not rely on disabled foreign keys or native persistent PDO options in
  pooled endpoints. Use dedicated nonpooled connections for untracked
  session-local state; see :doc:`limitations`.
- Schema existence checks identify ordinary tables rather than views.
  Review code that previously treated a view as a table.
- Generated index and constraint names for newly compiled definitions
  include the physical prefix, and identifier bounds and collision checks
  are stricter. Use the actual stored names in migrations operating on
  deployed objects; there is no automatic rename.
- Bulk reset requires explicit authorization and an unprefixed dedicated
  connection, rejects active transactions and protects visible external
  dependencies. Use explicit migrations for narrower destructive changes.
- Atomic claims reject additional untrusted, disabled or otherwise
  ineligible native table configurations. Repair and validate the actual
  native constraints; do not switch to a weaker insert operation merely
  to bypass eligibility checks.

New supported capabilities
--------------------------

Structured CHECK predicates, native collation, bounded binary storage and
native schema inspection/comparison are additive. Existing
``binary(name)`` retains its unbounded mapping. Native catalogs report
observable attributes, not universal schema equivalence or a concurrent DDL
snapshot. Verify the required attributes, and use a length discriminator
for portable exact variable-length binary keys.

Interrupted nontransactional migrations retain durable markers and require
explicit recovery. Inspect schema and data before resolution; the optional
verification closure can perform the required native checks while the
runner holds its recovery ownership. Never blindly retry an interrupted
migration. See :doc:`schema-migrations`.

Before deploying
----------------

Exercise the actual native database versions, DDL/constraint behavior,
session configuration, cache and transaction semantics. Current SQLite
native ALTER features require a sufficiently recent SQLite library.
Library qualification does not certify external proxy topologies or
application-specific graph or migration policies.
