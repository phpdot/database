# phpdot/database

A database toolkit for PHP built on [Doctrine DBAL](https://www.doctrine-project.org/projects/dbal.html):
a fluent query builder, a schema builder with migrations, typed per-driver connection configs, and
production concerns — read/write splitting, sticky routing, automatic reconnection, and slow-query
logging — handled behind one `DatabaseConnection`. MySQL, PostgreSQL, and SQLite are supported through
driver-specific grammars.

## Table of Contents

- [Requirements](#requirements)
- [Installation](#installation)
- [Usage](#usage)
- [Architecture](#architecture)
- [Testing](#testing)
- [License](#license)

## Requirements

| Requirement | Constraint |
|---|---|
| PHP | `>= 8.5` |
| `doctrine/dbal` | `^4.4` |
| `phpdot/console` | `^0.8` |
| `phpdot/contracts` | `^0.8` |
| `phpdot/path` | `^0.8` |
| `psr/container` | `^2.0` |
| `symfony/console` | `^8.0` |

`phpdot/pool` (with `ext-swoole`) is a suggestion: in an application every connection is pooled (below), and
without phpdot/pool the boot stops saying so; a connection per request is never chosen silently. Standalone,
`new DatabaseConnection($config)` works without it. Bring the PDO driver for your engine (`pdo_mysql`,
`pdo_pgsql`, or `pdo_sqlite`). `phpdot/console` and
`phpdot/path` serve the `database:migrate` command, and `phpdot/path` brings `phpdot/container` with it. The
`#[Config('database')]` attribute on `DatabaseConfig` stays inert until a phpdot application reflects it.

## Installation

```bash
composer require phpdot/database
```

## Usage

### Connecting

Each engine has its own typed config carrying only the keys that engine uses:

```php
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Connection\MySql\MySqlConfig;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;

$db = new DatabaseConnection(new MySqlConfig(
    database: 'myapp',
    host: '127.0.0.1',
    username: 'root',
));

$memory = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
```

### Named connections in an application

In a phpdot application the connections come from `config/database.php` and the application binds
nothing. `DatabaseDefinitions`, a `#[Definitions]` provider that phpdot/package calls at boot, gives
every name in `connections` a pool `database.<name>`, built by `ConnectionFactory` from that
connection's own block (so each picks its own driver), and a container entry:

```php
// config/database.php
return [
    'default' => 'pgsql',
    'connections' => [
        'pgsql' => [
            'driver' => 'pgsql',
            'host' => env('DB_HOST'),
            'database' => env('DB_DATABASE'),
            'pool' => ['min' => 2, 'max' => 100],
        ],
        'reports' => [
            'driver' => 'pgsql',
            'host' => env('DB_REPORTS_HOST'),
            'database' => 'reports',
            'pool' => ['max' => 10],
        ],
    ],
];
```

```php
use PHPdot\Container\Attribute\Inject;
use PHPdot\Database\DatabaseConnection;

final readonly class SalesReport
{
    public function __construct(
        private DatabaseConnection $db,                              // the default: pgsql
        #[Inject('db.reports')] private DatabaseConnection $reports, // every other: db.<name>
    ) {}
}
```

| Connection | Container id | Pool |
|---|---|---|
| the `default` | `DatabaseConnection::class` | `database.<default>` |
| every other name | `db.<name>` | `database.<name>` |

Each `pool` key sizes that connection's own pool, as phpdot/pool reads it anywhere (`min`, `max`,
`borrowTimeout`, …); it never reaches the driver. A resolution borrows inside a coroutine and is
released when the coroutine ends; outside one (a console command, a migration) it is a dedicated
connection. `PHPdot\Contracts\Database\TransactionInterface` is the default connection, so a unit of work opened
through it holds what the default connection's queries do. A `default` that names no connection throws a `DatabaseException` at boot. Binding the
same id in the application overrides it.

Every connection logs to the application's `PHPdot\Contracts\Logs\TracerInterface` when one is bound, on the
channel `database`: `query.executed` (debug), `query.slow` (warning, above the connection's
`slowQueryThreshold` in ms) and `replica.unreachable` (warning). Without a tracer it logs nothing. A query is logged
by its shape only: the SQL with its placeholders, the connection's name, the time and the rows read or changed; never
the bound values, which carry emails, password hashes and tokens. A connection's `'logBindings' => true` adds them to
`query.executed` on a developer's machine; it is off by default, and in production the boot refuses it.

`migrations` names the connection `database:migrate` runs on (empty: the default) and `migrationsTable` the table
that records what ran (default `migrations`). A driver with no grammar (`mysql`, `pgsql`, `sqlite`) is refused,
never treated as MySQL.

#### What a returned connection loses

The pool cleans every connection it takes back with `DatabaseConnector::reset()`, whatever its
`validateOnReturn` says (that setting only governs the `SELECT 1` ping in `isAlive()`). A
connection nothing was sent on since it was borrowed is as clean as it was: it is taken back with
no round trip. One that was used is cleaned, and the next borrower never inherits:

- a transaction left open, whether through `beginTransaction()` or a raw `BEGIN` the connection
  never saw (the driver asks the server);
- on PostgreSQL, every setting the borrower changed with `SET` or `set_config(..., false)`,
  whatever its name, through `RESET ALL`, and a role taken with `SET ROLE`, through
  `SET SESSION AUTHORIZATION DEFAULT`. The prepared statements the connection keeps stay (below), and temporary tables
  (`DISCARD ALL` is not used); so do session advisory locks, `LISTEN` and `WITH HOLD`
  cursors, which `RESET ALL` does not touch. The client encoding the connection was opened with is set
  again, since the driver sets it with `SET NAMES` after connecting;
- on SQLite, a changed `foreign_keys` pragma, set back to on as connect() makes it;
- sticky read/write routing, the force-write flag, work waiting for a commit, and the query log.

A replica socket that is open is cleaned the same way; one that cannot be is dropped and the next
read opens a fresh one. A connection that is lost, or whose cleaning fails, is refused and the pool
closes it.

On MySQL only the transaction and the flags are cleared: session variables, temporary tables,
`LOCK TABLES` and named locks can still pass to the next borrower. The mainstream clear is the
protocol's `COM_RESET_CONNECTION`, which PDO does not expose. On SQLite other pragmas, attached
databases and temporary tables can pass too; SQLite has no reset for them.

#### The statements a connection keeps (PostgreSQL)

A PostgreSQL connection keeps every question it prepared (`SELECT`, `WITH`, `INSERT`, `UPDATE`, `DELETE`, `MERGE`,
`VALUES`), by its SQL, for its own life, and runs the same one again by its name: the server reads and plans it once
instead of each time. Nothing is written for it, and everything sent through `DatabaseConnection` has it.

- At most `'keptStatements' => 200` for each connection (0 keeps none); the one used longest ago goes first. An `IN`
  list of another length is another SQL. Behind a pooler that hands each transaction another session, set 0.
- Nothing of a borrower is in one: `RESET ALL` leaves them, a plan never holds the value of a setting (but a literal such as `'now'::timestamptz` is
  read once, as the statement is prepared: write `now()`), and one that hangs
  on row security is planned anew for another role.
- After a migration the server may refuse one (`cached plan must not change result type`). It is prepared anew and asked
  once more, and the caller never knows; inside a transaction the refusal has already ended it, so there the caller
  hears it, and the connection keeps none of them after. The same for one that refuses a value because a column took
  another type since: outside a transaction it is asked anew, and only what the server still refuses then is heard.
- PostgreSQL makes a plan with the values the first five times, and then one for anybody when it guesses that to be no
  dearer. That guess can be wrong where a few hold most of the rows. A query that is only right with its values says so
  with `->plannedWithItsValues()` (in raw SQL, `KeptStatements::WITH_VALUES`, a comment) and is not kept; which ones are, shows
  under `SET plan_cache_mode = force_generic_plan`. Its values are quoted into it by the driver, so it is planned with them
  under that setting too; with `'keptStatements' => 0` they are sent apart, and the setting decides. An index with a `WHERE` needs its condition written, not bound: a plan
  made for anybody knows no value.

### Query builder

```php
$active = $db->table('users')
    ->where('active', true)
    ->whereIn('role', ['admin', 'editor'])
    ->orderBy('created_at', 'desc')
    ->limit(20)
    ->get();

$db->table('users')->insert(['name' => 'Alice', 'email' => 'alice@example.com']);
$db->table('users')->where('id', 1)->update(['active' => false]);
$count = $db->table('orders')->where('status', 'paid')->count();

$page = $db->table('posts')->where('published', true)->paginate(perPage: 15, page: 2);
$window = $db->table('messages')->where('space_id', $spaceId)->windowPaginate(perPage: 50, before: $oldestShownId);
```

`windowPaginate()` walks a list from a row the reader already holds — `before`, `after` or `around` its key —
instead of by page number, and answers a `WindowPaginator`: the rows in reading order, at most `perPage` of
them, with `more_before` and `more_after` read from one extra row each way, never from a count. The list is
ordered by `sort` (a column or an `Expression`) and then by `key`, with NULL as the smallest value on every
engine. The cursor row of `before`/`after` is looked up with the query's own wheres: a row that is not in the
list — deleted, filtered out, or another tenant's — throws the same `InvalidCursorException` in every case,
unless `sort` is the key itself. Catch it and reload the list from its start, or `around` a row the reader can
see. `around` a row outside the list answers an empty window. The query must carry no order, limit, offset, union,
groupBy, having or distinct, and `direction` is `asc` or `desc`. After `after`, `more_before` is true without a
read (and `more_after` after `before`): the cursor row lies that way. Only on a key-ordered list whose cursor row
was deleted can that side be empty.

`whereLike()`, `orWhereLike()` and `whereNotLike()` match case-insensitively by default and
compile to `LIKE BINARY` (MySQL) or `LIKE` (PostgreSQL) when `caseSensitive: true` is passed;
SQLite, whose `LIKE` is case-insensitive only, refuses that with a `QueryException`. On MySQL the
default follows the column's collation: a `utf8mb4_bin` column still matches case-sensitively.

`insertGetId()` returns an `int`. For a key of any other type — a UUID made by a column default —
`insertGetKey()` returns it as a string, through the same write path, or an empty string when no key
was generated (PostgreSQL and SQLite read it back with `RETURNING`; MySQL can only report an
auto-increment key):

```php
$id = $db->table('posts')->insertGetKey(['title' => 'Hello']);  // '01a23ebe-4718-7c7c-…'
```

### Schema and migrations

A migration returns an anonymous class extending `Migration`:

```php
use PHPdot\Database\Migration\Migration;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\Database\Schema\SchemaBuilder;

return new class extends Migration {
    public function up(SchemaBuilder $schema): void
    {
        $schema->create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('email')->unique();
            $table->timestamps();
        });
    }

    public function down(SchemaBuilder $schema): void
    {
        $schema->dropIfExists('users');
    }
};
```

```php
use PHPdot\Database\Migration\MigrationRepository;
use PHPdot\Database\Migration\Migrator;

$migrator = new Migrator($db, new MigrationRepository($db));
$migrator->run(__DIR__ . '/migrations');
$migrator->rollback(__DIR__ . '/migrations');
$migrator->pretend(__DIR__ . '/migrations');  // dry run, returns the SQL
```

Migration files sit flat under the root or in year and month folders, and are run oldest name first
whichever folder holds them, so one `run()` is one batch:

```
database/migrations/2026/11/2026_11_12_000001_a_person_signs_in.php
database/migrations/2026/12/2026_12_01_000001_a_person_holds_a_session.php
```

The layout is always checked, and a tree that breaks it throws a `MigrationException` before anything runs:
every name starts with a date (`YYYY_MM_DD_HHMMSS_snake_name.php`), a file in `YYYY/MM/` carries that year and
month, a folder under the root is a year and holds only month folders, and no name exists twice.

Each migration runs inside one transaction together with the row that records it, where the driver can undo
table changes (PostgreSQL, SQLite): all of it happens and is recorded, or nothing does, so a migration that fails
half-way is fixed and run again. `down()` follows the same rule with the row's removal, and `pretend()` shows
the `BEGIN` and `COMMIT` around what it would run. A migration that cannot run inside a transaction
(`CREATE INDEX CONCURRENTLY`) says so, and only it runs outside one, written to be safe to run again:

```php
return new class extends Migration {
    public bool $withinTransaction = false;
    ...
};
```

MySQL commits on every table change, so a migration is not wrapped there and does not pretend to be: write one
change per migration, so a failure leaves nothing half-done.

`MigrationCreator::create()` writes a new migration file and returns its path. The name is converted to snake
case (`CreateUsersTable`, `create users table` and `create-users-table` all become `create_users_table`); a name
that cannot become one, or that another migration under the path already carries, throws a `MigrationException`.

`database:migrate` runs the pending migrations under the `database` path of the `phpdot/path` registry
(`{database}/migrations`), declared by phpdot/path as `{path.base}/database`, so a new project needs
nothing added; it runs on the connection named by the `migrations` key of `config/database.php`
(`'migrations' => 'owner'`), so the application's own user need not own the tables, and on the default one
when the key is empty; `--status` lists every migration with its batch, and `--pretend` prints the SQL
without changing anything.

#### A package's migration

A package that keeps rows never creates its tables: it hands the project a migration through `MigrationWriter`,
and the project edits that file and runs it with its own. `write()` takes the migration's name and the whole file,
and puts it in `{database}/migrations/<year>/<month>/` under the date of the moment, which is the same folder
`database:migrate` reads. If a migration of that name (after the date) is already anywhere under the folder, it
writes nothing and answers that file, so a second run never makes a copy and never overwrites the project's
edits.

```php
use PHPdot\Database\Migration\MigrationWriter;

$written = $writer->write('iam_keeps_its_records', $source);   // autowired; it reads the path registry
$written->file;    // where the migration is
$written->fresh;   // true when this call wrote it
```

phpdot/iam (`iam:migration`), phpdot/scheduler (`scheduler:migration`), phpdot/event-outbox (`events:migration`)
and phpdot/oauth2-client (`oauth:migration`) use it.

### Beyond columns (PostgreSQL)

What a migration needs besides columns, without a raw statement. PostgreSQL writes these; the
MySQL and SQLite grammars refuse them with a `SchemaException` instead of skipping them.

```php
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Schema\Blueprint;

$schema = $db->schema();

$schema->createSchema('notes');                       // one schema per application
$schema->createFunction('control.touch', <<<'PLPGSQL'
    BEGIN
        NEW.modified_at := clock_timestamp();
        RETURN NEW;
    END;
    PLPGSQL);                                         // the one place plpgsql is written

$schema->create('notes.notes', function (Blueprint $table): void {   // "schema.table"
    $table->uuid('id')->default(new Expression('uuidv7()'))->primary();
    $table->string('title');
    $table->string('status');
    $table->timestamp('modified_at', 6)->default(new Expression('clock_timestamp()'));
    $table->timestamp('deleted_at')->nullable();

    $table->check('notes_title_length', 'char_length(title) BETWEEN 1 AND 200');
    $table->check('notes_status_known', "status IN ('DRAFT', 'PUBLISHED')");
    $table->unique('title', 'notes_title_live')
        ->where('deleted_at IS NULL')
        ->comment('one live note per title');
    $table->trigger('notes_touch')->before('update')->execute('control.touch');

    $table->enableRowSecurity();
    $table->policy('notes_read')->for('select')->to('app')->using('true');
});

$schema->grantSchema('notes', 'app');
$schema->grant(['select', 'insert', 'update'], 'notes.notes', 'app');
```

| Need | How |
|---|---|
| Schema | `createSchema()`, `dropSchema($name, cascade: false)`, `dropSchemaIfExists()`, `hasSchema()`, `getTables($schema)`; any table name may be `schema.table` |
| Named CHECK | `$table->check($name, $sql)`, `dropCheck($name)` |
| Partial index, index comment | `->where($sql)` and `->comment($text)` on `index()` / `unique()` |
| An instant | `$table->timestampTz($name, precision: 0)`: `TIMESTAMP WITH TIME ZONE`; `timestamp()` keeps no zone |
| Index on an expression | an `Expression` as a key of `index()` / `unique()`, which then needs a name: `$table->unique(new Expression('lower(email)'), 'users_email_once')` |
| Default expression | `->default(new Expression('uuidv7()'))` (every driver) |
| Function | `createFunction($name, $body, returns: 'trigger', language: 'plpgsql', arguments: '', securityDefiner: false, searchPath: '', volatility: '')`, `dropFunction()`, `dropFunctionIfExists()` |
| Trigger | `$table->trigger($name)->before('update')` / `->after('insert', 'delete')`, `->forEachStatement()`, `->when($sql)`, `->referencing(newTable: 'arrived', oldTable: 'was')`, `->execute($function)`; `dropTrigger($name)` |
| Row-level security | `enableRowSecurity()`, `disableRowSecurity()`, `forceRowSecurity()`, `policy($name)->for()->to()->using()->withCheck()`, `dropPolicy($name)` |
| Composite foreign key | `$table->foreign(['workspace_id', 'note_id'])->references(['workspace_id', 'id'])->on('notes.notes')`: the parent declares `unique(['workspace_id', 'id'])`, and no row can point at another tenant's |
| Function owner | `functionOwner($name, $arguments, $role)`: hands a function to the role whose rights it runs with (PostgreSQL) |
| Grants on a table | `grant($privileges, $table, $role)`, `revoke()`; `columns: ['title', 'color']` reaches only those columns |
| Grants on the rest | `grantSchema($schema, $role, 'usage')` (or `create`), `grantSequence('usage', $sequence, $role)`, `grantFunction($name, $arguments, $role)`, each with its `revoke…()` |
| Grants on every table | `grantOnAllTables($privileges, $schema, $role)`, `revokeOnAllTables()`: the tables the schema holds now |
| Default privileges | `grantByDefault('select', 'tables', $schema, $role, creator: null)`, `revokeByDefault()`: what is created later, never what exists |
| Range partitions | `$table->partitionByRange('created_at')` when creating, then `createPartition($name, $of, $from, $to)`; `drop($name)` removes one |
| Hash partitions | `$table->partitionByHash('workspace_id')` when creating, then `createHashPartitions($of, 256)` (`…_p000` to `…_p255`) or `createHashPartition($name, $of, $modulus, $remainder)` |
| Change feed | `$table->replicaIdentity()` (`full`; also `default`, `nothing`): a streamed table gives the feed the whole old row |
| Comments | `$table->comment($text)` on the table, `->comment($text)` on a column or an index |

A migration is nobody, so under FORCE row security its `UPDATE` or `DELETE` silently matches nothing.
`withoutForcedRowSecurity()` lifts FORCE on that one table for the work and puts it back, inside one
transaction: a work that throws is rolled back with FORCE in place. FORCE binds only the table's owner, so every
other role stays under row security throughout:

```php
$schema->withoutForcedRowSecurity('notes.notes', function () use ($schema): void {
    $schema->getConnection()->table('notes.notes')->where('status', 'old')->update(['status' => 'archived']);
});
```

A grant names one role or a list of them; `public` is every role. A new function can be executed by
everybody until `revokeFunction($name, $arguments, 'public')`. A `securityDefiner` function runs with
its owner's privileges: always give it its own `searchPath`.

What sits on a blueprint works in `create()` and in `table()` (except partitioning, which a table
has from birth), and each has its drop or its revoke for `down()`.

### What the database refuses

A statement the database refuses for a reason it names is thrown as a `RefusalException` (still a
`QueryException`), typed by its SQLSTATE, so nothing reads a message:

| Exception | SQLSTATE |
|---|---|
| `UniqueViolationException` | `23505` |
| `ForeignKeyViolationException` | `23503` |
| `CheckViolationException` | `23514` |
| `NotNullViolationException` | `23502` |
| `InsufficientPrivilegeException` | `42501` (privileges, row-level security) |
| `NoDataFoundException` | `P0002` (a function's "missing or not yours", raised as `no_data_found`) |
| `LockNotAvailableException` | `55P03` |
| `SerializationFailureException` / `DeadlockException` | `40001` / `40P01`, once the retries are spent |

```php
try {
    $db->table('notes.notes')->insert($row);
} catch (UniqueViolationException $refused) {
    $refused->getConstraint();   // 'notes_title_live' -> the title field
}
```

`getSqlState()`, `getConstraint()`, `getTable()` and `getColumn()` carry what the database said;
one it did not name is `null` (PostgreSQL names no table for a unique violation). Any other
failure stays a plain `QueryException`.

`NoDataFoundException` is a refusal the database raised; `RecordNotFoundException` is the query
builder's own `firstOrFail()` finding no row. They are different things.

`RefusalMap` turns a refusal into a module's own error and the field it is about, from the
constraint's name. Each module lists its constraints once; whatever the map does not name is
thrown again:

```php
$map = new RefusalMap(
    forbidden: NoteErrors::FORBIDDEN,
    notFound: NoteErrors::NOT_FOUND,
    unique: ['notes_title_live' => [NoteErrors::TITLE_TAKEN, 'title']],
    foreignKey: ['notes_folder_fk' => [NoteErrors::FOLDER_UNKNOWN, 'folder_id']],
    check: ['notes_title_length' => [NoteErrors::TITLE_INVALID, 'title']],
);

try {
    $db->transaction(fn() => $this->repository->add($dto));
} catch (RefusalException $refused) {
    [$error, $field] = $map->read($refused);   // or the refusal is thrown again
}
```

Catch outside the transaction: inside, PostgreSQL has already aborted it.

### Transactions

```php
$db->transaction(function ($conn) {
    $conn->table('accounts')->where('id', 1)->decrement('balance', 100);
    $conn->table('accounts')->where('id', 2)->increment('balance', 100);
});

// Top-level transactions can retry on deadlock:
$db->transaction(fn ($conn) => /* ... */, maxRetries: 3);
```

#### After the commit

Work that must happen only once what was written is kept (publishing an event, telling another system) is asked
for with `afterCommit()`. It runs after the outermost transaction commits, in the order it was asked for; it is
dropped when its transaction, or the savepoint it was asked in, rolls back (a deadlock retry included); with no
transaction open it runs at once. A connection handed back to the pool drops what was still waiting.

```php
$db->transaction(function ($conn) use ($events) {
    $conn->table('orders')->insert($order);
    $conn->afterCommit(fn () => $events->publish($order));   // never for an order that was undone
});
```

The commit is never undone for what came after it: when a piece of that work throws, the rest still runs and
`AfterCommitException` (the first failure as its previous) is thrown once all of it has run.
`PHPdot\Contracts\Database\AfterCommitInterface` is the default connection in an application, as
`TransactionInterface` is.

### Who is asking (PostgreSQL)

Row level security reads who is asking from session settings. Two methods set them; application
code never calls `set_config` itself.

```php
// a request or a socket message, once it knows who is asking: for the rest of the borrow
$db->setting('app.user_id', $userId);
$db->setting('app.language', 'ar');

// work outside a request (a queue job, a listener): for one transaction only
$db->withSettings(['app.user_id' => $userId, 'app.workspace_id' => ''], function (DatabaseConnection $db) {
    // every statement here sees them
});
```

`setting()` only records the value: it costs nothing until the connection is used. Before the next
statement on the write or the read connection, every recorded value that socket does not hold yet
is sent in one round trip (`SELECT set_config(...), set_config(...)`), so a request that never
reads the database sends nothing. A reconnect sends them all again before the statement is
retried; a rollback that undid one, or a failed commit, sends it again. A transaction opened or
closed with raw SQL (`unprepared('BEGIN')`, the PDO handle) is not seen: use the transaction methods. `reset()`, which the pool runs on every
returned connection, forgets them, so the next borrower starts with none.

`withSettings()` runs the closure in a transaction with the values set for that transaction only
(`set_config(name, value, true)`): committed, or rolled back when the closure throws, and in both
cases the values are gone afterwards. Called inside an open transaction it does not open another:
it sets the values in that transaction and puts the earlier values back when the closure ends.

A question may find out who is asking and set the settings itself, in one round trip: a function that calls
`set_config(name, value, false)`. `selectOneSetting()` asks it without sending what was recorded before, so it is given
those values too, and the closure says from the row what it set:

```php
$row = $db->selectOneSetting('SELECT * FROM app.enter(?, ?)', [$userId, $address], fn(array|null $row): array => [
    'app.user_id' => $userId,
    'app.workspace_id' => $row['workspace_id'] ?? '',
]);
```

A name is two plain words joined by a dot (`app.user_id`); anything else is refused. The value is
always bound, never written into the SQL. Both methods throw on another driver. The package never
knows which names an application uses. An unset name reads as NULL, and one cleared by `reset()`
as `''`; policies read them as `NULLIF(current_setting('app.user_id', true), '')`.

### Read/write splitting

```php
use PHPdot\Database\Connection\ConnectionOptions;

$db = new DatabaseConnection(new MySqlConfig(
    database: 'myapp',
    host: 'primary.db.internal',
    options: new ConnectionOptions(
        read: [
            ['host' => 'replica-1.db.internal'],
            ['host' => 'replica-2.db.internal'],
        ],
        sticky: true,
    ),
));
```

SELECTs go to a random replica; writes go to the primary. With `sticky` mode, reads switch to the
primary for the rest of the request once a write has happened. Replica entries inherit every key they
don't override from the primary block.

## Architecture

`DatabaseConnection` owns a Doctrine DBAL connection (or a primary plus replicas) and routes each query
to the right one. The query and schema builders are engine-agnostic; a per-driver grammar compiles their
fluent calls into the SQL dialect for the target engine.

```mermaid
graph TD
    APP["Application"]
    QB["Query\\Builder<br/><br/>fluent select/insert/update/delete"]
    SB["Schema\\SchemaBuilder + Blueprint<br/><br/>create / alter / drop tables"]
    MIG["Migration\\Migrator<br/><br/>run / rollback / pretend, tracked in a repository"]
    CONN["DatabaseConnection<br/><br/>read/write routing, sticky mode,<br/>reconnection, slow-query logging,<br/>reset for the next borrower"]
    GRAMMAR["Grammars<br/><br/>MySql / Postgres / Sqlite<br/>query + schema dialects"]
    DBAL["Doctrine DBAL<br/><br/>primary + replica PDO connections"]

    APP --> QB
    APP --> SB
    APP --> MIG
    QB --> GRAMMAR
    SB --> GRAMMAR
    MIG --> SB
    GRAMMAR --> CONN
    CONN --> DBAL
```

Connection configs are typed per driver (`MySqlConfig`, `PostgresConfig`, `SqliteConfig`);
`ConnectionFactory` builds the right one from a config block and fails fast, naming the connection and
offending key, when a block is misconfigured.

## Testing

```bash
composer install
composer test        # PHPUnit
composer analyse     # PHPStan, level max + strict rules
composer cs-check    # PHP-CS-Fixer
composer check       # All three
```

The unit suite and the SQLite integration suite (in-memory) run with no external services. The
PostgreSQL and MySQL integration suites connect to a real server and **skip automatically when one is
not reachable** — point them at a server via the `MYSQL_*` (MySQL) or `PG_*` (PostgreSQL)
environment variables; the monorepo's compose stack defaults are baked into phpunit.xml.

## License

MIT.

**This repository is a read-only mirror**, generated by CI from
[phpdot/monorepo](https://github.com/phpdot/monorepo). [Pull requests](https://github.com/phpdot/monorepo/pulls)
and [issues](https://github.com/phpdot/monorepo/issues) belong in the monorepo.
