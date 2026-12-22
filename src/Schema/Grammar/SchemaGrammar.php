<?php

declare(strict_types=1);

/**
 * Abstract base class for DDL (schema) compilation.
 *
 * Each database driver extends this class to handle dialect-specific
 * CREATE TABLE, ALTER TABLE, DROP TABLE, and related syntax.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Schema\Grammar;

use PHPdot\Database\Exception\SchemaException;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\Database\Schema\ColumnDefinition;
use PHPdot\Database\Schema\ForeignKeyDefinition;
use PHPdot\Database\Schema\IndexDefinition;

abstract class SchemaGrammar
{
    /**
     * The driver this grammar writes for, named in what it cannot do.
     */
    protected const string DRIVER = 'sql';

    /**
     * Blueprint commands only the PostgreSQL grammar compiles, with the name each is refused by.
     *
     * @var array<string, string>
     */
    protected const array POSTGRES_ONLY = [
        'check' => 'a named check',
        'dropCheck' => 'a named check',
        'trigger' => 'a trigger',
        'partitionByRange' => 'a partitioned table',
        'partitionByHash' => 'a partitioned table',
        'replicaIdentity' => 'a replica identity',
        'rowSecurity' => 'row-level security',
        'policy' => 'row-level security',
        'dropPolicy' => 'row-level security',
        'dropTrigger' => 'a trigger',
    ];

    protected string $tablePrefix = '';

    /**
     * Compile a CREATE TABLE statement from a blueprint.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @return string
     */
    abstract public function compileCreate(Blueprint $blueprint): string;

    /**
     * Compile ALTER TABLE statements from a blueprint.
     *
     * Returns an array because a single ALTER may require multiple statements.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @return list<string>
     */
    abstract public function compileAlter(Blueprint $blueprint): array;

    /**
     * Compile a DROP TABLE statement.
     *
     * @param string $table The table name
     *
     * @return string
     */
    abstract public function compileDrop(string $table): string;

    /**
     * Compile a DROP TABLE IF EXISTS statement.
     *
     * @param string $table The table name
     *
     * @return string
     */
    abstract public function compileDropIfExists(string $table): string;

    /**
     * Compile a RENAME TABLE statement.
     *
     * @param string $from The current table name
     * @param string $to The new table name
     *
     * @return string
     */
    abstract public function compileRename(string $from, string $to): string;

    /**
     * Compile the SQL type for a column definition.
     *
     * @param ColumnDefinition $column The column definition
     *
     * @return string
     */
    abstract protected function compileColumnType(ColumnDefinition $column): string;

    /**
     * Compile column modifiers (NULL, DEFAULT, AUTO_INCREMENT, etc.).
     *
     * @param ColumnDefinition $column The column definition
     *
     * @return string
     */
    abstract protected function compileColumnModifiers(ColumnDefinition $column): string;

    /**
     * Set the table prefix for all compiled statements.
     *
     * @param string $prefix The table name prefix
     *
     * @return void
     */
    public function setTablePrefix(string $prefix): void
    {
        $this->tablePrefix = $prefix;
    }

    /**
     * Wrap a table name with the table prefix and quoting.
     *
     * @param string $table The table name
     *
     * @return string
     */
    public function wrapTable(string $table): string
    {
        $schema = $this->schemaOf($table);
        $name = $this->wrapColumn($this->tablePrefix . $this->bare($table));

        return $schema === null ? $name : $this->wrapColumn($schema) . '.' . $name;
    }

    /**
     * The statements that follow CREATE TABLE and its indexes: what a blueprint asks for beyond
     * columns, indexes and foreign keys.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @return list<string>
     */
    public function compileAfterCreate(Blueprint $blueprint): array
    {
        return [];
    }

    /**
     * Refuse a blueprint that asks for what only PostgreSQL is taught: a driver that cannot do
     * it says so before anything is created, never skips it.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @throws SchemaException When the blueprint asks for it.
     */
    protected function refuseWhatOnlyPostgresDoes(Blueprint $blueprint): void
    {
        foreach ($blueprint->getCommands() as $command) {
            if (isset(self::POSTGRES_ONLY[$command['type']])) {
                throw SchemaException::unsupportedOperation(self::POSTGRES_ONLY[$command['type']], static::DRIVER);
            }
        }
    }

    /**
     * Compile CREATE OR REPLACE FUNCTION.
     *
     * @param string $name The function name, qualified or not
     * @param string $body The function body, in its own language
     * @param string $returns The return type
     * @param string $language The language the body is written in
     * @param string $arguments The argument list, written as it is
     * @param bool $securityDefiner Whether it runs with its owner's privileges instead of the caller's
     * @param string $searchPath The search_path it runs with, written as it is; the caller's when empty
     * @param string $volatility volatile, stable or immutable; the database's default when empty
     *
     * @throws SchemaException When the driver has no such functions.
     */
    public function compileCreateFunction(string $name, string $body, string $returns, string $language, string $arguments, bool $securityDefiner = false, string $searchPath = '', string $volatility = ''): string
    {
        throw SchemaException::unsupportedOperation('a function', static::DRIVER);
    }

    /**
     * Compile DROP FUNCTION.
     *
     * @param string $name The function name, qualified or not
     * @param string $arguments The argument list, written as it is
     * @param bool $ifExists Whether a missing function is fine
     *
     * @throws SchemaException When the driver has no such functions.
     */
    public function compileDropFunction(string $name, string $arguments, bool $ifExists): string
    {
        throw SchemaException::unsupportedOperation('a function', static::DRIVER);
    }

    /**
     * Compile handing a function to another owner.
     *
     * @param string $name The function name, qualified or not
     * @param string $arguments The argument list it was created with
     * @param string $role The role that owns it from now on
     *
     * @throws SchemaException When the driver has no such functions.
     */
    public function compileFunctionOwner(string $name, string $arguments, string $role): string
    {
        throw SchemaException::unsupportedOperation('a function', static::DRIVER);
    }

    /**
     * Compile the creation of one partition of a range-partitioned table.
     *
     * @param string $partition The partition's own table name
     * @param string $of The partitioned table
     * @param string|int $from The first value the partition holds
     * @param string|int $to The first value it no longer holds
     *
     * @throws SchemaException When the driver has no such partitions.
     */
    public function compileCreatePartition(string $partition, string $of, string|int $from, string|int $to): string
    {
        throw SchemaException::unsupportedOperation('a partitioned table', static::DRIVER);
    }

    /**
     * Compile the creation of one partition of a hash-partitioned table.
     *
     * @param string $partition The partition's own table name
     * @param string $of The partitioned table
     * @param int $modulus How many partitions the table has
     * @param int $remainder Which of them this is, from 0
     *
     * @throws SchemaException When the driver has no such partitions.
     */
    public function compileCreateHashPartition(string $partition, string $of, int $modulus, int $remainder): string
    {
        throw SchemaException::unsupportedOperation('a partitioned table', static::DRIVER);
    }

    /**
     * Compile GRANT or REVOKE of privileges on one thing for roles.
     *
     * @param string $kind table, tables (every table of the schema $name), sequence, function or schema
     * @param string $name What the privileges are on, qualified or not
     * @param list<string> $privileges The privileges, as the kind knows them
     * @param list<string> $roles The roles; `public` is every role
     * @param bool $revoke Whether the privileges are taken away instead of given
     * @param list<string> $columns For a table: the only columns the privileges reach
     * @param string $arguments For a function: its argument list, written as it is
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function compileGrant(string $kind, string $name, array $privileges, array $roles, bool $revoke, array $columns = [], string $arguments = ''): string
    {
        throw SchemaException::unsupportedOperation('a grant', static::DRIVER);
    }

    /**
     * Compile ALTER DEFAULT PRIVILEGES: what roles get on things created in a schema later.
     *
     * @param string $kind tables, sequences or functions
     * @param string $schema The schema
     * @param list<string> $privileges The privileges, as the kind knows them
     * @param list<string> $roles The roles; `public` is every role
     * @param bool $revoke Whether the privileges are taken away instead of given
     * @param string|null $creator The role whose future creations this is about; the current role when null
     *
     * @throws SchemaException When the driver is not taught grants, or a privilege is unknown.
     */
    public function compileDefaultPrivileges(string $kind, string $schema, array $privileges, array $roles, bool $revoke, string|null $creator): string
    {
        throw SchemaException::unsupportedOperation('a grant', static::DRIVER);
    }

    /**
     * Quote a name that may carry its schema ("control.touch"); no table prefix is added.
     *
     * @param string $name The name, qualified or not
     */
    public function wrapQualified(string $name): string
    {
        $schema = $this->schemaOf($name);

        return ($schema === null ? '' : $this->wrapColumn($schema) . '.') . $this->wrapColumn($this->bare($name));
    }

    /**
     * The schema a qualified table name ("notes.folders") names, or null when it names none.
     *
     * @param string $table The table name, qualified or not
     */
    public function schemaOf(string $table): string|null
    {
        $dot = strrpos($table, '.');

        return $dot === false ? null : substr($table, 0, $dot);
    }

    /**
     * The table's own name, without the schema in front of it.
     *
     * @param string $table The table name, qualified or not
     */
    public function bare(string $table): string
    {
        $dot = strrpos($table, '.');

        return $dot === false ? $table : substr($table, $dot + 1);
    }

    /**
     * Compile CREATE SCHEMA.
     *
     * @param string $schema The schema name
     *
     * @throws SchemaException When the driver has no schemas.
     */
    public function compileCreateSchema(string $schema): string
    {
        throw SchemaException::unsupportedOperation('a schema', static::DRIVER);
    }

    /**
     * Compile DROP SCHEMA.
     *
     * @param string $schema The schema name
     * @param bool $ifExists Whether a missing schema is fine
     * @param bool $cascade Whether everything inside goes with it
     *
     * @throws SchemaException When the driver has no schemas.
     */
    public function compileDropSchema(string $schema, bool $ifExists, bool $cascade): string
    {
        throw SchemaException::unsupportedOperation('a schema', static::DRIVER);
    }

    /**
     * Wrap a column name in identifier quotes.
     *
     * @param string $column The column name
     *
     * @return string
     */
    public function wrapColumn(string $column): string
    {
        if ($column === '*') {
            return $column;
        }

        return '`' . str_replace('`', '``', $column) . '`';
    }

    /**
     * Compile a single column definition (type + modifiers).
     *
     * @param ColumnDefinition $column The column definition
     *
     * @return string
     */
    protected function compileColumn(ColumnDefinition $column): string
    {
        /**
         * @var string $name
         */
        $name = $column->getAttribute('name', '');

        return $this->wrapColumn($name) . ' ' . $this->compileColumnType($column) . $this->compileColumnModifiers($column);
    }

    /**
     * One key of an index: a column, or an expression where the driver is taught them.
     *
     * @param string|Expression $key The column name or the expression
     *
     * @throws SchemaException When the key is an expression and the driver is not taught those.
     */
    protected function wrapKey(string|Expression $key): string
    {
        return is_string($key) ? $this->wrapColumn($key) : throw SchemaException::unsupportedOperation('an index on an expression', static::DRIVER);
    }

    /**
     * Compile an index definition into SQL.
     *
     * @param IndexDefinition $index The index definition
     * @param string $table The table name (used for auto-generated index names)
     *
     * @return string
     */
    protected function compileIndex(IndexDefinition $index, string $table): string
    {
        $columns = $index->getColumns();
        $columnList = is_array($columns) ? $columns : [$columns];
        $wrappedColumns = implode(', ', array_map($this->wrapKey(...), $columnList));

        $name = $index->getName() ?? $this->generateIndexName($table, $columnList, $index->getType());
        $using = $index->getAlgorithm() !== '' ? ' USING ' . $index->getAlgorithm() : '';
        $this->compileIndexComment($index, $table, $columnList);

        return match ($index->getType()) {
            'primary' => 'PRIMARY KEY (' . $wrappedColumns . ')',
            'unique' => 'UNIQUE INDEX ' . $this->wrapColumn($name) . ' (' . $wrappedColumns . ')' . $using,
            'fulltext' => 'FULLTEXT INDEX ' . $this->wrapColumn($name) . ' (' . $wrappedColumns . ')',
            'spatial' => 'SPATIAL INDEX ' . $this->wrapColumn($name) . ' (' . $wrappedColumns . ')',
            default => 'INDEX ' . $this->wrapColumn($name) . ' (' . $wrappedColumns . ')' . $using,
        };
    }

    /**
     * Compile a foreign key definition into SQL.
     *
     * @param ForeignKeyDefinition $foreignKey The foreign key definition
     * @param string $table The table name (used for auto-generated constraint names)
     *
     * @return string
     */
    protected function compileForeignKey(ForeignKeyDefinition $foreignKey, string $table): string
    {
        $columns = $foreignKey->getColumns();
        $referencedColumns = $foreignKey->getReferencedColumns();
        $refColumnList = is_array($referencedColumns) ? $referencedColumns : [$referencedColumns];

        $constraintName = $this->tablePrefix . $this->bare($table) . '_' . $foreignKey->getColumn() . '_foreign';

        $sql = 'CONSTRAINT ' . $this->wrapColumn($constraintName)
            . ' FOREIGN KEY (' . implode(', ', array_map(fn(string $c): string => $this->wrapColumn($c), $columns)) . ')'
            . ' REFERENCES ' . $this->wrapTable($foreignKey->getReferencedTable())
            . ' (' . implode(', ', array_map(fn(string $c): string => $this->wrapColumn($c), $refColumnList)) . ')';

        if ($foreignKey->getOnDelete() !== '') {
            $sql .= ' ON DELETE ' . $foreignKey->getOnDelete();
        }

        if ($foreignKey->getOnUpdate() !== '') {
            $sql .= ' ON UPDATE ' . $foreignKey->getOnUpdate();
        }

        return $sql;
    }

    /**
     * Generate an index name from the table, columns, and type.
     *
     * @param string $table The table name
     * @param list<string|Expression> $columns The indexed columns
     * @param string $type The index type
     *
     * @throws SchemaException When an expression is indexed: no name can be made from one.
     *
     * @return string
     */
    protected function generateIndexName(string $table, array $columns, string $type): string
    {
        if (array_any($columns, static fn(string|Expression $column): bool => $column instanceof Expression)) {
            throw SchemaException::incomplete('An index on an expression of ' . $table, 'it needs a name');
        }

        return strtolower($this->tablePrefix . $this->bare($table) . '_' . implode('_', $columns) . '_' . $type);
    }

    /**
     * Compile extra statements to run immediately after CREATE TABLE.
     *
     * Dialects that can declare every index inline in CREATE TABLE (MySQL)
     * return an empty list; dialects that cannot (Postgres, SQLite) return
     * standalone CREATE INDEX statements so declared indexes are never dropped.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @return list<string>
     */
    public function compileCreateIndexes(Blueprint $blueprint): array
    {
        return [];
    }

    /**
     * Build standalone CREATE [UNIQUE] INDEX statements for a table's
     * non-primary indexes and its column-level unique()/index() modifiers.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @return list<string>
     */
    protected function buildStandaloneIndexes(Blueprint $blueprint): array
    {
        $table = $blueprint->getTable();
        $statements = [];

        foreach ($blueprint->getIndexes() as $index) {
            if ($index->getType() === 'primary') {
                continue;
            }

            $columns = $index->getColumns();
            $columnList = is_array($columns) ? $columns : [$columns];
            $statements[] = $this->compileCreateIndexStatement($index->getType(), $index->getName(), $table, $columnList, $index);
            array_push($statements, ...$this->compileIndexComment($index, $table, $columnList));
        }

        foreach ($blueprint->getColumns() as $column) {
            /**
             * @var string $colName
             */
            $colName = $column->getAttribute('name', '');

            if ($column->getAttribute('unique') === true) {
                $statements[] = $this->compileCreateIndexStatement('unique', null, $table, [$colName]);
            }

            if ($column->getAttribute('index') === true) {
                $statements[] = $this->compileCreateIndexStatement('index', null, $table, [$colName]);
            }
        }

        return $statements;
    }

    /**
     * Compile a single standalone CREATE [UNIQUE] INDEX statement.
     *
     * @param string $type The index type; 'unique' emits a UNIQUE index
     * @param string|null $name Optional index name (auto-generated when null)
     * @param string $table The unprefixed table name
     * @param list<string|Expression> $columns The indexed columns
     * @param IndexDefinition|null $index The source index, when available (for algorithm/language)
     *
     * @return string
     */
    protected function compileCreateIndexStatement(string $type, null|string $name, string $table, array $columns, null|IndexDefinition $index = null): string
    {
        $wrappedColumns = implode(', ', array_map($this->wrapKey(...), $columns));
        $indexName = $name ?? $this->generateIndexName($table, $columns, $type);
        $unique = $type === 'unique' ? 'UNIQUE ' : '';

        return 'CREATE ' . $unique . 'INDEX ' . $this->wrapColumn($indexName)
            . ' ON ' . $this->wrapTable($table) . ' (' . $wrappedColumns . ')';
    }

    /**
     * The statements that follow an index's creation: its comment. A driver that cannot make a
     * partial or commented index refuses here, before anything is created.
     *
     * @param IndexDefinition $index The index
     * @param string $table The unprefixed table name
     * @param list<string|Expression> $columns The indexed columns
     *
     * @throws SchemaException When the index asks for what the driver cannot do.
     *
     * @return list<string>
     */
    protected function compileIndexComment(IndexDefinition $index, string $table, array $columns): array
    {
        if ($index->getPredicate() !== '') {
            throw SchemaException::unsupportedOperation('a partial index', static::DRIVER);
        }

        if ($index->getComment() !== '') {
            throw SchemaException::unsupportedOperation('an index comment', static::DRIVER);
        }

        return [];
    }

    /**
     * Get a default value SQL representation. An Expression is a value the database computes
     * for each row (`uuidv7()`, `clock_timestamp()`): written as it is, never quoted.
     *
     * @param mixed $value The default value
     *
     * @return string
     */
    protected function getDefaultValue(mixed $value): string
    {
        if ($value instanceof Expression) {
            return '(' . $value->value . ')';
        }

        if ($value === true) {
            return '1';
        }

        if ($value === false) {
            return '0';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_string($value)) {
            return $this->quoteString($value);
        }

        return $this->quoteString((string) json_encode($value));
    }

    /**
     * Quote a string as a SQL literal.
     *
     * Escapes single quotes per the SQL standard. Dialects with additional
     * escape characters (e.g. MySQL's backslash) override this.
     *
     * @param string $value The raw string value
     *
     * @return string
     */
    protected function quoteString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }
}
