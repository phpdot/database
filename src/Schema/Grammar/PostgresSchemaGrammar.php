<?php

declare(strict_types=1);

/**
 * PostgreSQL-specific schema grammar for DDL compilation.
 *
 * Uses double-quote identifier quoting, SERIAL/BIGSERIAL for auto-increment,
 * native BOOLEAN, JSONB, and PostgreSQL-specific ALTER TABLE syntax.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Schema\Grammar;

use PHPdot\Database\Exception\SchemaException;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\Database\Schema\ColumnDefinition;
use PHPdot\Database\Schema\IndexDefinition;
use PHPdot\Database\Schema\PolicyDefinition;
use PHPdot\Database\Schema\TriggerDefinition;

final class PostgresSchemaGrammar extends SchemaGrammar
{
    protected const string DRIVER = 'pgsql';

    /**
     * @var array<string, list<string>>
     */
    private const array PRIVILEGES = [
        'table' => ['ALL', 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'],
        'tables' => ['ALL', 'SELECT', 'INSERT', 'UPDATE', 'DELETE', 'TRUNCATE', 'REFERENCES', 'TRIGGER'],
        'sequence' => ['ALL', 'USAGE', 'SELECT', 'UPDATE'],
        'function' => ['ALL', 'EXECUTE'],
        'schema' => ['ALL', 'USAGE', 'CREATE'],
    ];

    /**
     * Wrap a column name in double quotes (PostgreSQL quoting).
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

        return '"' . str_replace('"', '""', $column) . '"';
    }

    /**
     * @inheritDoc
     */
    protected function wrapKey(string|Expression $key): string
    {
        return is_string($key) ? $this->wrapColumn($key) : '(' . $key->value . ')';
    }

    /**
     * @inheritDoc
     */
    public function compileCreateSchema(string $schema): string
    {
        return 'CREATE SCHEMA ' . $this->wrapColumn($schema);
    }

    /**
     * @inheritDoc
     */
    public function compileDropSchema(string $schema, bool $ifExists, bool $cascade): string
    {
        return 'DROP SCHEMA ' . ($ifExists ? 'IF EXISTS ' : '') . $this->wrapColumn($schema) . ($cascade ? ' CASCADE' : ' RESTRICT');
    }

    /**
     * @inheritDoc
     */
    public function compileAfterCreate(Blueprint $blueprint): array
    {
        $statements = $this->compileComments($blueprint);

        foreach ($blueprint->getCommands() as $command) {
            array_push($statements, ...$this->compileCommand($command, $blueprint->getTable()));
        }

        return $statements;
    }

    /**
     * The COMMENT ON statements for the table's comment and its columns' comments.
     *
     * @return list<string>
     */
    private function compileComments(Blueprint $blueprint): array
    {
        $table = $this->wrapTable($blueprint->getTable());
        $statements = [];

        if ($blueprint->getTableComment() !== '') {
            $statements[] = 'COMMENT ON TABLE ' . $table . ' IS ' . $this->quoteString($blueprint->getTableComment());
        }

        foreach ($blueprint->getColumns() as $column) {
            $name = $column->getAttribute('name');
            $comment = $column->getAttribute('comment');

            if (is_string($name) && is_string($comment) && $comment !== '') {
                $statements[] = 'COMMENT ON COLUMN ' . $table . '.' . $this->wrapColumn($name) . ' IS ' . $this->quoteString($comment);
            }
        }

        return $statements;
    }

    /**
     * @inheritDoc
     */
    public function compileCreateFunction(string $name, string $body, string $returns, string $language, string $arguments, bool $securityDefiner = false, string $searchPath = '', string $volatility = ''): string
    {
        $tag = '$fn$';

        if (str_contains($body, $tag)) {
            throw SchemaException::incomplete('Function ' . $name, 'its body may not contain ' . $tag);
        }

        if ($volatility !== '' && !in_array(strtoupper($volatility), ['VOLATILE', 'STABLE', 'IMMUTABLE'], true)) {
            throw SchemaException::incomplete('Function ' . $name, 'it is volatile, stable or immutable');
        }

        if ($searchPath !== '' && preg_match('/^[A-Za-z0-9_$", ]+$/', $searchPath) !== 1) {
            throw SchemaException::incomplete('Function ' . $name, 'its search_path is a list of schema names');
        }

        return 'CREATE OR REPLACE FUNCTION ' . $this->wrapQualified($name) . '(' . $arguments . ') RETURNS ' . $returns
            . ' LANGUAGE ' . $language
            . ($volatility === '' ? '' : ' ' . strtoupper($volatility))
            . ($securityDefiner ? ' SECURITY DEFINER' : '')
            . ($searchPath === '' ? '' : ' SET search_path = ' . $searchPath)
            . ' AS ' . $tag . "\n" . $body . "\n" . $tag;
    }

    /**
     * @inheritDoc
     */
    public function compileDropFunction(string $name, string $arguments, bool $ifExists): string
    {
        return 'DROP FUNCTION ' . ($ifExists ? 'IF EXISTS ' : '') . $this->wrapQualified($name) . '(' . $arguments . ')';
    }

    /**
     * @inheritDoc
     */
    public function compileFunctionOwner(string $name, string $arguments, string $role): string
    {
        return 'ALTER FUNCTION ' . $this->wrapQualified($name) . '(' . $arguments . ') OWNER TO ' . $this->wrapColumn($role);
    }

    /**
     * @inheritDoc
     */
    public function compileCreatePartition(string $partition, string $of, string|int $from, string|int $to): string
    {
        return 'CREATE TABLE ' . $this->wrapTable($partition) . ' PARTITION OF ' . $this->wrapTable($of)
            . ' FOR VALUES FROM (' . $this->getDefaultValue($from) . ') TO (' . $this->getDefaultValue($to) . ')';
    }

    /**
     * @inheritDoc
     */
    public function compileCreateHashPartition(string $partition, string $of, int $modulus, int $remainder): string
    {
        if ($modulus < 1 || $remainder < 0 || $remainder >= $modulus) {
            throw SchemaException::incomplete('Partition ' . $partition, 'its remainder is from 0 to one below the number of partitions');
        }

        return 'CREATE TABLE ' . $this->wrapTable($partition) . ' PARTITION OF ' . $this->wrapTable($of)
            . ' FOR VALUES WITH (MODULUS ' . $modulus . ', REMAINDER ' . $remainder . ')';
    }

    /**
     * How a blueprint asked to be partitioned (RANGE or HASH) and by which columns, or nothing.
     *
     * @return array{}|array{string, list<string>}
     */
    private function partitionColumns(Blueprint $blueprint): array
    {
        foreach ($blueprint->getCommands() as $command) {
            if ($command['type'] === 'partitionByRange' || $command['type'] === 'partitionByHash') {
                $columns = array_values(array_filter(is_array($command['data']['columns'] ?? null) ? $command['data']['columns'] : [], is_string(...)));

                return $columns === [] ? [] : [$command['type'] === 'partitionByHash' ? 'HASH' : 'RANGE', $columns];
            }
        }

        return [];
    }

    /**
     * @inheritDoc
     */
    public function compileGrant(string $kind, string $name, array $privileges, array $roles, bool $revoke, array $columns = [], string $arguments = ''): string
    {
        $privileges = $this->privileges($kind, $privileges, 'A grant on ' . $name);

        if ($columns !== []) {
            if ($kind !== 'table' || array_diff($privileges, ['SELECT', 'INSERT', 'UPDATE', 'REFERENCES']) !== []) {
                throw SchemaException::incomplete('A grant on ' . $name, 'only select, insert, update and references on a table reach named columns');
            }

            $reach = ' (' . implode(', ', array_map(fn(string $column): string => $this->wrapColumn($column), $columns)) . ')';
            $privileges = array_map(static fn(string $privilege): string => $privilege . $reach, $privileges);
        }

        $on = match ($kind) {
            'table' => 'TABLE ' . $this->wrapTable($name),
            'tables' => 'ALL TABLES IN SCHEMA ' . $this->wrapColumn($name),
            'sequence' => 'SEQUENCE ' . $this->wrapTable($name),
            'function' => 'FUNCTION ' . $this->wrapQualified($name) . '(' . $arguments . ')',
            default => 'SCHEMA ' . $this->wrapColumn($name),
        };

        return ($revoke ? 'REVOKE ' : 'GRANT ') . implode(', ', $privileges) . ' ON ' . $on . ($revoke ? ' FROM ' : ' TO ') . $this->roles($roles, 'A grant on ' . $name);
    }

    /**
     * @inheritDoc
     */
    public function compileDefaultPrivileges(string $kind, string $schema, array $privileges, array $roles, bool $revoke, string|null $creator): string
    {
        $what = 'Default privileges in ' . $schema;
        $one = ['tables' => 'table', 'sequences' => 'sequence', 'functions' => 'function'][$kind] ?? null;

        if ($one === null) {
            throw SchemaException::incomplete($what, 'they are on tables, sequences or functions');
        }

        return 'ALTER DEFAULT PRIVILEGES' . ($creator === null ? '' : ' FOR ROLE ' . $this->wrapColumn($creator)) . ' IN SCHEMA ' . $this->wrapColumn($schema)
            . ($revoke ? ' REVOKE ' : ' GRANT ') . implode(', ', $this->privileges($one, $privileges, $what)) . ' ON ' . strtoupper($kind)
            . ($revoke ? ' FROM ' : ' TO ') . $this->roles($roles, $what);
    }

    /**
     * @param list<string> $privileges
     *
     * @throws SchemaException When the kind is unknown, or a privilege is not one of the kind's.
     *
     * @return list<string>
     */
    private function privileges(string $kind, array $privileges, string $what): array
    {
        $known = self::PRIVILEGES[$kind] ?? null;

        if ($known === null) {
            throw SchemaException::incomplete($what, 'it is on a table, every table of a schema, a sequence, a function or a schema');
        }

        $privileges = array_map(strtoupper(...), $privileges);

        if ($privileges === [] || array_diff($privileges, $known) !== []) {
            throw SchemaException::incomplete($what, 'its privileges are ' . strtolower(implode(', ', $known)));
        }

        return $privileges;
    }

    /**
     * @param list<string> $roles
     *
     * @throws SchemaException When no role is named.
     */
    private function roles(array $roles, string $what): string
    {
        if ($roles === []) {
            throw SchemaException::incomplete($what, 'name a role');
        }

        return implode(', ', array_map(fn(string $role): string => strtolower($role) === 'public' ? 'PUBLIC' : $this->wrapColumn($role), $roles));
    }

    /**
     * @throws SchemaException When the identity is not one the database knows.
     */
    private function compileReplicaIdentity(string $identity, string $wrappedTable): string
    {
        if (!in_array(strtoupper($identity), ['FULL', 'DEFAULT', 'NOTHING'], true)) {
            throw SchemaException::incomplete('A replica identity', 'it is full, default or nothing');
        }

        return 'ALTER TABLE ' . $wrappedTable . ' REPLICA IDENTITY ' . strtoupper($identity);
    }

    /**
     * @throws SchemaException When the policy names an unknown statement kind or says nothing about rows.
     */
    private function compilePolicy(mixed $policy, string $wrappedTable): string
    {
        if (!$policy instanceof PolicyDefinition) {
            throw SchemaException::incomplete('A policy', 'it has no definition');
        }

        if (!in_array($policy->getVerb(), ['ALL', 'SELECT', 'INSERT', 'UPDATE', 'DELETE'], true)) {
            throw SchemaException::incomplete('Policy ' . $policy->getName(), 'it is for select, insert, update, delete or all');
        }

        if ($policy->getUsing() === '' && $policy->getCheck() === '') {
            throw SchemaException::incomplete('Policy ' . $policy->getName(), 'say using() or withCheck()');
        }

        return 'CREATE POLICY ' . $this->wrapColumn($policy->getName()) . ' ON ' . $wrappedTable . ' FOR ' . $policy->getVerb()
            . ($policy->getRoles() === [] ? '' : ' TO ' . $this->roles($policy->getRoles(), 'Policy ' . $policy->getName()))
            . ($policy->getUsing() === '' ? '' : ' USING (' . $policy->getUsing() . ')')
            . ($policy->getCheck() === '' ? '' : ' WITH CHECK (' . $policy->getCheck() . ')');
    }

    /**
     * @throws SchemaException When the trigger was left without its timing, its events or its function.
     */
    private function compileTrigger(mixed $trigger, string $wrappedTable): string
    {
        if (!$trigger instanceof TriggerDefinition) {
            throw SchemaException::incomplete('A trigger', 'it has no definition');
        }

        $events = array_map(strtoupper(...), $trigger->getEvents());

        if ($trigger->getTiming() === '' || $events === [] || array_diff($events, ['INSERT', 'UPDATE', 'DELETE']) !== []) {
            throw SchemaException::incomplete('Trigger ' . $trigger->getName(), 'say before() or after() with insert, update or delete');
        }

        if ($trigger->getFunction() === '') {
            throw SchemaException::incomplete('Trigger ' . $trigger->getName(), 'say which function it executes');
        }

        return 'CREATE TRIGGER ' . $this->wrapColumn($trigger->getName()) . ' ' . $trigger->getTiming() . ' ' . implode(' OR ', $events)
            . ' ON ' . $wrappedTable
            . ($trigger->getNewTable() === '' && $trigger->getOldTable() === '' ? '' : ' REFERENCING'
                . ($trigger->getOldTable() === '' ? '' : ' OLD TABLE AS ' . $this->wrapColumn($trigger->getOldTable()))
                . ($trigger->getNewTable() === '' ? '' : ' NEW TABLE AS ' . $this->wrapColumn($trigger->getNewTable())))
            . ' FOR EACH ' . ($trigger->isForEachRow() ? 'ROW' : 'STATEMENT')
            . ($trigger->getCondition() === '' ? '' : ' WHEN (' . $trigger->getCondition() . ')')
            . ' EXECUTE FUNCTION ' . $this->wrapQualified($trigger->getFunction()) . '()';
    }

    /**
     * @param array<string, mixed> $data
     */
    private static function text(array $data, string $key): string
    {
        return is_string($data[$key] ?? null) ? $data[$key] : '';
    }

    /**
     * Compile a CREATE TABLE statement from a blueprint.
     *
     * @param Blueprint $blueprint The table blueprint
     */
    public function compileCreate(Blueprint $blueprint): string
    {
        $columns = [];
        foreach ($blueprint->getColumns() as $column) {
            $columns[] = $this->compileColumn($column);
        }

        $primaryColumns = [];
        foreach ($blueprint->getColumns() as $column) {
            if ($column->getAttribute('primary') === true) {
                /**
                 * @var string $colName
                 */
                $colName = $column->getAttribute('name', '');
                $primaryColumns[] = $colName;
            }
        }

        foreach ($blueprint->getIndexes() as $index) {
            if ($index->getType() === 'primary') {
                $columns[] = $this->compileIndex($index, $blueprint->getTable());
            }
        }

        if ($primaryColumns !== [] && !$this->hasExplicitPrimaryIndex($blueprint)) {
            $wrapped = implode(', ', array_map(fn(string $c): string => $this->wrapColumn($c), $primaryColumns));
            $columns[] = 'PRIMARY KEY (' . $wrapped . ')';
        }

        foreach ($blueprint->getForeignKeys() as $foreignKey) {
            $columns[] = $this->compileForeignKey($foreignKey, $blueprint->getTable());
        }

        $prefix = $blueprint->isTemporary() ? 'CREATE TEMPORARY TABLE' : 'CREATE TABLE';
        $sql = $prefix . ' ' . $this->wrapTable($blueprint->getTable()) . " (\n    "
            . implode(",\n    ", $columns)
            . "\n)";

        $partitioned = $this->partitionColumns($blueprint);

        if ($partitioned !== []) {
            $sql .= ' PARTITION BY ' . $partitioned[0] . ' (' . implode(', ', array_map(fn(string $c): string => $this->wrapColumn($c), $partitioned[1])) . ')';
        }

        return $sql;
    }

    /**
     * Emit non-primary indexes as standalone CREATE INDEX statements, since
     * PostgreSQL cannot declare them inline in CREATE TABLE.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @return list<string>
     */
    public function compileCreateIndexes(Blueprint $blueprint): array
    {
        return $this->buildStandaloneIndexes($blueprint);
    }

    /**
     * Compile a standalone index for PostgreSQL. Full-text indexes use a GIN
     * index over to_tsvector() (honouring the configured language), spatial
     * indexes use GIST, and a requested algorithm becomes a USING clause.
     *
     * @param string $type The index type
     * @param string|null $name Optional index name
     * @param string $table The unprefixed table name
     * @param list<string|Expression> $columns The indexed columns
     * @param IndexDefinition|null $index The source index, when available
     */
    protected function compileCreateIndexStatement(string $type, null|string $name, string $table, array $columns, null|IndexDefinition $index = null): string
    {
        $indexName = $name ?? $this->generateIndexName($table, $columns, $type);
        $wrappedTable = $this->wrapTable($table);
        $where = $index !== null && $index->getPredicate() !== '' ? ' WHERE (' . $index->getPredicate() . ')' : '';

        if ($type === 'fulltext') {
            $language = $index !== null && $index->getLanguage() !== '' ? $index->getLanguage() : 'english';
            $expression = implode(
                " || ' ' || ",
                array_map(fn(string|Expression $c): string => "coalesce(" . $this->wrapKey($c) . ", '')", $columns),
            );

            return 'CREATE INDEX ' . $this->wrapColumn($indexName) . ' ON ' . $wrappedTable
                . ' USING GIN (to_tsvector(' . $this->quoteString($language) . ', ' . $expression . '))' . $where;
        }

        if ($type === 'spatial') {
            $wrappedColumns = implode(', ', array_map($this->wrapKey(...), $columns));

            return 'CREATE INDEX ' . $this->wrapColumn($indexName) . ' ON ' . $wrappedTable
                . ' USING GIST (' . $wrappedColumns . ')' . $where;
        }

        $wrappedColumns = implode(', ', array_map($this->wrapKey(...), $columns));
        $unique = $type === 'unique' ? 'UNIQUE ' : '';
        $using = $index !== null && $index->getAlgorithm() !== '' ? ' USING ' . $index->getAlgorithm() : '';

        return 'CREATE ' . $unique . 'INDEX ' . $this->wrapColumn($indexName)
            . ' ON ' . $wrappedTable . $using . ' (' . $wrappedColumns . ')' . $where;
    }

    /**
     * The COMMENT ON INDEX that follows a commented index. An index lives in its table's schema.
     *
     * @param IndexDefinition $index The index
     * @param string $table The unprefixed table name
     * @param list<string|Expression> $columns The indexed columns
     *
     * @return list<string>
     */
    protected function compileIndexComment(IndexDefinition $index, string $table, array $columns): array
    {
        if ($index->getComment() === '') {
            return [];
        }

        $schema = $this->schemaOf($table);
        $name = $index->getName() ?? $this->generateIndexName($table, $columns, $index->getType());

        return ['COMMENT ON INDEX ' . ($schema === null ? '' : $this->wrapColumn($schema) . '.') . $this->wrapColumn($name) . ' IS ' . $this->quoteString($index->getComment())];
    }

    /**
     * Compile ALTER TABLE statements from a blueprint.
     *
     * @param Blueprint $blueprint The table blueprint
     *
     * @return list<string>
     */
    public function compileAlter(Blueprint $blueprint): array
    {
        if ($this->partitionColumns($blueprint) !== []) {
            throw SchemaException::incomplete('Partitioning ' . $blueprint->getTable(), 'a table is partitioned when it is created, not afterwards');
        }

        $statements = [];
        $table = $this->wrapTable($blueprint->getTable());

        foreach ($blueprint->getColumns() as $column) {
            /**
             * @var string $colName
             */
            $colName = $column->getAttribute('name', '');
            $wrapped = $this->wrapColumn($colName);

            if ($column->getAttribute('change') === true) {
                $statements[] = 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $wrapped
                    . ' TYPE ' . $this->compileColumnType($column);

                $statements[] = 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $wrapped
                    . ($column->getAttribute('nullable') === true ? ' DROP NOT NULL' : ' SET NOT NULL');

                if ($column->getAttribute('useCurrent') === true) {
                    $statements[] = 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $wrapped . ' SET DEFAULT CURRENT_TIMESTAMP';
                } elseif (array_key_exists('default', $column->getAttributes())) {
                    $statements[] = 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $wrapped
                        . ' SET DEFAULT ' . $this->compileDefault($column);
                } else {
                    $statements[] = 'ALTER TABLE ' . $table . ' ALTER COLUMN ' . $wrapped . ' DROP DEFAULT';
                }
            } else {
                $statements[] = 'ALTER TABLE ' . $table . ' ADD COLUMN ' . $this->compileColumn($column);

                if ($column->getAttribute('unique') === true) {
                    $name = $this->generateIndexName($blueprint->getTable(), [$colName], 'unique');
                    $statements[] = 'CREATE UNIQUE INDEX ' . $this->wrapColumn($name) . ' ON ' . $table . ' (' . $wrapped . ')';
                }

                if ($column->getAttribute('index') === true) {
                    $name = $this->generateIndexName($blueprint->getTable(), [$colName], 'index');
                    $statements[] = 'CREATE INDEX ' . $this->wrapColumn($name) . ' ON ' . $table . ' (' . $wrapped . ')';
                }
            }
        }

        foreach ($blueprint->getIndexes() as $index) {
            $indexColumns = $index->getColumns();
            $columnList = is_array($indexColumns) ? $indexColumns : [$indexColumns];
            $wrappedColumns = implode(', ', array_map($this->wrapKey(...), $columnList));

            if ($index->getType() === 'primary') {
                $statements[] = 'ALTER TABLE ' . $table . ' ADD PRIMARY KEY (' . $wrappedColumns . ')';
            } else {
                $statements[] = $this->compileCreateIndexStatement($index->getType(), $index->getName(), $blueprint->getTable(), $columnList, $index);
                array_push($statements, ...$this->compileIndexComment($index, $blueprint->getTable(), $columnList));
            }
        }

        foreach ($blueprint->getForeignKeys() as $foreignKey) {
            $statements[] = 'ALTER TABLE ' . $table . ' ADD ' . $this->compileForeignKey($foreignKey, $blueprint->getTable());
        }

        array_push($statements, ...$this->compileComments($blueprint));

        foreach ($blueprint->getCommands() as $command) {
            $compiled = $this->compileCommand($command, $blueprint->getTable());
            foreach ($compiled as $stmt) {
                $statements[] = $stmt;
            }
        }

        return $statements;
    }

    /**
     * Compile a DROP TABLE statement.
     *
     * @param string $table The table name
     */
    public function compileDrop(string $table): string
    {
        return 'DROP TABLE ' . $this->wrapTable($table);
    }

    /**
     * Compile a DROP TABLE IF EXISTS statement.
     *
     * @param string $table The table name
     */
    public function compileDropIfExists(string $table): string
    {
        return 'DROP TABLE IF EXISTS ' . $this->wrapTable($table);
    }

    /**
     * Compile a RENAME TABLE statement.
     *
     * @param string $from The current table name
     * @param string $to The new table name
     */
    public function compileRename(string $from, string $to): string
    {
        return 'ALTER TABLE ' . $this->wrapTable($from) . ' RENAME TO ' . $this->wrapColumn($this->tablePrefix . $this->bare($to));
    }

    /**
     * Compile the SQL type for a column definition.
     *
     * @param ColumnDefinition $column The column definition
     */
    protected function compileColumnType(ColumnDefinition $column): string
    {
        /**
         * @var string $type
         */
        $type = $column->getAttribute('type', '');
        $isAutoIncrement = $column->getAttribute('autoIncrement') === true;

        return match ($type) {
            'bigInteger' => $isAutoIncrement ? 'BIGSERIAL' : 'BIGINT',
            'integer' => $isAutoIncrement ? 'SERIAL' : 'INTEGER',
            'mediumInteger' => $isAutoIncrement ? 'SERIAL' : 'INTEGER',
            'smallInteger' => $isAutoIncrement ? 'SMALLSERIAL' : 'SMALLINT',
            'tinyInteger' => $isAutoIncrement ? 'SMALLSERIAL' : 'SMALLINT',
            'float' => 'REAL',
            'double' => 'DOUBLE PRECISION',
            'decimal' => 'DECIMAL(' . $column->getIntAttribute('precision', 8) . ', ' . $column->getIntAttribute('scale', 2) . ')',
            'string' => 'VARCHAR(' . $column->getIntAttribute('length', 255) . ')',
            'char' => 'CHAR(' . $column->getIntAttribute('length', 255) . ')',
            'text', 'mediumText', 'longText' => 'TEXT',
            'boolean' => 'BOOLEAN',
            'date' => 'DATE',
            'dateTime' => $this->compileDateTimePrecision('TIMESTAMP', $column),
            'timestamp' => $this->compileDateTimePrecision('TIMESTAMP', $column),
            'timestampTz' => $this->compileDateTimePrecision('TIMESTAMPTZ', $column),
            'time' => $this->compileDateTimePrecision('TIME', $column),
            'year' => 'INTEGER',
            'binary' => 'BYTEA',
            'blob' => 'BYTEA',
            'json' => 'JSON',
            'jsonb' => 'JSONB',
            'uuid' => 'UUID',
            'ipAddress' => 'INET',
            'macAddress' => 'MACADDR',
            'enum' => $this->compileEnumCheck($column),
            'set' => 'TEXT',
            default => strtoupper($type),
        };
    }

    /**
     * Compile column modifiers for PostgreSQL.
     *
     * @param ColumnDefinition $column The column definition
     */
    protected function compileColumnModifiers(ColumnDefinition $column): string
    {
        $sql = '';

        /**
         * @var string|null $virtualAs
         */
        $virtualAs = $column->getAttribute('virtualAs');
        /**
         * @var string|null $storedAs
         */
        $storedAs = $column->getAttribute('storedAs');

        if ($storedAs !== null) {
            $sql .= ' GENERATED ALWAYS AS (' . $storedAs . ') STORED';
        } elseif ($virtualAs !== null) {
            $sql .= ' GENERATED ALWAYS AS (' . $virtualAs . ') STORED';
        }

        if ($virtualAs === null && $storedAs === null) {
            if ($column->getAttribute('nullable') === true) {
                $sql .= ' NULL';
            } elseif ($column->getAttribute('autoIncrement') !== true) {
                $sql .= ' NOT NULL';
            }
        }

        if ($column->getAttribute('useCurrent') === true) {
            $sql .= ' DEFAULT CURRENT_TIMESTAMP';
        } elseif (array_key_exists('default', $column->getAttributes())) {
            $sql .= ' DEFAULT ' . $this->compileDefault($column);
        }

        return $sql;
    }

    /**
     * A column's default. PostgreSQL refuses 0 and 1 for a boolean column, so there they are written false and true.
     *
     * @param ColumnDefinition $column The column definition
     */
    private function compileDefault(ColumnDefinition $column): string
    {
        $default = $column->getAttribute('default');

        if ($column->getAttribute('type') === 'boolean' && in_array($default, [true, false, 0, 1], true)) {
            return (bool) $default ? 'true' : 'false';
        }

        return $this->getDefaultValue($default);
    }

    /**
     * Check if the blueprint has an explicit primary index.
     *
     * @param Blueprint $blueprint The blueprint to check
     *
     * @return bool
     */
    private function hasExplicitPrimaryIndex(Blueprint $blueprint): bool
    {
        foreach ($blueprint->getIndexes() as $index) {
            if ($index->getType() === 'primary') {
                return true;
            }
        }

        return false;
    }

    /**
     * Compile a datetime type with optional precision.
     *
     * @param string $type The base type
     * @param ColumnDefinition $column The column definition
     *
     * @return string
     */
    private function compileDateTimePrecision(string $type, ColumnDefinition $column): string
    {
        $precision = $column->getIntAttribute('precision', 0);

        if ($precision > 0) {
            return $type . '(' . $precision . ')';
        }

        return $type;
    }

    /**
     * Compile an ENUM type as VARCHAR with CHECK constraint.
     *
     * @param ColumnDefinition $column The column definition
     *
     * @return string
     */
    private function compileEnumCheck(ColumnDefinition $column): string
    {
        /**
         * @var list<string> $allowed
         */
        $allowed = $column->getAttribute('allowed', []);
        /**
         * @var string $name
         */
        $name = $column->getAttribute('name', '');

        $values = implode(', ', array_map(
            static fn(string $v): string => "'" . str_replace("'", "''", $v) . "'",
            $allowed,
        ));

        return 'VARCHAR(255) CHECK (' . $this->wrapColumn($name) . ' IN (' . $values . '))';
    }

    /**
     * Compile a DDL command.
     *
     * @param array{type: string, data: array<string, mixed>} $command The command
     * @param string $table The table name
     *
     * @return list<string>
     */
    private function compileCommand(array $command, string $table): array
    {
        $wrappedTable = $this->wrapTable($table);

        return match ($command['type']) {
            'dropColumn' => $this->compileDropColumns($wrappedTable, $command['data']),
            'renameColumn' => $this->compileRenameColumn($wrappedTable, $command['data']),
            'dropIndex', 'dropUnique' => $this->compileDropIndexPg($command['data'], $table),
            'dropPrimary' => ['ALTER TABLE ' . $wrappedTable . ' DROP CONSTRAINT ' . $this->wrapColumn($this->tablePrefix . $this->bare($table) . '_pkey')],
            'dropForeign' => $this->compileDropForeignPg($wrappedTable, $command['data']),
            'check' => ['ALTER TABLE ' . $wrappedTable . ' ADD CONSTRAINT ' . $this->wrapColumn(self::text($command['data'], 'name')) . ' CHECK (' . self::text($command['data'], 'expression') . ')'],
            'trigger' => [$this->compileTrigger($command['data']['trigger'] ?? null, $wrappedTable)],
            'dropTrigger' => ['DROP TRIGGER ' . $this->wrapColumn(self::text($command['data'], 'name')) . ' ON ' . $wrappedTable],
            'replicaIdentity' => [$this->compileReplicaIdentity(self::text($command['data'], 'identity'), $wrappedTable)],
            'rowSecurity' => ['ALTER TABLE ' . $wrappedTable . ' ' . self::text($command['data'], 'action') . ' ROW LEVEL SECURITY'],
            'policy' => [$this->compilePolicy($command['data']['policy'] ?? null, $wrappedTable)],
            'dropPolicy' => ['DROP POLICY ' . $this->wrapColumn(self::text($command['data'], 'name')) . ' ON ' . $wrappedTable],
            'dropCheck' => ['ALTER TABLE ' . $wrappedTable . ' DROP CONSTRAINT ' . $this->wrapColumn(self::text($command['data'], 'name'))],
            default => [],
        };
    }

    /**
     * Compile DROP COLUMN statements.
     *
     * @param string $wrappedTable The quoted table name
     * @param array<string, mixed> $data The command data
     *
     * @return list<string>
     */
    private function compileDropColumns(string $wrappedTable, array $data): array
    {
        /**
         * @var list<string> $columns
         */
        $columns = $data['columns'] ?? [];
        $parts = array_map(fn(string $c): string => 'DROP COLUMN ' . $this->wrapColumn($c), $columns);

        if ($parts === []) {
            return [];
        }

        return ['ALTER TABLE ' . $wrappedTable . ' ' . implode(', ', $parts)];
    }

    /**
     * Compile a RENAME COLUMN statement.
     *
     * @param string $wrappedTable The quoted table name
     * @param array<string, mixed> $data The command data
     *
     * @return list<string>
     */
    private function compileRenameColumn(string $wrappedTable, array $data): array
    {
        /**
         * @var string $from
         */
        $from = $data['from'] ?? '';
        /**
         * @var string $to
         */
        $to = $data['to'] ?? '';

        return ['ALTER TABLE ' . $wrappedTable . ' RENAME COLUMN ' . $this->wrapColumn($from) . ' TO ' . $this->wrapColumn($to)];
    }

    /**
     * Compile a DROP INDEX statement for PostgreSQL.
     *
     * @param array<string, mixed> $data The command data
     * @param string $table The table the index is on: an index lives in its table's schema
     *
     * @return list<string>
     */
    private function compileDropIndexPg(array $data, string $table): array
    {
        /**
         * @var string $name
         */
        $name = $data['name'] ?? '';

        $schema = $this->schemaOf($table);

        return ['DROP INDEX ' . ($schema === null ? '' : $this->wrapColumn($schema) . '.') . $this->wrapColumn($name)];
    }

    /**
     * Compile a DROP CONSTRAINT (foreign key) statement for PostgreSQL.
     *
     * @param string $wrappedTable The quoted table name
     * @param array<string, mixed> $data The command data
     *
     * @return list<string>
     */
    private function compileDropForeignPg(string $wrappedTable, array $data): array
    {
        /**
         * @var string $name
         */
        $name = $data['name'] ?? '';

        return ['ALTER TABLE ' . $wrappedTable . ' DROP CONSTRAINT ' . $this->wrapColumn($name)];
    }
}
