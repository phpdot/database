<?php

declare(strict_types=1);

/**
 * High-level schema builder for creating, altering, and dropping tables.
 *
 * Receives a DatabaseConnection and SchemaGrammar, and delegates DDL compilation
 * to the grammar while executing the resulting SQL through the connection.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Schema;

use Closure;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Exception\SchemaException;
use PHPdot\Database\Schema\Grammar\SchemaGrammar;

final class SchemaBuilder
{
    /**
     * Bind the schema builder to a connection and schema grammar.
     *
     * @param DatabaseConnection $connection The database connection
     * @param SchemaGrammar $grammar The schema grammar for DDL compilation
     */
    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly SchemaGrammar $grammar,
    ) {}

    /**
     * Create a schema: the namespace one application's tables live in.
     *
     * @param string $schema The schema name
     *
     * @throws SchemaException When the driver has no schemas.
     */
    public function createSchema(string $schema): void
    {
        $this->connection->statement($this->grammar->compileCreateSchema($schema));
    }

    /**
     * Drop a schema. It must be empty unless $cascade says everything inside goes with it.
     *
     * @param string $schema The schema name
     * @param bool $cascade Whether its tables and everything else in it are dropped too
     *
     * @throws SchemaException When the driver has no schemas.
     * @throws QueryException When the schema is not empty and $cascade is false.
     */
    public function dropSchema(string $schema, bool $cascade = false): void
    {
        $this->connection->statement($this->grammar->compileDropSchema($schema, false, $cascade));
    }

    /**
     * Drop a schema when it exists.
     *
     * @param string $schema The schema name
     * @param bool $cascade Whether its tables and everything else in it are dropped too
     *
     * @throws SchemaException When the driver has no schemas.
     */
    public function dropSchemaIfExists(string $schema, bool $cascade = false): void
    {
        $this->connection->statement($this->grammar->compileDropSchema($schema, true, $cascade));
    }

    /**
     * Whether the schema exists.
     *
     * @param string $schema The schema name
     *
     * @throws SchemaException When the driver has no schemas.
     */
    public function hasSchema(string $schema): bool
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            throw SchemaException::unsupportedOperation('a schema', $this->connection->getDriverName());
        }

        return $this->connection->selectOne('SELECT nspname FROM pg_namespace WHERE nspname = ?', [$schema]) !== null;
    }

    /**
     * Create a function, or replace the one of that name: the one place a body in the database's
     * own language (plpgsql) is written. A trigger function takes no arguments and returns trigger.
     *
     * @param string $name The function name, qualified or not ("control.touch")
     * @param string $body The body, in the function's language
     * @param string $returns The return type
     * @param string $language The language the body is written in
     * @param string $arguments The argument list, written as it is
     * @param bool $securityDefiner Run with the owner's privileges instead of the caller's; always
     *                              give such a function its own $searchPath
     * @param string $searchPath The search_path it runs with ("pg_catalog, notes"); the caller's when empty
     * @param string $volatility volatile, stable or immutable; the database's default when empty
     *
     * @throws SchemaException When the driver has no such functions.
     */
    public function createFunction(
        string $name,
        string $body,
        string $returns = 'trigger',
        string $language = 'plpgsql',
        string $arguments = '',
        bool $securityDefiner = false,
        string $searchPath = '',
        string $volatility = '',
    ): void {
        $this->connection->unprepared($this->grammar->compileCreateFunction($name, $body, $returns, $language, $arguments, $securityDefiner, $searchPath, $volatility));
    }

    /**
     * Drop a function.
     *
     * @param string $name The function name, qualified or not
     * @param string $arguments The argument list it was created with
     *
     * @throws SchemaException When the driver has no such functions.
     */
    public function dropFunction(string $name, string $arguments = ''): void
    {
        $this->connection->unprepared($this->grammar->compileDropFunction($name, $arguments, false));
    }

    /**
     * Drop a function when it exists.
     *
     * @param string $name The function name, qualified or not
     * @param string $arguments The argument list it was created with
     *
     * @throws SchemaException When the driver has no such functions.
     */
    public function dropFunctionIfExists(string $name, string $arguments = ''): void
    {
        $this->connection->unprepared($this->grammar->compileDropFunction($name, $arguments, true));
    }

    /**
     * Hand a function to another owner: a SECURITY DEFINER function runs with its owner's rights, so a role made only
     * to own such functions (NOLOGIN, past row security) answers what a policy cannot read for itself. The migration's
     * user must be a member of that role, and the role must be allowed to create in the function's schema.
     *
     * @param string $name The function name, qualified or not
     * @param string $arguments The argument list it was created with
     * @param string $role The role that owns it from now on
     *
     * @throws SchemaException When the driver has no such functions.
     */
    public function functionOwner(string $name, string $arguments, string $role): void
    {
        $this->connection->statement($this->grammar->compileFunctionOwner($name, $arguments, $role));
    }

    /**
     * Create one partition of a range-partitioned table: the rows whose partition column is at
     * least $from and below $to. A partition is a table of its own; drop() removes it and its rows.
     *
     * @param string $partition The partition's own table name ("control.audit_2026_12")
     * @param string $of The partitioned table
     * @param string|int $from The first value the partition holds
     * @param string|int $to The first value it no longer holds
     *
     * @throws SchemaException When the driver has no such partitions.
     */
    public function createPartition(string $partition, string $of, string|int $from, string|int $to): void
    {
        $this->connection->statement($this->grammar->compileCreatePartition($partition, $of, $from, $to));
    }

    /**
     * Create one partition of a hash-partitioned table.
     *
     * @param string $partition The partition's own table name
     * @param string $of The partitioned table
     * @param int $modulus How many partitions the table has
     * @param int $remainder Which of them this is, from 0
     *
     * @throws SchemaException When the driver has no such partitions.
     */
    public function createHashPartition(string $partition, string $of, int $modulus, int $remainder): void
    {
        $this->connection->statement($this->grammar->compileCreateHashPartition($partition, $of, $modulus, $remainder));
    }

    /**
     * Create every partition of a hash-partitioned table, named after it: `notes.notes_p000`,
     * `notes.notes_p001`, and so on. A table takes no row until all of them exist.
     *
     * @param string $of The partitioned table
     * @param int $count How many partitions the table has
     *
     * @throws SchemaException When the driver has no such partitions.
     *
     * @return list<string> The partitions' names
     */
    public function createHashPartitions(string $of, int $count): array
    {
        $names = [];

        for ($at = 0; $at < $count; $at++) {
            $names[] = sprintf('%s_p%03d', $of, $at);
            $this->createHashPartition($names[$at], $of, $count, $at);
        }

        return $names;
    }

    /**
     * Let roles do the named things to a table, or only to some of its columns.
     *
     * @param string|list<string> $privileges select, insert, update, delete, truncate, references, trigger, or all
     * @param string $table The table
     * @param string|list<string> $role The role(s); `public` is every role
     * @param list<string> $columns The only columns select, insert, update or references reach; every column when empty
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function grant(string|array $privileges, string $table, string|array $role, array $columns = []): void
    {
        $this->connection->statement($this->grammar->compileGrant('table', $table, (array) $privileges, (array) $role, false, $columns));
    }

    /**
     * Take the named privileges on a table, or on some of its columns, away from roles.
     *
     * @param string|list<string> $privileges select, insert, update, delete, truncate, references, trigger, or all
     * @param string $table The table
     * @param string|list<string> $role The role(s); `public` is every role
     * @param list<string> $columns The only columns the privileges are taken from; the table's own grant when empty
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function revoke(string|array $privileges, string $table, string|array $role, array $columns = []): void
    {
        $this->connection->statement($this->grammar->compileGrant('table', $table, (array) $privileges, (array) $role, true, $columns));
    }

    /**
     * Let roles do the named things to every table a schema holds now. Tables created later
     * are not reached: grantByDefault() is for those.
     *
     * @param string|list<string> $privileges select, insert, update, delete, truncate, references, trigger, or all
     * @param string $schema The schema
     * @param string|list<string> $role The role(s); `public` is every role
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function grantOnAllTables(string|array $privileges, string $schema, string|array $role): void
    {
        $this->connection->statement($this->grammar->compileGrant('tables', $schema, (array) $privileges, (array) $role, false));
    }

    /**
     * Take the named privileges on every table a schema holds now away from roles.
     *
     * @param string|list<string> $privileges select, insert, update, delete, truncate, references, trigger, or all
     * @param string $schema The schema
     * @param string|list<string> $role The role(s); `public` is every role
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function revokeOnAllTables(string|array $privileges, string $schema, string|array $role): void
    {
        $this->connection->statement($this->grammar->compileGrant('tables', $schema, (array) $privileges, (array) $role, true));
    }

    /**
     * Let roles reach what is inside a schema (usage; without it no grant on a table there
     * counts), or create things in it (create).
     *
     * @param string $schema The schema
     * @param string|list<string> $role The role(s); `public` is every role
     * @param string|list<string> $privileges usage, create, or all
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function grantSchema(string $schema, string|array $role, string|array $privileges = 'usage'): void
    {
        $this->connection->statement($this->grammar->compileGrant('schema', $schema, (array) $privileges, (array) $role, false));
    }

    /**
     * Take privileges on a schema away from roles.
     *
     * @param string $schema The schema
     * @param string|list<string> $role The role(s); `public` is every role
     * @param string|list<string> $privileges usage, create, or all
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function revokeSchema(string $schema, string|array $role, string|array $privileges = 'usage'): void
    {
        $this->connection->statement($this->grammar->compileGrant('schema', $schema, (array) $privileges, (array) $role, true));
    }

    /**
     * Let roles use a sequence: usage is what an insert into a serial column needs.
     *
     * @param string|list<string> $privileges usage, select, update, or all
     * @param string $sequence The sequence, qualified or not
     * @param string|list<string> $role The role(s); `public` is every role
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function grantSequence(string|array $privileges, string $sequence, string|array $role): void
    {
        $this->connection->statement($this->grammar->compileGrant('sequence', $sequence, (array) $privileges, (array) $role, false));
    }

    /**
     * Take privileges on a sequence away from roles.
     *
     * @param string|list<string> $privileges usage, select, update, or all
     * @param string $sequence The sequence, qualified or not
     * @param string|list<string> $role The role(s); `public` is every role
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function revokeSequence(string|array $privileges, string $sequence, string|array $role): void
    {
        $this->connection->statement($this->grammar->compileGrant('sequence', $sequence, (array) $privileges, (array) $role, true));
    }

    /**
     * Let roles execute a function.
     *
     * @param string $function The function name, qualified or not
     * @param string $arguments The argument list it was created with
     * @param string|list<string> $role The role(s); `public` is every role
     *
     * @throws SchemaException When the driver is not taught grants.
     */
    public function grantFunction(string $function, string $arguments, string|array $role): void
    {
        $this->connection->statement($this->grammar->compileGrant('function', $function, ['execute'], (array) $role, false, [], $arguments));
    }

    /**
     * Stop roles executing a function. A new function can be executed by every role until
     * that is taken from `public`.
     *
     * @param string $function The function name, qualified or not
     * @param string $arguments The argument list it was created with
     * @param string|list<string> $role The role(s); `public` is every role
     *
     * @throws SchemaException When the driver is not taught grants.
     */
    public function revokeFunction(string $function, string $arguments, string|array $role): void
    {
        $this->connection->statement($this->grammar->compileGrant('function', $function, ['execute'], (array) $role, true, [], $arguments));
    }

    /**
     * Say what roles get on things created in a schema from now on (ALTER DEFAULT PRIVILEGES).
     * It reaches only what $creator creates later, never what exists.
     *
     * @param string|list<string> $privileges The privileges, as the kind knows them
     * @param string $on tables, sequences or functions
     * @param string $schema The schema
     * @param string|list<string> $role The role(s); `public` is every role
     * @param string|null $creator The role whose future creations this is about; the current role when null
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function grantByDefault(string|array $privileges, string $on, string $schema, string|array $role, string|null $creator = null): void
    {
        $this->connection->statement($this->grammar->compileDefaultPrivileges($on, $schema, (array) $privileges, (array) $role, false, $creator));
    }

    /**
     * Take back what grantByDefault() gave.
     *
     * @param string|list<string> $privileges The privileges, as the kind knows them
     * @param string $on tables, sequences or functions
     * @param string $schema The schema
     * @param string|list<string> $role The role(s); `public` is every role
     * @param string|null $creator The role whose future creations this is about; the current role when null
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function revokeByDefault(string|array $privileges, string $on, string $schema, string|array $role, string|null $creator = null): void
    {
        $this->connection->statement($this->grammar->compileDefaultPrivileges($on, $schema, (array) $privileges, (array) $role, true, $creator));
    }

    /**
     * Create a new table with the given blueprint callback.
     *
     * @param string $table The table name
     * @param \Closure(Blueprint): void $callback Blueprint definition callback
     *
     * @return void
     */
    public function create(string $table, Closure $callback): void
    {
        $blueprint = new Blueprint($table);
        $callback($blueprint);

        $this->connection->statement($this->grammar->compileCreate($blueprint));

        foreach ($this->grammar->compileCreateIndexes($blueprint) as $indexSql) {
            $this->connection->statement($indexSql);
        }

        foreach ($this->grammar->compileAfterCreate($blueprint) as $sql) {
            $this->connection->statement($sql);
        }
    }

    /**
     * Modify an existing table with the given blueprint callback.
     *
     * @param string $table The table name
     * @param \Closure(Blueprint): void $callback Blueprint definition callback
     *
     * @return void
     */
    public function table(string $table, Closure $callback): void
    {
        $blueprint = new Blueprint($table);
        $callback($blueprint);

        $statements = $this->grammar->compileAlter($blueprint);

        foreach ($statements as $sql) {
            $this->connection->statement($sql);
        }
    }

    /**
     * Drop a table.
     *
     * @param string $table The table name
     *
     * @return void
     */
    public function drop(string $table): void
    {
        $sql = $this->grammar->compileDrop($table);
        $this->connection->statement($sql);
    }

    /**
     * Drop a table if it exists.
     *
     * @param string $table The table name
     *
     * @return void
     */
    public function dropIfExists(string $table): void
    {
        $sql = $this->grammar->compileDropIfExists($table);
        $this->connection->statement($sql);
    }

    /**
     * Rename a table.
     *
     * @param string $from The current table name
     * @param string $to The new table name
     *
     * @return void
     */
    public function rename(string $from, string $to): void
    {
        $sql = $this->grammar->compileRename($from, $to);
        $this->connection->statement($sql);
    }

    /**
     * Check if a table exists.
     *
     * @param string $table The table name
     *
     * @return bool
     */
    public function hasTable(string $table): bool
    {
        $prefixedTable = $this->connection->getTablePrefix() . $table;

        return match ($this->connection->getDriverName()) {
            'sqlite' => $this->connection->selectOne(
                "SELECT name FROM sqlite_master WHERE type='table' AND name = ?",
                [$prefixedTable],
            ) !== null,
            'pgsql' => $this->connection->selectOne(
                'SELECT tablename FROM pg_tables WHERE schemaname = ? AND tablename = ?',
                [$this->grammar->schemaOf($table) ?? 'public', $this->connection->getTablePrefix() . $this->grammar->bare($table)],
            ) !== null,
            default => $this->connection->selectOne(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$this->connection->getDatabaseName(), $prefixedTable],
            ) !== null,
        };
    }

    /**
     * Check if a column exists in a table.
     *
     * @param string $table The table name
     * @param string $column The column name
     *
     * @return bool
     */
    public function hasColumn(string $table, string $column): bool
    {
        $columns = $this->getColumnListing($table);

        return in_array(strtolower($column), array_map('strtolower', $columns), true);
    }

    /**
     * Get the column listing for a table.
     *
     * @param string $table The table name
     *
     * @return list<string>
     */
    public function getColumnListing(string $table): array
    {
        $prefixedTable = $this->connection->getTablePrefix() . $table;

        $results = match ($this->connection->getDriverName()) {
            'sqlite' => $this->connection->select(
                'PRAGMA table_xinfo(' . $this->grammar->wrapColumn($prefixedTable) . ')',
            ),
            'pgsql' => $this->connection->select(
                'SELECT column_name FROM information_schema.columns WHERE table_schema = ? AND table_name = ? ORDER BY ordinal_position',
                [$this->grammar->schemaOf($table) ?? 'public', $this->connection->getTablePrefix() . $this->grammar->bare($table)],
            ),
            default => $this->connection->select(
                'SELECT COLUMN_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = ? AND TABLE_NAME = ?',
                [$this->connection->getDatabaseName(), $prefixedTable],
            ),
        };

        $columns = [];
        foreach ($results->all() as $row) {
            /**
             * @var string $col
             */
            $col = match ($this->connection->getDriverName()) {
                'sqlite' => $row['name'] ?? '',
                'pgsql' => $row['column_name'] ?? '',
                default => $row['COLUMN_NAME'] ?? '',
            };
            $columns[] = $col;
        }

        return $columns;
    }

    /**
     * Get a list of all tables in the database.
     *
     * @param string $schema The schema to list (PostgreSQL only; other drivers ignore it)
     *
     * @return list<string>
     */
    public function getTables(string $schema = 'public'): array
    {
        $results = match ($this->connection->getDriverName()) {
            'sqlite' => $this->connection->select(
                "SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
            ),
            'pgsql' => $this->connection->select(
                'SELECT tablename FROM pg_tables WHERE schemaname = ? ORDER BY tablename',
                [$schema],
            ),
            default => $this->connection->select(
                'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME',
                [$this->connection->getDatabaseName()],
            ),
        };

        $tables = [];
        foreach ($results->all() as $row) {
            /**
             * @var string $name
             */
            $name = match ($this->connection->getDriverName()) {
                'sqlite' => $row['name'] ?? '',
                'pgsql' => $row['tablename'] ?? '',
                default => $row['TABLE_NAME'] ?? '',
            };
            $tables[] = $name;
        }

        return $tables;
    }

    /**
     * Change the rows of a table under FORCE row security, as a migration must (PostgreSQL only): FORCE is lifted for
     * the work and put back after it, inside one transaction, so a work that throws is rolled back with FORCE in place.
     *
     * A migration is nobody, so under FORCE its UPDATE or DELETE silently matches nothing. FORCE binds only the
     * table's owner: every other role stays under row security throughout, and the ALTER locks the table until the
     * transaction ends. A table without FORCE runs the work as it is. Under pretend() the table is taken as forced.
     *
     * @template T
     *
     * @param string $table The table name, qualified or not ("notes.notes")
     * @param Closure(): T $work The changes to its rows
     *
     * @throws SchemaException When the driver has no row security, or the table does not exist
     *
     * @return T What the work returned
     */
    public function withoutForcedRowSecurity(string $table, Closure $work): mixed
    {
        if ($this->connection->getDriverName() !== 'pgsql') {
            throw SchemaException::unsupportedOperation('forced row security', $this->connection->getDriverName());
        }

        if (!$this->connection->isPretending() && !$this->forced($table)) {
            return $work();
        }

        $wrapped = $this->grammar->wrapTable($table);

        return $this->connection->transaction(function () use ($wrapped, $work): mixed {
            $this->connection->statement('ALTER TABLE ' . $wrapped . ' NO FORCE ROW LEVEL SECURITY');
            $result = $work();
            $this->connection->statement('ALTER TABLE ' . $wrapped . ' FORCE ROW LEVEL SECURITY');

            return $result;
        });
    }

    /**
     * Get the underlying database connection.
     *
     * @return DatabaseConnection
     */
    public function getConnection(): DatabaseConnection
    {
        return $this->connection;
    }

    /**
     * Whether the table holds its owner to its policies (FORCE ROW LEVEL SECURITY).
     *
     * @param string $table The table name, qualified or not
     *
     * @throws SchemaException When the table does not exist
     *
     * @return bool
     */
    private function forced(string $table): bool
    {
        $row = $this->connection->selectOne(
            'SELECT c.relforcerowsecurity AS forced FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = ? AND c.relname = ? AND c.relkind IN (\'r\', \'p\')',
            [$this->grammar->schemaOf($table) ?? 'public', $this->connection->getTablePrefix() . $this->grammar->bare($table)],
        );

        if ($row === null) {
            throw SchemaException::tableNotFound($table);
        }

        return $row['forced'] === true;
    }
}
