Schema and Migrations
=====================

DBLayer owns database schema and migration execution. It does not discover
files, render console output, or inspect framework packages at runtime.
Applications and frameworks supply an explicit, already-compiled list of
``Migration`` objects.

Schema Builder
--------------

Resolve the schema manager lazily from the selected connection:

.. code-block:: php

   use Infocyph\DBLayer\DB;
   use Infocyph\DBLayer\Schema\Blueprint;

   DB::schema('primary')->create('accounts', static function (Blueprint $table): void {
       $table->id();
       $table->uuid('public_id')->unique();
       $table->string('email')->unique();
       $table->boolean('active')->default(true);
       $table->json('profile')->nullable();
       $table->timestamp('created_at')->useCurrent();
   });

   DB::schema('primary')->table('accounts', static function (Blueprint $table): void {
       $table->string('display_name')->nullable();
       $table->index(['active', 'created_at']);
       $table->renameColumn('profile', 'metadata');
   });

The manager honors the connection's table prefix. Schema identifiers are
validated before compilation. Supported scalar defaults are quoted by the DDL
grammar. A database expression must be wrapped in
``Infocyph\DBLayer\Query\Expression`` so raw SQL is an explicit developer-owned
trust boundary:

.. code-block:: php

   use Infocyph\DBLayer\Query\Expression;

   $table->json('options')->default(Expression::make('JSON_ARRAY()'));

Schema Manager Operations
-------------------------

``DB::schema()`` creates a manager only when schema work is requested. The
schema and migration classes therefore stay outside the normal query path.
Every operation uses the selected connection and its configured table prefix.

.. list-table::
   :header-rows: 1

   * - Method
     - Contract
   * - ``connection()``
     - Return the resolved connection owned by this manager.
   * - ``create(table, definition)``
     - Create a table from one explicit ``Blueprint`` callback.
   * - ``table(table, definition)``
     - Alter an existing table.
   * - ``hasTable(table)`` / ``hasColumn(table, column)``
     - Inspect the selected database/schema.
   * - ``rename(from, to)``
     - Rename one table.
   * - ``drop(table)`` / ``dropIfExists(table)``
     - Drop one table.
   * - ``tables()``
     - Return the physical user-table names visible to the selected connection.
   * - ``toSql(table, creating, definition)``
     - Compile a non-empty statement list without executing it.
   * - ``supportsTransactionalDdl()``
     - Report DBLayer's transaction policy for the selected driver.
   * - ``dropAllTables(authorized)``
     - Drop all user tables only when passed explicit ``true``.

``dropAllTables()`` is a low-level destructive primitive for a dedicated,
unprefixed connection. It rejects prefixed connections rather than inferring
ownership from names. SQLite targets main tables, not temporary or attached
tables; PostgreSQL targets the current schema; MySQL/MariaDB target the
configured database; SQL Server targets visible user tables in its database.
Bulk reset rejects an active native or managed transaction. For SQLite and
MySQL-family connections, it captures and restores the original foreign key
check setting on the original physical writer, including on preparation or
drop failure. A changed writer or unverified session state fails explicitly. Reset
statements use the original writer and never enter a custom native retry
policy; pre-execution observer replacement is rejected before the DDL.
Confirm the environment and operator authorization before using it. PostgreSQL drops the selected tables in one native RESTRICT statement,
allowing dependencies within the group while rejecting dependent objects
outside it. MySQL/MariaDB reject visible incoming foreign keys from outside the target
set. SQL Server prepares only foreign keys owned by selected tables, and
rejects visible incoming foreign keys from outside that set. These checks
require sufficient catalog privileges and exclusion of concurrent DDL;
use explicit migrations for shared schemas and databases.
Schema operations conservatively invalidate affected query-cache tags even
when execution fails after an attempted statement; earlier DDL may have
persisted. Managed transaction invalidation still follows commit ownership.
Compilation errors before execution do not trigger this cleanup.

Identifier Storage and Generation
---------------------------------

``uuid()``, ``ulid()``, ``foreignUuid()``, and ``foreignUlid()`` declare
storage only; DBLayer does not generate identifiers and does not require an ID
library. For portable application-side generation, install a suitable package.
The Infocyph stack can use ``infocyph/uid``:

.. code-block:: bash

   composer require infocyph/uid

.. code-block:: php

   use Infocyph\UID\Id;

   $uuid = Id::uuid(); // UUIDv7 by default
   $ulid = Id::ulid();

   DB::table('accounts')->insert([
       'public_id' => $uuid,
       'external_id' => $ulid,
   ]);

Application generation is the portable default: it provides the ID before the
insert and keeps one UUID/ULID policy across MySQL, PostgreSQL, and SQLite.
Always retain a database unique or primary-key constraint.

Database defaults remain an explicit driver/version decision through
``Expression``:

.. code-block:: php

   // PostgreSQL 18+: native time-ordered UUIDv7.
   $table->uuid('id')
       ->default(Expression::make('uuidv7()'))
       ->primary();

   // PostgreSQL: native random UUIDv4.
   $table->uuid('id')
       ->default(Expression::make('gen_random_uuid()'))
       ->primary();

   // MySQL 8.0.13+: UUID() returns a string UUID; parentheses are required
   // for a non-literal default expression.
   $table->uuid('id')
       ->default(Expression::make('(UUID())'))
       ->primary();

MySQL's built-in ``UUID()`` is UUIDv1 and has replication/security trade-offs.
SQLite exposes random bytes but no portable native UUID or ULID generator.
ULID generation should therefore remain application-side unless the deployment
installs and owns a database extension or function. Raw default expressions are
trusted migration code and must never contain request data.

References:

- PostgreSQL UUID functions:
  https://www.postgresql.org/docs/current/functions-uuid.html
- MySQL UUID and conversion functions:
  https://dev.mysql.com/doc/refman/8.4/en/miscellaneous-functions.html
- MySQL expression defaults:
  https://dev.mysql.com/doc/refman/8.0/en/data-type-defaults.html
- SQLite core functions:
  https://www.sqlite.org/lang_corefunc.html

Column Type Matrix
------------------

.. list-table::
   :header-rows: 1

   * - Blueprint type
     - MySQL/MariaDB
     - PostgreSQL
     - SQLite
   * - ``tinyIncrements`` / ``smallIncrements`` / ``mediumIncrements`` /
       ``increments`` / ``bigIncrements`` / ``id``
     - native unsigned integer auto increment
     - smallserial/serial/bigserial
     - integer primary key autoincrement
   * - ``char(length)`` / ``string(length)``
     - char/varchar
     - char/varchar
     - text
   * - ``tinyText`` / ``text`` / ``mediumText`` / ``longText``
     - native text sizes
     - text
     - text
   * - ``tinyInteger`` / ``smallInteger`` / ``mediumInteger`` / ``integer`` /
       ``bigInteger``
     - native integer types
     - smallint/integer/bigint equivalents
     - integer affinity
   * - ``unsignedTinyInteger`` / ``unsignedSmallInteger`` /
       ``unsignedMediumInteger`` / ``unsignedInteger`` / ``unsignedBigInteger``
     - native unsigned integer types
     - signed equivalents
     - integer affinity
   * - ``boolean``
     - tinyint(1)
     - boolean
     - boolean affinity
   * - ``decimal(precision, scale)``
     - decimal
     - decimal
     - decimal affinity
   * - ``float`` / ``double``
     - float/double
     - float/double precision
     - real
   * - ``date``
     - date
     - date
     - date affinity
   * - ``dateTime`` / ``timestamp`` / ``time``
     - native types with optional fractional precision
     - without-time-zone native types
     - text
   * - ``dateTimeTz`` / ``timestampTz`` / ``timeTz``
     - native types without retained timezone semantics
     - with-time-zone native types
     - text
   * - ``timestamps`` / ``timestampsTz`` / ``softDeletes`` / ``softDeletesTz``
     - convenience columns using the types above
     - convenience columns using the types above
     - convenience columns using the types above
   * - ``year``
     - year
     - smallint
     - integer
   * - ``json`` / ``jsonb``
     - json
     - json/jsonb
     - text
   * - ``binary``
     - blob
     - bytea
     - blob
   * - ``uuid`` / ``ulid``
     - char(36)/char(26)
     - uuid/char(26)
     - text
   * - ``ipAddress`` / ``macAddress``
     - varchar(45)/varchar(17)
     - inet/macaddr
     - text
   * - ``enum``
     - native enum
     - varchar with check constraint
     - text with check constraint
   * - ``set``
     - native set
     - explicit unsupported error
     - explicit unsupported error
   * - ``geometry``
     - native spatial subtype/SRID
     - PostGIS geometry subtype/SRID
     - explicit unsupported error
   * - ``geography``
     - explicit unsupported error
     - PostGIS geography subtype/SRID
     - explicit unsupported error
   * - ``vector(dimensions)``
     - explicit unsupported error
     - pgvector type
     - explicit unsupported error

Modifiers are ``nullable()``, ``default()``, ``unsigned()``,
``autoIncrement()``, ``primary()``, ``unique()``, ``index()``, and
``useCurrent()``. ``useCurrentOnUpdate()`` is MySQL-only. ``storedAs()`` creates
a stored generated column on all three drivers; ``virtualAs()`` is supported by
MySQL and SQLite. Generated expressions accept ``Expression`` or a
developer-owned SQL string and must never contain request data.

``unsigned`` changes SQL only on MySQL/MariaDB because the other engines do not
implement that modifier. The explicit unsigned helper methods intentionally
compile to each other driver's normal integer affinity/type.

``foreignId()`` declares an unsigned big integer, while ``foreignUuid()`` and
``foreignUlid()`` use the corresponding UUID/ULID storage type. These helpers
create columns only; call ``foreign()`` to define the actual referential
constraint.

``geometry``, ``geography``, and ``vector`` compile the native type but do not
install database extensions. PostgreSQL deployments must provision PostGIS or
pgvector before migrations using those types run.

Definition Validation
---------------------

Schema definitions are validated before execution:

- names must be dot-separated SQL identifiers composed of letters, digits, and
  underscores, with each segment starting with a letter or underscore
- ``char``/``string`` lengths and vector dimensions must be positive
- decimal precision must be positive and scale must be between zero and
  precision
- temporal precision must be from ``0`` through ``6``
- enum/set choices must be non-empty, unique, non-empty strings
- spatial subtype names are identifier-like and SRIDs cannot be negative
- auto increment is restricted to integer column types
- ``useCurrent()``/``useCurrentOnUpdate()`` are restricted to date-time and
  timestamp columns

``default()`` accepts ``null``, booleans, integers, finite floats, strings, or
an explicit ``Expression``. ``primary()`` makes a column non-nullable.
``useCurrent()`` replaces an explicit default. Generated-column modifiers
replace defaults and current-time modifiers because the database owns their
value.

Indexes and Foreign Keys
------------------------

Column modifiers create single-column indexes. Blueprint-level methods support
single or composite constraints:

.. code-block:: php

   $table->primary(['tenant_id', 'id'], 'accounts_primary');
   $table->index(['state', 'created_at'], 'accounts_state_created_index');
   $table->unique(['tenant_id', 'email'], 'accounts_tenant_email_unique');

   $table->foreign('tenant_id', 'accounts_tenant_foreign')
       ->references('id')
       ->on('tenants')
       ->onUpdate('CASCADE')
       ->onDelete('RESTRICT');

   $table->foreign(['tenant_id', 'owner_id'])
       ->references(['tenant_id', 'id'])
       ->on('users');

Supported foreign-key actions are ``CASCADE``, ``NO ACTION``, ``RESTRICT``,
``SET DEFAULT``, and ``SET NULL``. DBLayer validates the action but the selected
database remains responsible for accepting it for the concrete schema.

Alter-table commands are ``dropColumn()``, ``renameColumn()``, ``dropIndex()``,
``dropUnique()``, ``renameIndex()``, ``dropPrimary()``, and ``dropForeign()``.
SQLite and PostgreSQL verify index ownership on the selected table before
removing an index. PostgreSQL also verifies ownership before renaming one.
Convenience methods are ``rememberToken()``, ``dropRememberToken()``,
``dropTimestamps()``, and ``dropSoftDeletes()``.

Unnamed index and foreign-key names are deterministic. Newly generated names
include the physical table prefix, when configured. Existing database objects
are not renamed: migrations dropping or renaming previously installed indexes
or constraints must continue to use their actual stored names. Explicit names
and unprefixed generated names retain their existing behavior. When names
collide within one blueprint, specify distinct explicit names. Cross-table
and existing-object conflicts are still resolved by the database catalog.
Qualified table names and names already starting with the configured prefix
are treated as physical names; use distinct logical leaf names where this
legacy convention would otherwise be ambiguous. Use explicit stored names
for custom constraint names rather than inferring them.
Name a constraint
explicitly when a later migration must drop or rename it, especially across
database engines.

Named CHECK Constraints
-----------------------

Use structured predicates for named constraints, for example:

.. code-block:: php

   use Infocyph\DBLayer\Schema\CheckPredicate;

   $table->check('quantity_valid', CheckPredicate::allOf(
       CheckPredicate::compare('quantity', '>=', 0),
       CheckPredicate::negate(CheckPredicate::in('quantity', [99, 100])),
   ));

Predicates support scalar comparisons, column comparisons, membership,
null tests, and logical composition via ``allOf()``, ``anyOf()`` and
``negate()``. Membership uses a nonempty list of scalar values. SQL UNKNOWN
is not converted to FALSE: use an explicit null test or NOT NULL column
if NULL must be rejected. Backslashes and NUL bytes in string literals
are currently rejected rather than compiled using mode-dependent escaping.

For MySQL, MariaDB, PostgreSQL, SQLite and SQL Server, use ``check()`` in an alter
blueprint to add a named constraint and ``dropCheck(name)`` to remove it.
SQLite requires the current native ALTER CHECK support (introduced in 3.53.0).
No compatibility rebuild is attempted for older SQLite libraries. The PHP PDO
SQLite library must itself support the native syntax.
CHECK compilation does not itself verify server version or per-constraint
enforcement. DBLayer initializes and verifies supported native session
integrity controls; inspect them with ``inspectSessionIntegrity()`` and inspect
individual CHECK constraints with ``inspectChecks(table)``. Use native
enforcing versions and sufficient catalog privileges. See :doc:`limitations`
for the boundaries of these checks.

Native Nullability Alteration
-----------------------------

PostgreSQL and current SQLite support standalone ``setNotNull(column)`` and
``dropNotNull(column)`` in an alter blueprint. The database validates existing
rows when adding NOT NULL. SQLite requires native ALTER COLUMN support
introduced in 3.53.0. These commands do not change the column type, default,
or other attributes. MySQL, MariaDB and SQL Server require a complete column
definition for this operation; use the existing column change API instead.

Explicit Column Collation
-------------------------

Character columns accept ``collation(name)`` to select a native database
collation. PostgreSQL accepts schema-qualified names; other engines use a
single native identifier. Existing default collation behavior is unchanged.

.. code-block:: php

   $table->string('label', 100)->collation('utf8mb4_bin');

The collation must exist on the target server and be compatible with the
column type and encoding. A binary-named or case-sensitive collation is not
a portable guarantee of byte-exact equality, especially for trailing spaces.
Use the appropriate native type and comparison semantics. SQLite cannot
change an existing column's collation through a general column alteration.

Bounded Binary Storage
----------------------

``binary(name)`` retains its existing unbounded mapping. Specify a length
from 1 to 8000 bytes with ``binary(name, length)`` for bounded storage.
MySQL, MariaDB and SQL Server use VARBINARY; PostgreSQL uses BYTEA with an
octet-length check; SQLite uses BLOB with a storage-class and length check.

.. code-block:: php

   $table->binary('key_bytes', 32);

The length is a storage bound, not a guarantee of indexability at that
size, strict write rejection under every session setting, or portable
byte-exact comparison. Bind actual binary values rather than relying on
implicit text conversions. Existing resource bindings use native PDO LOB
parameters (with SQL Server binary encoding where available). Use a fresh,
rewound stream for each independent operation and close it afterwards.
Resource bindings are not ordinary text bindings; native enforcement and
exact equality are qualified separately. PostgreSQL and SQLite bounded-column
changes require explicit constraint migration; no implicit rebuild or
constraint replacement is performed.

Length-qualified binary keys
~~~~~~~~~~~~~~~~~~~~~~~~~~~~

SQL Server's ordinary VARBINARY unique index treats trailing zero bytes as
padding for equality (observed in hosted QA). For a portable variable-length
binary key, use a non-null byte length discriminator, a native CHECK that
verifies it, and a composite unique index:

.. code-block:: php

   $table->binary('key_bytes', 32);
   $table->integer('key_length');
   $table->check('key_length_valid',
       CheckPredicate::byteLengthEquals('key_bytes', 'key_length'));
   $table->unique(['key_length', 'key_bytes']);

Supply the actual byte length and a binary stream on every write and use both
columns for equality lookups and foreign keys. This CHECK is intended for
binary data (SQLite length() counts bytes on BLOBs, not on text). Both columns
must be NOT NULL for this key contract. Native runtime qualification covers
stored bytes, oversized length-qualified
writes, unique keys and composite foreign keys on all five supported engines.
This does not change the database's ordinary binary equality rules.

Native Column Inspection
------------------------

``SchemaManager::inspectColumns(table)`` returns ordered native column
descriptors for an ordinary table, including the actual namespace, table
and column name, native ordinal, native type, declared NOT NULL flag and
native default representation. It also exposes native collation name,
identity/auto-increment flag, generated-column flag and native generation
expression when available. A null metadata attribute is not proof that a
feature is absent. SQLite reads explicit column COLLATE declarations from
stored DDL (implicit default collations remain null); expression and index
collations do not count as column declarations. Generated columns identified
by table_xinfo expose the stored inner AS expression, with outer whitespace
trimmed; no expression equivalence is inferred. SQLite nativeIdentity
identifies rowid-alias INTEGER primary keys using native table and index
metadata, not a keyword guess. Both ordinary rowid aliases and AUTOINCREMENT
aliases are identity columns. The separate ``sqliteAutoincrement`` flag
identifies explicit AUTOINCREMENT allocation on the native identity column;
it is false for other SQLite columns and null on other engines. This flag
does not report the current sqlite_sequence value or guarantee gapless IDs. PostgreSQL serial sequence defaults
are distinct from native identity columns. Character maximum length,
character octet length, numeric precision and scale are native catalog
attributes when exposed by the server. Null means unavailable or not
applicable; SQLite's declared type text is not a length or precision
constraint. It uses the writer and is independent of
the caller's fetch mode. Missing or invisible tables fail explicitly.

SQLite resolves unqualified names in native order (temp, main, then
attached databases in attachment order). Qualify names for exact identity.
A shadowing view is not an ordinary table. PostgreSQL and SQL Server
resolve the native table identity; MySQL/MariaDB use the current database
when no namespace is supplied. Existence helpers exclude views. MySQL-family
temporary tables remain outside information_schema inspection. The declared nullability flag does not infer implicit primary-key
semantics, and the default representation is not normalized across engines.
The initial column inspection API is not a full schema comparison or
constraint-enforcement certificate.

Native Table Snapshots
----------------------

``SchemaManager::snapshot()`` captures visible base tables in the current
schema or catalog. SQLite enumerates ``main``. PostgreSQL and the MySQL family
enumerate their current namespaces. SQL Server enumerates visible user
schemas in the selected database. Pass table names to inspect a smaller
scope or to choose explicit namespaces. Logical names apply the connection
prefix, and qualified names select physical tables.

Each table is keyed by its qualified physical name. The descriptor contains
columns, the logical primary key, physical index semantics, foreign keys and
CHECK definitions. Table keys are sorted and members retain their native
order, so repeated captures in the same schema and session can be serialized
and compared as ordinary PHP arrays.

.. code-block:: php

   $snapshot = $schema->snapshot(['orders', 'order_items']);
   $json = json_encode($snapshot, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);

The capture uses catalog reads on one writer. Keep DDL and session settings
quiescent during capture. Unknown attributes remain null. Use the explicit
semantic comparison methods when native behavior matters, and use
``toSql()`` to compile an explicitly supplied change for review.

Native Index Member Inspection
------------------------------

``SchemaManager::inspectIndexColumns(table)`` returns native physical index
members, ordered by index and native member ordinal, with uniqueness,
primary, included-member, partial-index, usable-state and prefix-length
attributes. An expression member may have no column name. Usable state is
unknown when this catalog reader cannot establish it.

SQLite rowid primary keys without a separate index are not index members.
Use ``inspectPrimaryKeyColumns(table)`` for the ordered logical primary
key, including SQLite rowid aliases; an empty list denotes no visible primary
key. Index direction and collation are available through the separate
semantic inspection API below; expression and predicate text are not
returned by this structural reader. The table identity
is resolved first on the writer; the reads are not a transactional catalog
snapshot, so prevent concurrent DDL when relying on inspection results.
This API is not a uniqueness or readiness certificate.

Native Foreign Key Inspection
-----------------------------

``SchemaManager::inspectForeignKeyColumns(table)`` returns ordered foreign
key members with a catalog grouping ID, name where available, referenced
namespace/table/column, referential actions, and observable enabled and
validated state. SQLite's pragma does not expose constraint names directly.
Explicit inline and table-level names are correlated from stored DDL using
ordered local and target column identity, never pragma declaration order.
Ambiguous or unnamed groups retain a null name. Implicit
primary-key target columns are resolved in the same namespace when the
native primary key has matching arity; unresolved targets remain null.
PostgreSQL validation and SQL Server enabled/trusted metadata do not
establish effective session enforcement. Unknown state remains null.
Do not use a catalog grouping ID as a stable cross-migration identifier.

Native CHECK Inspection
-----------------------

``SchemaManager::inspectChecks(table)`` returns native CHECK definitions
and observable enabled/validated attributes. MySQL, MariaDB, PostgreSQL
and SQL Server expose catalog rows; SQLite reads the resolved physical
writer's sqlite_schema.sql and extracts CHECK declarations using a
SQLite-specific lexical scanner. SQLite expressions preserve the native
inner expression text (outer whitespace trimmed). The name is null for
an unnamed declaration; duplicate explicit names remain distinct rows.
Names are syntactic declarations, not inferred SQLite diagnostic names.
Unsupported or unreadable table definitions fail explicitly. Expression
text is not a portable canonical form. SQLite per-constraint flags are
null; inspectSessionIntegrity() exposes the separate session switch.

Session Integrity Inspection
----------------------------

``SchemaManager::inspectSessionIntegrity()`` reads native writer session
controls without changing them. It reports foreign key, CHECK and unique
check switches where available, plus PostgreSQL's origin-trigger mode.
Null means this control is not available through the session reader;
SQL Server enforcement is represented in the individual constraint
catalog instead. These switches are not a guarantee that a particular
constraint exists, is enabled, is trusted, or has validated existing rows.
Read and use this state on the same leased connection without intervening
session changes.

New and reconnected SQLite PDO handles now enable and verify foreign key
and CHECK enforcement before use. This is a correctness-sensitive change:
applications that relied on SQLite's historically disabled foreign keys
must repair orphaned data and explicitly manage any intentional temporary
enforcement changes. Existing data is not retroactively validated.
The pool restores these invariants on already-open SQLite handles before
reuse; a failed restoration discards the wrapper through the existing pool
sanitation failure path. This does not repair invalid rows written while
checks were deliberately disabled.

Column Drift Diagnostics
------------------------

``SchemaManager::compareColumns(table, expected)`` compares an explicit
subset of native column descriptor attributes, returning deterministic
differences with column, attribute, reason, expected and actual values.

.. code-block:: php

   $differences = $schema->compareColumns('items', [
       'label' => ['declaredNotNull' => true, 'characterMaximumLength' => 32],
   ]);

Reasons are missing, unknown and mismatch. Null catalog attributes cannot
prove the requested value; unknown is a difference, not a match. Invalid
expectation names or types and absent table metadata throw. Native type
and expression expectations use exact catalog representations, not SQL
semantic equivalence. Extra columns and unrequested attributes are not
checked. An empty result means only the requested attributes matched.

``comparePrimaryKeyColumns(table, expected)`` compares the complete ordered
logical primary key, including SQLite rowid aliases. An empty expected list
requests no visible primary key. Column order matters; this does not certify
physical index usability or effective enforcement.

``compareIndexColumns(table, index, expected, unique, requireUsable)`` checks
a named simple index's ordered key columns and uniqueness, rejects included
members, partial indexes and prefix lengths, and optionally requires known
usable state. Missing indexes and unknown requested usability are differences.
Index direction, collation, expression semantics, uniqueness NULL behavior
and effective write enforcement are not certified by this comparison.

Foreign Key Drift Diagnostics
-----------------------------

``compareForeignKeyColumns(table, expected)`` selects a single native
foreign key by its ordered local columns. Expectations specify columns,
referencedColumns, referencedNamespace, referencedTable, onUpdate and
onDelete; optionally name, enabled and validated. Referential actions
use native uppercase catalog values. Ambiguous matching groups throw unless an explicitly expected native name
uniquely identifies one group; an unknown or ambiguous name cannot establish
identity.
Missing groups, different targets or actions and unknown requested
constraint states produce differences. SQLite can match ordered pairs
without exposing constraint names. An unknown implicit target column
does not match a named target expectation. No session enforcement or
deferrability equivalence is inferred.

CHECK Drift Diagnostics
-----------------------

``compareCheck(table, name, expected)`` compares a named native CHECK
against an explicit expression string and optional enabled and validated
flags. A missing constraint or unknown requested flag is a difference.
The expression must match the server's catalog text exactly; it is never
executed and is not normalized into a cross-dialect semantic expression.
SQLite named declarations participate in exact-text comparison; ambiguous
names reject. Unnamed declarations can be inspected but cannot be selected
by name. Effective session state remains a separate observation.

.. _native-schema-semantic-verification:

Native Schema Semantic Verification
-----------------------------------

The additive semantic APIs are intended for explicit deployment preflight,
migration verification and administrative diagnostics. They do not replace
structural inspection or execute a migration. They use the selected writer
on all five native engines.

.. list-table::
   :header-rows: 1

   * - SchemaManager method
     - Contract
   * - ``inspectIndexSemantics(table)``
     - Ordered physical index members with additional native evidence.
   * - ``inspectPrimaryKeySemantics(table)``
     - Logical ordered columns, implicit SQLite rowid flag and physical members.
   * - ``compareIndexSemantics(table, index, expected, unique = false)``
     - Named simple index, nonempty ordered column list and uniqueness.
   * - ``comparePrimaryKeySemantics(table, expected)``
     - Nonempty ordered primary key, including SQLite rowid aliases.
   * - ``compareCheckSemantics(table, definition)``
     - Entire CHECK inventory derived from a CREATE Blueprint callback.

The index inspector retains index, ordinal, column, unique, primary,
included, partial, usable and prefixLength and adds:

- ``collation``, ``collationNamespace``, ``columnCollation``,
  ``columnCollationNamespace``, ``collationMatchesColumn``;
- ``descending``, ``nullsFirst``, ``origin``, ``method``;
- ``operatorClass``, ``operatorClassNamespace``, ``defaultOperatorClass``,
  ``operatorClassMatchesColumnType``;
- ``nullsNotDistinct``, ``visible``, ``ignoreDuplicateKey``, ``immediate``,
  ``exclusion``, ``storageEngine``, ``uniqueChecks``, ``columnNotNull``.

Null denotes unavailable or inapplicable evidence, not false. Primary
inspection returns ``columns``, ``implicitRowid`` and ``members``.
A proven SQLite INTEGER rowid alias has no physical members; an absent
primary key has empty columns and members and implicitRowid false.

Comparators return ``status`` and ``differences``. Each difference has
attribute, reason, expected and actual fields, plus ordinal (keys) or
name (CHECKs), which may be null.

- ``equivalent``: all required evidence for the supported comparison matched.
- ``mismatch``: a concrete difference; takes precedence over unsupported
  evidence when both are present.
- ``unsupported``: required semantics cannot be proven.

Invalid declarations and native execution failures may throw. Key inspection
and comparison throw on unreadable or malformed table/catalog metadata;
CHECK comparison reports a catalog SchemaException as unsupported when
resolving the table or CHECK definitions. Treat exceptions and every
non-equivalent result as a failed readiness check.

Example (after installing this declaration in a migration):

.. code-block:: php

   use Infocyph\DBLayer\DB;
   use Infocyph\DBLayer\Schema\Blueprint;
   use Infocyph\DBLayer\Schema\CheckPredicate;

   $definition = static function (Blueprint $table): void {
       $table->integer('id')->primary();
       $table->integer('quantity');
       $table->index('quantity', 'items_quantity_idx');
       $table->check('items_quantity_valid',
           CheckPredicate::compare('quantity', '>=', 0));
   };

   $schema = DB::schema();
   $results = [
       $schema->comparePrimaryKeySemantics('items', ['id']),
       $schema->compareIndexSemantics('items', 'items_quantity_idx', ['quantity']),
       $schema->compareCheckSemantics('items', $definition),
   ];

   foreach ($results as $result) {
       if ($result['status'] !== 'equivalent') {
           throw new \RuntimeException('Native schema verification failed.');
       }
   }

Key comparison scope
~~~~~~~~~~~~~~~~~~~~

Only simple ascending, full-column Blueprint keys are certified. Expression,
prefix, partial and included-member keys are outside this contract.
Collation is relative to the existing column declaration; other column
attributes must be verified separately.

- SQLite: physical B-tree origin, direction, collation, uniqueness and
  primary-key nullability or proven implicit rowid alias.
- MySQL/MariaDB: visible InnoDB B-tree indexes, inherited collation,
  direction, uniqueness and writer unique-check state where required.
- PostgreSQL: usable B-tree, inherited native collation identity, supported
  built-in default operator class and compatible input type, direction,
  NULL ordering/uniqueness and immediate uniqueness.
- SQL Server: usable rowstore, direction, inherited collation and uniqueness
  with duplicate-key ignoring disabled. Clustering alone is not a difference.

CHECK comparison scope
~~~~~~~~~~~~~~~~~~~~~~

Pass a complete CREATE declaration, not an ALTER callback or partial list
of checks. The existing compiler supplies expectations.

SQLite compares exact inner expression bytes apart from surrounding
whitespace, including anonymous multiplicity, bounded binary and enum checks.
Network engines compare restricted expression trees with known column
bindings, literal types and values, comparison and NULL predicates, boolean
grouping and selected native functions. Generated names can match unambiguous
compiler-generated expressions, including PostgreSQL bounded binary and
MariaDB JSON validity checks. Enforcement is checked; PostgreSQL validation
and SQL Server trust are additionally required. SQLite and MariaDB use
the writer session CHECK enforcement switch.

The parser does not strip casts, collations, charset conversions or
unfamiliar functions. PostgreSQL ANY/ARRAY and inserted casts, SQL Server
expanded membership and other native rewrites may be unsupported or
mismatches even when logically equivalent. This is not a SQL theorem prover.

Operational requirements
~~~~~~~~~~~~~~~~~~~~~~~~

Use an exclusively owned writer session and prevent concurrent DDL,
session changes and connection replacement. Multiple catalog reads are
not an atomic snapshot. Qualified names identify physical tables; only
unqualified logical names receive the configured prefix. MySQL/MariaDB
require exact catalog spelling and reject temporary shadows; SQL Server
requires effective object VIEW DEFINITION. Use complete metadata visibility.

Do not infer historical row integrity, arbitrary function or collation
implementation identity, foreign-key semantics or a complete schema proof.
Verify those separately. No catalog expression is executed, no automatic
repair or temporary DDL occurs, and ordinary query paths are unchanged.

DDL Support Matrix
------------------

.. list-table::
   :header-rows: 1

   * - Operation
     - MySQL/MariaDB
     - PostgreSQL
     - SQLite
   * - Create, rename, drop table
     - yes
     - yes
     - yes
   * - Add, rename, drop column
     - yes
     - yes
     - yes on SQLite versions supporting the native statement
   * - Change column type/modifiers
     - modify column
     - alter type/null/default
     - explicit unsupported error
   * - Standalone set/drop NOT NULL
     - use full column change
     - yes
     - yes (current SQLite)
   * - Named CHECK add/drop
     - yes
     - yes
     - yes (current SQLite)
   * - Create/drop normal and unique index
     - yes
     - yes
     - yes
   * - Rename index
     - yes
     - yes
     - explicit unsupported error
   * - Drop primary key
     - yes
     - yes
     - explicit unsupported error
   * - Primary key in create
     - yes
     - yes
     - yes
   * - Add primary key to existing table
     - yes
     - yes
     - explicit unsupported error
   * - Foreign key in create
     - yes
     - yes
     - yes
   * - Add foreign key on existing table
     - yes
     - yes
     - explicit unsupported error
   * - Drop named foreign key on existing table
     - yes
     - yes
     - yes (current SQLite)
   * - Transactional DDL
     - no guarantee
     - yes
     - yes

Current SQLite supports dropping named foreign keys using native DROP CONSTRAINT.
SchemaManager guards typed SQLite CHECK/FK drops using a unique matching
explicit constraint name across all kinds on the resolved writer inside a
managed transaction/savepoint. Wrong-kind, ambiguous and missing names are
rejected. PostgreSQL CHECK/FK/primary-key drops also require a unique native constraint
kind on the resolved table, holding an ACCESS EXCLUSIVE relation lock in a
managed transaction/savepoint until the transaction ends. PostgreSQL requires
READ COMMITTED (or its equivalent READ UNCOMMITTED) for fresh catalog
snapshots; higher isolation levels are rejected for these operations.
An omitted primary-key name retains the conventional table_pkey name;
a different actual name must be provided explicitly. A same-named CHECK
or other non-primary constraint cannot satisfy the primary-key proof.
SQL Server CHECK/FK/primary-key drops require READ COMMITTED isolation
and an ordinary disk-based table. They acquire a transaction-held exclusive
table lock with TABLOCKX and HOLDLOCK before verifying the native object
identity and constraint kind. Memory-optimized tables and other isolation
levels are rejected for these operations.
MySQL CHECK/FK/primary-key removal and MariaDB FK/primary-key removal
use native constraint-specific commands, not generic DROP CONSTRAINT.
These ALTER batches execute once on the original writer and verify the
selected database before each unqualified statement. They do not promise
transactional rollback: a native implicit commit or partial ALTER batch
requires inspection before another attempt. MySQL-family primary keys use
the native PRIMARY key identity, not a caller-supplied constraint name.

MariaDB typed CHECK removal requires a standalone ALTER on a permanent InnoDB
table and an idle writer. It uses a distinct nonpersistent same-backend
session, an explicit WRITE lock, and a unique native CHECK constraint proof.
Caller temporary tables, ambiguous names and mixed ALTER commands are
rejected. The private session is discarded instead of releasing caller locks.
SQL preview remains offline and does not certify a live target.

Session integrity is initialized before publishing SQLite, MySQL, MariaDB and
PostgreSQL handles and restored on pool release. MySQL-family foreign key
and unique checks (plus MariaDB CHECK controls) are enabled and verified;
PostgreSQL's origin trigger role is verified, and replica mode is reset to
origin when necessary. A failed restoration causes pool discard rather than
reuse. This does not repair existing invalid data, certify individual
constraints, or reset every arbitrary session setting.
Adding a foreign key to an existing table remains unsupported on SQLite only.
The other four built-in engines use native ALTER statements. Specify the
actual stored constraint name when dropping it.

DBLayer emits native statements and fails explicitly when its grammar cannot
represent an operation safely. It does not rebuild SQLite tables behind the
application’s back.

Migration Contract
------------------

.. code-block:: php

   use Infocyph\DBLayer\Migration\Migration;
   use Infocyph\DBLayer\Migration\MigrationContext;
   use Infocyph\DBLayer\Schema\Blueprint;
   use Infocyph\DBLayer\Schema\SchemaManager;

   final class CreateAccounts implements Migration
   {
       public function id(): string
       {
           return '20260729120000_create_accounts';
       }

       public function up(SchemaManager $schema, MigrationContext $context): void
       {
           $schema->create('accounts', static function (Blueprint $table): void {
               $table->id();
               $table->string('email')->unique();
           });
       }

       public function down(SchemaManager $schema, MigrationContext $context): void
       {
           $schema->dropIfExists('accounts');
       }
   }

Identifiers are sorted lexically and must be globally unique across application
and package sources. Foundation should compile package manifests and application
paths during its cache/optimize phase, instantiate those classes in console
startup, and pass the resulting iterable to ``MigrationRunner``. DBLayer never
scans those paths.

A migration that should be controlled by a feature decision may implement
``ConditionalMigration``. Its ``shouldRun()`` method is evaluated by both
``run()`` and ``pretend()``; returning ``false`` leaves the migration pending.
The decision must be deterministic for the deployment configuration; changing
it after a migration has run does not remove the applied ledger entry.

.. code-block:: php

   use Infocyph\DBLayer\Migration\ConditionalMigration;
   use Infocyph\DBLayer\Migration\MigrationContext;
   use Infocyph\DBLayer\Schema\Blueprint;
   use Infocyph\DBLayer\Schema\SchemaManager;

   final class AddSearchIndex implements ConditionalMigration
   {
       public function __construct(private readonly bool $searchEnabled)
       {
       }

       public function id(): string
       {
           return '20260730090000_add_accounts_search_index';
       }

       public function shouldRun(): bool
       {
           return $this->searchEnabled;
       }

       public function up(SchemaManager $schema, MigrationContext $context): void
       {
           $schema->table('accounts', static function (Blueprint $table): void {
               $table->index('display_name', 'accounts_display_name_index');
           });
       }

       public function down(SchemaManager $schema, MigrationContext $context): void
       {
           $schema->table('accounts', static function (Blueprint $table): void {
               $table->dropIndex('accounts_display_name_index');
           });
       }
   }

Runner Lifecycle
----------------

.. code-block:: php

   use Infocyph\CacheLayer\Cache\Lock\RedisLockProvider;
   use Infocyph\DBLayer\DB;
   use Infocyph\DBLayer\Migration\MigrationRunner;

   $runner = new MigrationRunner(
       connection: DB::connection('primary'),
       migrations: $compiledMigrations,
       locks: $redisLockProvider,
       table: 'migrations',
       lockWaitSeconds: 10.0,
       leaseSeconds: 300.0,
   );

   $applied = $runner->run();
   $stepped = $runner->run(step: true);
   $targeted = $runner->run(target: 'add_accounts_search_index');
   $status = $runner->status();
   $sql = $runner->pretend();
   $rolledBack = $runner->rollback(batches: 1);
   $exactBatch = $runner->rollbackBatch(batch: 3);
   $refreshed = $runner->refresh(authorized: true);

``run`` creates the ledger and applies pending migrations as one new batch.
With ``step: true``, every pending migration receives its own batch.
``rollback`` reverts the newest batch count. ``reset`` reverts all registered
migrations. ``rollbackBatch`` targets one exact positive batch. ``refresh``
rolls back and reruns the manifest. ``fresh`` drops every user table and reruns
the manifest. ``reset``, ``refresh``, and ``fresh`` require an explicit ``true``
value or an authorization callback. A framework must add its own production
environment confirmation before passing that approval.

The runner reads each manifest ID once, trims surrounding whitespace, and sorts
the normalized IDs lexically within its dependency traversal. Empty or
duplicate IDs fail before execution.
New ledger rows store the normalized ID. Legacy rows with surrounding whitespace
match by their normalized ID and keep their stored key through rollback and
recovery. Ledgers with ambiguous normalized IDs require operator review.

``status()`` returns ``id``, ``applied``, and nullable ``batch`` for every
registered migration. ``pretend()`` returns statements and bindings grouped by
pending migration ID without executing the statements. During a preview,
``$context->pretending`` is ``true`` so data migrations can avoid non-database
side effects while still declaring their SQL.

Rollback requires every selected applied migration to remain present in the
explicit manifest. This prevents DBLayer from guessing how to reverse unknown
ledger entries.

Dependencies and Operation Contracts
------------------------------------

Supply an optional ``options`` map keyed by the same migration IDs used for
checksums. The runner validates unknown prerequisites and dependency cycles
when loading the manifest.

.. code-block:: php

   $runner = new MigrationRunner(
       connection: $connection,
       migrations: $compiledMigrations,
       checksums: $deploymentDigests,
       options: [
           'add_accounts_search_index' => [
               'dependsOn' => ['create_accounts'],
               'apply' => [
                   'verify' => static fn(SchemaManager $schema): bool =>
                       $schema->compareIndexColumns(
                           'accounts', 'accounts_display_name_index', ['display_name'], requireUsable: true,
                       ) === [],
               ],
               'rollback' => ['destructive' => true],
           ],
           'archive_expired_accounts' => ['irreversible' => true],
       ],
   );

``run(target: $id)`` selects the target and its transitive prerequisites.
Conditions are evaluated in execution order. A skipped prerequisite blocks
its dependents. A blocked explicit target raises an error, and any earlier
successful prerequisites retain their ledger entries. An ordinary run
continues with independent migrations. Preview invokes the same conditions
against the current database.

Rollback orders selected dependents before their prerequisites. A selection
fails before any rollback callback if it contains an irreversible migration
or would leave an applied dependent without its prerequisite. Use
``run(step: true, target: $id)`` when you need independent batches for a
target and its prerequisites.

Declare ``destructive: true`` under ``apply`` or ``rollback`` when that
direction can discard application data or schema. The corresponding runner
call requires explicit authorization. A callback receives ``apply:<id>`` or
``rollback:<id>`` for each declared destructive operation, in addition to
any authorization needed for the enclosing reset, refresh, or fresh call.
The declarations describe trusted application callbacks, whose SQL and PHP
behavior the runner cannot infer.

An optional ``verify`` closure runs after the migration callback and before
its ledger transition finalizes. It receives the original writer's schema
manager. Return ``true`` after verifying the intended final state with
read-only checks. If it fails, a transactional operation rolls back and
a nontransactional operation retains its recovery marker.

Migration Checksums
-------------------

Pass the deployment manifest's ``checksums`` map to ``MigrationRunner``.
Values are lowercase hexadecimal SHA3-256 digests supplied by the caller.
DBLayer records the configured digest with the migration or its interruption
marker and checks it before running, previewing, rolling back, or resolving
an existing marked migration. A different or omitted recorded digest blocks
the operation before a migration callback runs.

When a manifest or ledger supplies a digest, ``status()`` includes
``checksumState`` as ``pending``, ``unverified``, ``verified``, or ``mismatch``.
An applied legacy row that has no historical digest is unverified. To adopt
it, supply the digest in the manifest and use
``adoptChecksum($id, $verify, authorized: true)`` after operator approval.
The verifier receives the schema manager and must return true after checking
the migration's effects. Adoption adds the nullable ledger column if needed
and records the first digest under the original writer and row identity.
Once recorded, the digest remains fixed. Unverified interruption markers
require ordinary direction-specific recovery before an applied row can be adopted.

Adopting an Existing Schema
---------------------------

Use snapshot baseline adoption when a pre-existing installation has an
empty or missing ledger. Save an expected ``SchemaManager::snapshot()``
from a known-good deployment, with the exact logical table names and native
namespace expected at the destination. Independently verify any data and
database objects that the table snapshot does not cover. Use a shared
deployment lock or otherwise serialize schema changes and baseline adoption
for the target database.

.. code-block:: php

   $runner->adoptBaseline(
       migrations: ['create_accounts', 'add_accounts_search_index'],
       tables: ['accounts'],
       snapshot: $deploymentSnapshot,
       authorized: true,
   );

List the complete set of migrations already represented in the database,
including their prerequisites. DBLayer requires an exact match of the
selected tables' snapshot and records the baseline in one transaction.
MySQL and MariaDB require an InnoDB ledger for this operation. Baseline
adoption records any supplied checksums without invoking migration callbacks.
``status()`` includes ``baseline: true`` on these rows. A rollback that
includes a baseline row is refused before any migration callback. An
explicitly authorized ``fresh()`` still drops all user tables and builds
the schema from the migration manifest.

Locking and Long Operations
---------------------------

Pass any CacheLayer ``LockProviderInterface`` implementation: file, PDO,
Redis/Valkey, or Memcached. The runner uses CacheLayer's acquire/refresh/release
lease directly and releases it in ``finally``. No second locking abstraction is
introduced.

For long data migrations, work in bounded chunks and call
``$context->checkpoint()`` between chunks. A failed refresh stops execution
before the next chunk. Set the lease longer than the maximum time between
checkpoints. Do not use a process-local file lock when deployment nodes do not
share the same filesystem.

Checkpointed DML
----------------

For bounded, resumable backfills, configure the direction with
``transactional: false`` and call ``runChunks`` once from that migration
callback.

.. code-block:: php

   $context->runChunks($savedCursor, 20, $backfillNextBatch, $saveCursor);

Read the saved integer cursor from the migration writer before calling
``runChunks``. The advance closure runs one limited keyset batch and returns
a strictly greater cursor, or ``null`` when no work remains. The save
closure persists the new cursor on the same connection and in the same
transaction as the batch's DML. Use transactional tables and keep statements
within that writer and transaction. Use read-only work when returning
``null`` and budget a final call to check for exhaustion. Preview skips
the chunk closures.

The limit bounds transaction attempts per invocation. A failure or an
exhausted budget leaves an interruption marker, with previously committed
chunks intact. Verify the saved cursor and its corresponding data before
resolving the marker as incomplete and running again. The migration
callback must safely resume from that cursor, including any work outside
``runChunks``.

Atomicity and Failure Recovery
------------------------------

PostgreSQL, SQLite, and SQL Server use a transaction per migration and
ledger write by default. MySQL and MariaDB default to nontransactional
operations because DDL may implicitly commit. Set ``transactional: false``
separately for ``apply`` and ``rollback`` when using commands that require
autocommit, such as PostgreSQL ``CREATE INDEX CONCURRENTLY`` and
``DROP INDEX CONCURRENTLY``. Issue the supported native DDL from the
migration callback with ``$context->executeDdl($sql, $tables)``. Supply a
trusted statement and the affected logical tables for cache invalidation.
DBLayer pins execution to the migration writer and treats failed execution
as uncertain. For a concurrent PostgreSQL index, verify the catalog entry
is valid and ready before finalizing.
Explicitly requesting transactional DDL on MySQL or MariaDB fails
before migration callbacks. A nontransactional apply writes
a durable ledger marker (negative intended batch) before invoking up(), and
changes it to a positive applied batch only after success. An interrupted
marker blocks ordinary status, run, preview and rollback; inspect it with
``MigrationRunner::interrupted()``. The applied_at field on the marker is
its start time. Never treat it as an applied migration. Recovery requires
operator verification of actual schema and data; automatic replay is unsafe.
After independently verifying that the migration completed, call
``resolveInterruptedApply(id, true, true)`` to record its original intended
batch. After restoring a safe pre-migration state, call
``resolveInterruptedApply(id, false, true)`` to clear the marker and permit
a subsequent normal run. The third argument is explicit authorization
(or an authorization callback). Resolution does not run migration callbacks
or infer application-specific schema correctness. To require an explicit
structural proof during recovery, supply a fourth argument, a read-only
closure accepting the runner's SchemaManager and returning true only when
the chosen final schema and data state is verified. The closure executes
under the runner's existing writer and lease ownership, before any ledger
transition; false or an exception retains the interruption marker. Both
ownership and the lease are rechecked before finalization.

.. code-block:: php

   $runner->resolveInterruptedApply(
       $migrationId,
       true,
       true,
       static fn(SchemaManager $schema): bool =>
           $schema->inspectPrimaryKeyColumns('items') === ['id'],
   );

Use the same fourth argument for rollback resolution. The example checks
only one structural attribute. Include all affected objects and data in
the deployment's proof. Recovery requires the verification closure on
drivers that default to transactional DDL and for operations with an
explicit contract. The three-argument operator-attestation API remains
available for legacy MySQL and MariaDB operations. Serialize deployment
schema changes while recovering a marker.

Nontransactional mutation requires an autocommit connection. MySQL and
MariaDB native session autocommit must be enabled, not merely outside an
active transaction. SQL Server also requires ``IMPLICIT_TRANSACTIONS OFF``.
DBLayer checks these settings before execution and finalization.
Nontransactional ``down()`` records a durable marker before execution.
The marker uses a separate negative range to distinguish rollback from apply
without changing the existing signed INTEGER ledger schema. The supported
batch range for new nontransactional markers is 1 through 1073741823.
``interrupted()`` exposes operation and intendedBatch (null for invalid
markers). After verifying a completed rollback, call
``resolveInterruptedRollback(id, true, true)`` to remove the marker; after
restoring the previously applied state call it with false as the second
argument to restore the original applied batch. Neither operation runs a
migration callback. Both accept the optional fourth verification closure.
Rollback markers preserve the original applied_at timestamp.

Never edit an already-deployed migration. Add a new migration for the repair.
Before destructive deployment:

1. Back up and verify restore.
2. Run ``pretend`` against the target driver/configuration.
3. Acquire a distributed lease shared by every deployment node.
4. Run forward migrations.
5. Verify ``status`` and application readiness.
6. Release the previous application version only after rollback compatibility
   is no longer required.

Seeding
-------

``SeedRunner`` executes explicit ``Seeder`` instances or callables in order. It
is transactional by default. A ``Seeder`` receives the resolved connection and
one ``SeedContext``. ``SeedContext::call()`` executes child seeders immediately,
preserves declared order, and keeps the complete tree inside the root
transaction:

.. code-block:: php

   use Infocyph\DBLayer\Connection\Connection;
   use Infocyph\DBLayer\Migration\Seeder;
   use Infocyph\DBLayer\Migration\SeedContext;

   final class DatabaseSeeder implements Seeder
   {
       public function run(Connection $connection, SeedContext $context): void
       {
           $context->call([
               new UserSeeder(),
               new PermissionSeeder(),
           ]);
       }
   }

Callables receive the same two arguments:

.. code-block:: php

   use Infocyph\DBLayer\Connection\Connection;
   use Infocyph\DBLayer\Migration\SeedContext;

   $count = (new SeedRunner(DB::connection('primary')))->run([
       static function (Connection $connection, SeedContext $context): void {
           $connection->table('roles')->insert(['name' => 'admin']);
           $context->call([new PermissionSeeder()]);
       },
   ]);

The returned count includes parent and child seeders. Pass
``transactional: false`` only when partial writes after failure are intentional.
Nested ``call()`` operations never open a second transaction and never defer
execution. ``SeedContext::connection()`` returns the same resolved connection
when a nested coordinator needs it. Invalid manifest entries fail before their
level begins. A captured context cannot execute further seeders after the
active seed execution finishes or fails, including during after-commit callbacks;
``call()`` then throws ``LogicException``.
DBLayer has no ORM, so model factories, mass-assignment bypasses, and model-event
muting remain application or ORM concerns. Production confirmation belongs to
the Console/Foundation command boundary rather than this execution library.

Migration session namespace ownership
-------------------------------------

A mutating migration run captures the physical writer and checks its native
session namespace at execution boundaries. For PostgreSQL this includes the
effective search path and configured search path; for MySQL and MariaDB it
includes the selected database, for SQL Server the database and default
schema, and for SQLite the ordered permanent database attachment names and
native file paths. Keep these stable throughout the operation. A detected change rejects
completion; transactional DDL can roll back where ownership is intact.
Nontransactional DDL requires inspection and explicit recovery.

This is not an atomic namespace lock. Do not change native namespace settings,
create shadowing temporary ledger tables, or manipulate native transaction
state inside migration callbacks or query observers. Use qualified identifiers
where appropriate. SQLite rejects temporary or nonordinary ledger targets
and requires explicitly qualified attached-database ledgers. Attachment
metadata cannot distinguish a detach and reattach that produces the same
native name and file path (including indistinguishable in-memory attachments).
These identity checks do not acquire a native metadata lock.
