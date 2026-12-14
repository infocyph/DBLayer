# DBLayer - High-Performance PHP Database Layer

[![Security & Standards](https://github.com/infocyph/DBLayer/actions/workflows/security-standards.yml/badge.svg)](https://github.com/infocyph/DBLayer/actions/workflows/security-standards.yml)
![Packagist Downloads](https://img.shields.io/packagist/dt/infocyph/DBLayer?color=green\&link=https%3A%2F%2Fpackagist.org%2Fpackages%2Finfocyph%2FDBLayer)
[![License: MIT](https://img.shields.io/badge/License-MIT-green.svg)](https://opensource.org/licenses/MIT)
![Packagist Version](https://img.shields.io/packagist/v/infocyph/DBLayer)
![Packagist PHP Version](https://img.shields.io/packagist/dependency-v/infocyph/DBLayer/php)
![GitHub Code Size](https://img.shields.io/github/languages/code-size/infocyph/DBLayer)
[![Documentation](https://img.shields.io/badge/Documentation-DBLayer-blue?logo=readthedocs&logoColor=white)](https://docs.infocyph.com/projects/DBLayer/)

A high-performance, secure database layer for PHP 8.4+. DBLayer combines a
QueryBuilder, reusable repository policies, explicit static table ergonomics,
multi-driver execution, and operational controls without requiring a full ORM.

## Features

### Core Features
- **Query Builder** - Fluent, Laravel-like API
- **Atomic persistence** - Single-row `insertIfAbsent()` and `insertIfAbsentAny()` on eligible schemas across five native engines, with proven conflict outcomes and transaction ownership
- **Repository Layer** - Reusable table policies, casts, hooks, tenancy, soft deletes, and optimistic locking
- **TableRepository** - Static repository and QueryBuilder ergonomics with explicit infrastructure access
- **Connection Manager** - Tokenized connection pooling, explicit worker warmup, native session integrity checks, and read replicas
- **Replica Strategies** - `random`, `round_robin`, `least_latency`, `weighted`
- **Multi-Driver** - MySQL, MariaDB, PostgreSQL, Microsoft SQL Server, SQLite
- **Security** - Multi-layer SQL injection protection
- **Transactions** - Nested transactions with savepoints, writer-owned locking reads, native SQLite transaction modes, commit-aware callbacks, and no automatic replay after COMMIT starts
- **Caching** - Opt-in CacheLayer 4 query results with scoped identities, tags, and commit-safe invalidation
- **Profiling** - Performance monitoring
- **System Monitoring** - On-demand engine-native status, sessions, long queries, locks, table/index metrics, replication, and maintenance signals
- **Events** - Lifecycle hooks
- **Telemetry** - Query + transaction observability export
- **Performance diagnostics** - Native execution plans and query-shape reports
- **Pagination** - Offset, composite keyset, opaque next/previous cursors, and resumable chunks
- **Schema & Migrations** - Native structured CHECK constraints, explicit collations, bounded binary keys, composite foreign keys, guarded constraint removal, catalog inspection, drift comparison and [restricted native key/CHECK semantic verification](docs/schema-migrations.rst#native-schema-semantic-verification); deterministic migration ledger, leases, dry runs and explicit interrupted-migration recovery with optional structural proof
- **Advanced SQL** - Structured joins, set operations and recursive CTEs with caller-defined depth and termination predicates
- **Seeding** - Explicit transactional seed trees with synchronous nested composition
- **Relations** - Explicit bounded one, many, and many-to-many array projection without ORM behavior
- **Optional Runwire integration** - Host-owned cancellation/deadlines, cooperative retry sleeps, and lazy-runtime propagation without taking over worker lifecycle

Schema UUID/ULID helpers define storage only. Applications may generate
portable UUIDv7/ULID values with `infocyph/uid`, or deliberately configure a
driver-specific database expression default. DBLayer does not add an identifier
generator to the normal query path.

### Performance
- Reproducible PHPBench scenarios for relative hot-path comparisons
- Connection pooling for reuse
- Bounded `lazyById()` batches and driver-aware unbuffered streaming
- Bounded query-log, profiler, telemetry, and local rate-limit state for persistent workers

### Security
- Automatic parameterization for Query Builder values; explicit raw SQL APIs remain available
- Identifier validation & escaping
- Operator whitelist
- SQL injection pattern detection
- Config-driven hardening with TLS policy controls
- Rate limiting
- Audit logging

## Installation

```bash
composer require infocyph/dblayer
```

### Upgrading to 6.41

DBLayer 6.41.0 focuses on native schema integrity and production hardening across MySQL, MariaDB, PostgreSQL, SQL Server and SQLite. Read the [6.41 upgrade guide](docs/upgrade-schema-integrity.rst) before deployment: previously permissive locking, identifier, pooling, constraint naming and destructive DDL behavior has intentionally been tightened. Native capabilities and operating restrictions are described in the [schema guide](docs/schema-migrations.rst) and [limitations](docs/limitations.rst).

DBLayer 6.4 introduced `insertIfAbsentAny($values)` for any native unique-key conflict. `insertIfAbsent($values, $uniqueBy)` keeps its explicit-target signature and adds support for eligible multi-unique MySQL/MariaDB schemas and bounded character/UUID SQL Server targets. Review the native eligibility, transaction restrictions and catalog costs in the [atomic claim contract](docs/query-builder.rst).

For the 6.3 upgrade, see the [atomic claim contract](docs/query-builder.rst), [driver capabilities](docs/api-driver-capabilities.rst), and [transaction lifecycle notes](docs/transactions.rst). Existing `insert()`, `insertIgnore()`, `upsert()` and returning methods retain their legacy contracts. Atomic claims have stricter native schema and connection eligibility; do not treat the capability flag as universal support. Review the corrected transaction event ordering if listeners inspect transaction levels or cached rows.

The 6.3 result-cache identity is versioned and uses SHA3-256; see the [cache upgrade and isolation notes](docs/caching.rst). Quiesce old workers and invalidate old result caches during cutover when sharing a cache across release versions. Persisted schema names, migration lock identities and signed cursor formats remain compatible.

For the 6.2 upgrade from DBLayer 6.1.4, see the [6.2 migration guide](docs/upgrade-production-remediation.rst), especially the stricter SQL/callback validation, transaction recovery, pool ownership and optional Runwire compatibility notes.

## Quick Start

### Basic Configuration

```php
use Infocyph\DBLayer\DB;

// Single connection
DB::addConnection([
    'driver' => 'mysql',
    'host' => 'localhost',
    'port' => 3306,
    'database' => 'myapp',
    'username' => 'root',
    'password' => 'secret',
    'charset' => 'utf8mb4',
    'collation' => 'utf8mb4_unicode_ci',
]);

// Read replicas
DB::addConnection([
    'driver' => 'mysql',
    'read_strategy' => 'round_robin', // random | round_robin | least_latency | weighted
    'read' => [
        ['host' => 'replica1.example.com'],
        ['host' => 'replica2.example.com'],
    ],
    'database' => 'myapp',
    'username' => 'root',
    'password' => 'secret',
]);
```

### Effective Connection Configuration

`ConnectionConfig` normalizes aliases and applies defaults once. Built-in
driver settings are validated before PDO is opened; a recognized setting used
with the wrong driver throws instead of being silently ignored.

| Scope | Effective keys |
| --- | --- |
| All drivers | `database`, `prefix`, `options`, `timeout`, `persistent`, `write`, `read`, replica selection/timing, statement caching, query comments, `sticky`, and SQL `security` |
| MySQL/MariaDB | `host`, `port`, `username`, `password`, `charset`, `collation`, `unix_socket`, `ssl_ca`, `ssl_cert`, `ssl_key`, `ssl_verify_server_cert` |
| PostgreSQL | `host`, `port`, `username`, `password`, `charset`, `schema`, `schema_startup`, `sslmode` |
| Microsoft SQL Server | `host`, `port`, `username`, `password`, `encrypt`, `trust_server_certificate`, `application_intent` |
| SQLite | `database`, `transaction_mode` (`deferred`, `immediate`, `exclusive`); network, credential, schema, charset, collation, and TLS settings are rejected |

MySQL TLS files are translated to `Pdo\Mysql::ATTR_SSL_*` constructor
attributes. `collation` is applied with the connection initialization command.
MySQL does not accept PostgreSQL's `sslmode`; use the MySQL TLS keys above and
set `security.require_tls=true` when encryption is mandatory.

PostgreSQL `charset`, `schema`, `timeout`, and `sslmode` are written into the
libpq DSN as `client_encoding`, startup `search_path`, `connect_timeout`, and
`sslmode`. Supported SSL modes are `disable`, `allow`, `prefer`, `require`,
`verify-ca`, and `verify-full`. For PgBouncer deployments that reject startup
schema options, set `schema_startup=false` with the default `public` schema and a
trusted server-managed search path; qualify tenant table names explicitly.

SQL Server uses Microsoft's PDO_SQLSRV driver. `encrypt`,
`trust_server_certificate`, and `application_intent` are translated into its
connection string; read-replica handles automatically request `ReadOnly`
application intent.

`timeout` maps to the native connection-time mechanism: PDO timeout attributes
for MySQL/SQLite, `connect_timeout` for PostgreSQL, and `LoginTimeout` for SQL
Server. PDO and native-client versions may still impose driver-specific timeout
and persistent-connection semantics. SQLite's non-deferred transaction modes require PHP 8.5+; see the [transaction guide](docs/transactions.rst). DBLayer-managed pools reject native persistent PDO settings on all endpoints.

### External Proxies and Database Listeners

DBLayer can target PostgreSQL poolers (PgBouncer/Pgpool-II), MySQL/MariaDB
proxies (ProxySQL/MaxScale), and SQL Server availability-group listeners through
the normal driver and endpoint configuration. This is expected protocol
compatibility; specific proxy modes and HA topologies require deployment tests.
DBLayer's pool is local to each PHP worker, and cluster promotion remains owned
by the database infrastructure. See the connection deployment guide
for PgBouncer session/prepared-statement restrictions, ODBC pooling, the current
`MultiSubnetFailover` limitation, and SQLite file/WAL behavior.
The [examples guide](examples/README.md) includes named bootstrap profiles and
runnable worker-pooling and SQLite replica-routing demonstrations.

### Query Controls

```php
// Per-query timeout budget (milliseconds)
DB::withQueryTimeout(500, function () {
    DB::select('select * from users');
});

// Absolute deadline relative to now (seconds)
DB::withQueryDeadline(0.25, function () {
    DB::select('select 1');
});

// Cooperative cancellation check
DB::withQueryCancellation(
    fn () => false,
    fn () => DB::select('select 1')
);
```

### Persistent Workers and Optional Runwire

Long-running workers should keep one `PoolManager` per worker generation and use
tokenized leases. `min_connections` creates lazy wrappers; a host-controlled
readiness phase can explicitly open distinct database handles:

```php
$manager = DB::poolManager([
    'min_connections' => 2,
    'max_connections' => 10,
]);

$ready = $manager->warmUp('main', target: 2);
```

When Runwire is installed, the host can lend its active runtime/request/scope to
an exclusively owned connection with `Connection::withRunwire()`. DBLayer
composes cancellation/deadlines and lazy iteration with those objects but never
starts/stops the host worker or event loop. PDO remains synchronous.

Frameworks can also install a task-local context provider for ordinary connection,
query-builder, cached-read, transaction and lazy-stream operations:

```php
$connection->setRunwireContextProvider([
    \Infocyph\CacheLayer\Integration\Runwire\RunwireIntegration::class,
    'current',
]);
```

The provider returns the current native `RunwireExecutionContext` or `null` for
normal execution. Resolve the context on demand; do not capture one request in
an application-owned connection. Explicit `withRunwire()` bindings take precedence.
Pool sanitation removes the provider, so the owner must configure each new lease.
Release a manager-owned connection through its owning lease/manager, not the
low-level pool. Do not retain bare connection references beyond their checkout.
Raw PDO operations remain the caller's responsibility. Pool reuse verifies observable native session state and discards unsafe wrappers. Use dedicated, nonpooled connections for untracked temporary objects, advisory/application locks, or arbitrary native session settings unless the caller cleans and verifies them explicitly.

A lost COMMIT acknowledgement requires application reconciliation using a
durable idempotency key; do not blindly replay the write. Recognized native
connection-loss or unknown-completion errors invalidate managed handles and
discard unconfirmed after-commit callbacks.

See the DBLayer 6.0 upgrade guide for changed tenancy, cache, transaction, lazy
lease, and persistent-worker contracts.

### Telemetry

```php
DB::enableTelemetry();

DB::select('select 1');
DB::beginTransaction();
DB::rollBack();

$snapshot = DB::telemetry();      // read buffer
$exported = DB::flushTelemetry(); // read + clear
$shapes = DB::queryShapeReport(); // grouped by parameterized SQL fingerprint
```

### On-Demand Database Monitoring

Monitoring stays under the monitor surface and uses the selected engine's
native observational queries. It does not kill sessions, cancel queries, rebuild
indexes, vacuum databases, or mutate configuration.

```php
$status = DB::monitor()->status();
$snapshot = DB::monitor()->snapshot();

$slow = DB::monitor()->longRunningQueries(10);
$locks = DB::monitor()->locks();
$indexes = DB::monitor()->indexMetrics();

$analytics = DB::connection('analytics')->monitor()->status();
```

Detailed monitoring sections can require database-specific privileges. Use
`snapshot()` when partial results are preferable: failing sections are reported
in its `errors` map while other sections continue.

### Query Builder

```php
// SELECT
$users = DB::table('users')
    ->select('id', 'name', 'email')
    ->where('active', true)
    ->where('age', '>=', 18)
    ->orderBy('created_at', 'desc')
    ->limit(10)
    ->get();

// INSERT
$id = DB::table('users')->insertGetId([
    'name' => 'John Doe',
    'email' => 'john@example.com',
]);

// UPDATE
DB::table('users')
    ->where('id', $id)
    ->update(['name' => 'Jane Doe']);

// DELETE
DB::table('users')->where('id', $id)->delete();

// Complex queries
$orders = DB::table('orders')->as('o')
    ->joinAs('users', 'u', 'o.user_id', '=', 'u.id')
    ->leftJoinAs('products', 'p', 'o.product_id', '=', 'p.id')
    ->where('o.status', 'completed')
    ->where(function($q) {
        $q->where('o.total', '>', 1000)
          ->orWhere('u.vip', true);
    })
    ->select('o.*')
    ->addSelectAs('u.name', 'user_name')
    ->addSelectAs('p.name', 'product_name')
    ->get();

// Aggregates
$count = DB::table('users')->count();
$total = DB::table('orders')->sum('amount');
$average = DB::table('products')->avg('price');
```

### Repository Layer

```php
use Infocyph\DBLayer\DB;

$users = DB::repository('users');

$all = $users->all();
$one = $users->find(1);
$active = $users->get(fn ($q) => $q->where('active', 1));
```

### Collections and Result Caching

Array results remain the default. Opt into DBLayer collection APIs or
bounded lazy transformations explicitly:

```php
$collection = DB::table('users')->where('active', '=', 1)->collect();
$lazy = DB::table('users')->orderBy('id')->lazyCollection(chunkSize: 500);
```

Query result caching is also explicit. Cache misses are resolved through
CacheLayer 4 `remember()`; writes invalidate conservative table tags only after
the surrounding transaction commits.

```php
use Infocyph\CacheLayer\Cache\Cache;

DB::setCache(Cache::memory('application'));

$active = DB::table('users')
    ->where('active', '=', 1)
    ->cacheFor(120)
    ->cacheTags('users')
    ->get();
```

Transactions, sticky read-after-write state, locking reads, cursors, streaming,
unsupported bindings, and unsafe raw shapes bypass shared query caching.

### Choosing APIs (DB vs QueryBuilder vs Repository)

- Use `DB` for infrastructure concerns: connections, transactions, retries, telemetry, pooling.
- Use `DB::table()` / `QueryBuilder` for ad-hoc SQL shaping: joins, CTEs, dynamic filters, reporting.
- Use `DB::repository()` for reusable table-level rules: tenant scope, soft deletes, optimistic locking, hooks, casts.

If the same table rules appear in multiple call sites, move that logic into a repository-oriented class.

### TableRepository (Static Queries and Optional Binding)

```php
use Infocyph\DBLayer\Repository\TableRepository;
use Infocyph\DBLayer\Query\QueryBuilder;
use Infocyph\DBLayer\Query\Repository;

final class User extends TableRepository
{
    protected static string $table = 'users';
    protected static ?string $connection = 'main';

    protected static function configureRepository(Repository $repository): Repository
    {
        return $repository->enableSoftDeletes()->setDefaultOrder('id', 'desc');
    }

    protected static function configureQuery(QueryBuilder $query): QueryBuilder
    {
        return $query->where('active', '=', 1);
    }
}

$one = User::find(1);                              // Repository method
$rows = User::where('active', '=', 1)->get();     // Repository-aware query
$stats = DB::stats('main');                        // Infrastructure stays explicit
$reportRows = User::query('reporting')->get();     // Per-call connection override
```

With InterMix 11.3's `enableAutoBind()`, a supplied identifier can resolve to a
`User` parameter through the inherited `fromBoundValue()` method. Direct binding
also works without InterMix:

```php
$user = User::fromBoundValue(1);
$user->name = 'Updated'; // memory only
$user->save();          // existing repository write policy
$user->delete();        // existing soft-delete policy
```

Override `protected static string $primaryKey = 'user_key';` for a custom key.
Missing or scoped-out rows throw `RecordNotFoundException`; the host maps that
to its HTTP response. Normal static queries build no bound instance or change
snapshot. See [the binding API](docs/api-table-repository.rst) and
[the runnable example](examples/model_binding.php).

### Transactions

```php
// Automatic transaction
DB::transaction(function() {
    DB::table('accounts')->where('id', 1)->update(['balance' => 900]);
    DB::table('accounts')->where('id', 2)->update(['balance' => 1100]);
    DB::table('transactions')->insert(['amount' => 100]);
});

// Manual transaction
DB::beginTransaction();
try {
    // ... operations
    DB::commit();
} catch (\Exception $e) {
    DB::rollBack();
    throw $e;
}
```

## Testing

```bash
composer ic:ci
composer ic:tests
composer ic:test:code
composer ic:test:static
composer ic:test:security
composer ic:release:guard
```

Test execution is driver-aware:

- SQLite runs the base unit and driver-matrix cases. The complete suite also
  includes mandatory MySQL and PostgreSQL integration tests; configure reachable
  services and install their PDO extensions before running `composer ic:ci` or
  `composer ic:release:guard`.
- MySQL, MariaDB, PostgreSQL, and SQL Server are enabled automatically when
  their `DBLAYER_MYSQL_*`, `DBLAYER_MARIADB_*`, `DBLAYER_PGSQL_*`, or
  `DBLAYER_MSSQL_*` environment variables and matching PDO extensions are available.
  PHPForge service DSNs (`IC_MYSQL_DSN`, `IC_MARIADB_DSN`, `IC_POSTGRES_DSN`,
  and `IC_MSSQL_DSN`) are recognized as CI fallbacks.

So total test count increases when more drivers are available.

Use databases dedicated to testing. For example, after creating `dblayer_test`
and granting the test user access on both servers:

```bash
export DBLAYER_MYSQL_HOST=127.0.0.1 DBLAYER_MYSQL_PORT=3306
export DBLAYER_MYSQL_DATABASE=dblayer_test DBLAYER_MYSQL_USERNAME=dblayer
export DBLAYER_MYSQL_PASSWORD=your_test_password
export DBLAYER_PGSQL_HOST=127.0.0.1 DBLAYER_PGSQL_PORT=5432
export DBLAYER_PGSQL_DATABASE=dblayer_test DBLAYER_PGSQL_USERNAME=dblayer
export DBLAYER_PGSQL_PASSWORD=your_test_password
composer ic:ci
```

## Security

DBLayer implements multiple layers of security:

1. **Parameterization** - Query Builder values are bound; raw SQL remains explicit
2. **Identifier Validation** - Table/column names validated
3. **Operator Whitelist** - Only safe operators allowed
4. **Injection Detection** - Scans for suspicious patterns
5. **Rate Limiting** - Prevents query flooding
6. **Audit Logging** - Optional, bounded query logging

Hardening controls:

- `DB::hardenProduction()` sets `enabled=true`, `strict_identifiers=true`, `require_tls=true`.
- `SecurityMode::OFF` is blocked by default (allow explicitly with `Security::allowInsecureMode(true)`).
- `security.enabled=false` and `security.require_tls=false` require `security.allow_insecure=true`.

## Requirements

- PHP 8.4+
- ext-filter, ext-pdo
- `infocyph/arraykit ^5.4`, `infocyph/cachelayer ^4.2`,
  and `psr/log ^3.0.2`
- `infocyph/runwire ^4.1.1` is optional for host-runtime integration
- `infocyph/intermix ^11.3` is optional for automatic repository parameter binding
- ext-pdo_mysql (for MySQL and MariaDB)
- ext-pdo_pgsql (for PostgreSQL)
- ext-pdo_sqlsrv (for Microsoft SQL Server)
- ext-pdo_sqlite (for SQLite)

## Responsible Disclosure

Do not disclose suspected vulnerabilities in a public issue, discussion or pull request. Follow [SECURITY.md](SECURITY.md) and use [GitHub private vulnerability reporting](https://github.com/infocyph/DBLayer/security/advisories/new).

DBLayer is protected by [PHPForge](https://github.com/infocyph/PHPForge), which provides automated tests, static and taint analysis, dependency auditing, architecture checks and release-readiness gates. Automated controls do not replace responsible disclosure or manual review.


---

<div align="center">
  <sub><strong>Made with ❤️ for the PHP community</strong></sub><br />
  <sub><a href="LICENSE">MIT Licensed</a></sub><br />
  <a href="https://docs.infocyph.com/projects/DBLayer/">Documentation</a> •
  <a href="SECURITY.md">Security</a> •
  <a href="CODE_OF_CONDUCT.md">Code of Conduct</a> •
  <a href="CONTRIBUTING.md">Contributing</a><br />
  <span title="Issue templates" aria-label="Issue templates">🗂️</span>
  <a href="https://github.com/infocyph/DBLayer/issues/new?template=bug_report.yml">Bug</a> •
  <a href="https://github.com/infocyph/DBLayer/issues/new?template=feature_request.yml">Feature</a> •
  <a href="https://github.com/infocyph/DBLayer/issues/new?template=docs_improvement.yml">Documentation</a> •
  <a href="https://github.com/infocyph/DBLayer/issues/new?template=question.yml">Question</a> •
  <a href="https://github.com/infocyph/DBLayer/issues/new?template=ci_failure.yml">CI failure</a><br />
  <span title="Pull request templates" aria-label="Pull request templates">🔀</span>
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=PULL_REQUEST_TEMPLATE.md">General</a> •
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=bug_fix.md">Bug fix</a> •
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=feature.md">Feature</a> •
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=refactor.md">Refactor</a> •
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=performance.md">Performance</a> •
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=security_reliability.md">Security &amp; reliability</a> •
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=documentation.md">Documentation</a> •
  <a href="https://github.com/infocyph/DBLayer/compare/main...HEAD?quick_pull=1&amp;template=maintenance.md">Maintenance</a>
</div>
