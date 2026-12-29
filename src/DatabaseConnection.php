<?php

declare(strict_types=1);

/**
 * Database connection wrapper around Doctrine DBAL.
 *
 * Provides lazy connection, automatic reconnection with exponential backoff,
 * query logging, transaction management with deadlock retry, and raw query methods.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database;

use Closure;
use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\Connection as DbalConnection;
use Doctrine\DBAL\Driver\Exception as DbalDriverException;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception as DbalException;
use Doctrine\DBAL\Exception\ConnectionException as DbalConnectionException;
use Doctrine\DBAL\Exception\RetryableException as DbalRetryableException;
use Doctrine\DBAL\ParameterType;
use PDO;
use PHPdot\Contracts\Database\AfterCommitInterface;
use PHPdot\Contracts\Database\TransactionInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Database\Connection\ConnectionConfig;
use PHPdot\Database\Connection\Postgres\Statements\KeepsStatements;
use PHPdot\Database\Exception\AfterCommitException;
use PHPdot\Database\Exception\ConnectionException;
use PHPdot\Database\Exception\DatabaseException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Query\Builder;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Query\Grammar\Grammar;
use PHPdot\Database\Query\Grammar\MySqlGrammar;
use PHPdot\Database\Query\Grammar\PostgresGrammar;
use PHPdot\Database\Query\Grammar\SqliteGrammar;
use PHPdot\Database\Result\ResultSet;
use PHPdot\Database\Schema\Grammar\MySqlSchemaGrammar;
use PHPdot\Database\Schema\Grammar\PostgresSchemaGrammar;
use PHPdot\Database\Schema\Grammar\SqliteSchemaGrammar;
use PHPdot\Database\Schema\SchemaBuilder;
use Throwable;

final class DatabaseConnection implements TransactionInterface, AfterCommitInterface
{
    /**
     * Work waiting for a commit, by the transaction level it was asked at.
     *
     * @var array<int, list<Closure(): void>>
     */
    private array $afterCommit = [];

    private DbalConnection $dbal;

    private bool $connected = false;

    /**
     * Whether the connection was lost and not connected again: whatever was asked inside it never commits.
     */
    private bool $lost = false;

    private null|DbalConnection $readDbal = null;

    private bool $readConnected = false;

    /**
     * The session settings the borrower made with setting(), by name: applied to every socket this connection opens,
     * and forgotten by reset().
     *
     * @var array<string, string>
     */
    private array $settings = [];

    /**
     * The values withSettings() set for the transaction it runs in, one layer per call still running: a rollback to a
     * savepoint sets them again over the session's, so the work keeps running as the person it named.
     *
     * @var list<array<string, string>>
     */
    private array $localSettings = [];

    /**
     * The settings each socket holds now, by name: what setting() recorded and this does not yet show is sent, in one
     * round trip, before the next statement on that socket.
     *
     * @var array<string, string>
     */
    private array $writeApplied = [];

    /**
     * @var array<string, string>
     */
    private array $readApplied = [];

    /**
     * A setting was sent inside a transaction: its rollback may undo it, so the socket's settings are sent again.
     */
    private bool $appliedInTransaction = false;

    /**
     * Whether anything was sent since the last reset(): a connection nothing was sent on has nothing to clean.
     */
    private bool $used = false;

    /**
     * The client encoding the replica socket was opened with, set again after its session is cleared.
     */
    private mixed $readCharset = null;

    private bool $recordsModified = false;

    private bool $forceWriteForNextRead = false;

    private bool $queryLogEnabled = false;

    private int $queryLogMaxEntries = 0;

    private bool $pretending = false;

    /**
     * @var list<string>
     */
    private array $pretendQueries = [];

    /**
     * @var list<array{query: string, bindings: array<int<0, max>|string, mixed>, time: float}>
     */
    private array $queryLog = [];

    private readonly Grammar $grammar;

    /**
     * Open a lazy connection for the given driver configuration.
     *
     * @param ConnectionConfig $config Database configuration
     * @param TracerInterface|null $tracer Where queries, slow queries and an unreachable replica are logged; null logs nothing
     */
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly null|TracerInterface $tracer = null,
    ) {
        $this->grammar = $this->createGrammar();
    }

    /**
     * Create the underlying DBAL connection lazily.
     *
     * @throws ConnectionException When the driver is unsupported or connection fails
     *
     * @return void
     */
    private function connect(): void
    {
        try {
            $this->dbal = DriverManager::getConnection($this->config->dbalParams(), $this->dbalConfiguration());
            $this->dbal->getNativeConnection();

            if ($this->config->driver() === 'sqlite') {
                $this->dbal->executeStatement('PRAGMA foreign_keys = ON');
            }

            /**
             * A new socket is a new server session holding no setting: the borrower's are sent again before the next
             * statement, so a reconnect retries a statement as the same person.
             */
            $this->writeApplied = [];
            $this->appliedInTransaction = false;
            $this->connected = true;
            $this->lost = false;
        } catch (DbalException $e) {
            throw ConnectionException::connectionFailed(
                $this->config->driver(),
                $this->config->database(),
                $e->getMessage(),
            );
        }
    }

    /**
     * On PostgreSQL a connection keeps the statements it prepares, unless told to keep none.
     *
     * @return Configuration
     */
    private function dbalConfiguration(): Configuration
    {
        $configuration = new Configuration();
        $kept = $this->config->options()->keptStatements;

        return $this->config->driver() === 'pgsql' && $kept > 0 ? $configuration->setMiddlewares([new KeepsStatements($kept)]) : $configuration;
    }

    /**
     * Ensure the connection is alive, connecting or reconnecting as needed.
     *
     * @throws ConnectionException When unable to establish a connection
     *
     * @return void
     */
    public function ensureConnected(): void
    {
        if (!$this->connected) {
            $this->connect();
        }
    }

    /**
     * Reconnect with exponential backoff.
     *
     * @throws ConnectionException When all retry attempts are exhausted
     *
     * @return void
     */
    public function reconnect(): void
    {
        $recordsModified = $this->recordsModified;
        $this->close();

        $lastError = '';

        for ($attempt = 1; $attempt <= $this->config->options()->maxRetries; $attempt++) {
            try {
                $this->connect();
                $this->recordsModified = $recordsModified;

                return;
            } catch (Throwable $e) {
                $lastError = $e->getMessage();

                if ($attempt < $this->config->options()->maxRetries) {
                    usleep($this->config->options()->retryDelayMs * (2 ** ($attempt - 1)) * 1000);
                }
            }
        }

        throw ConnectionException::reconnectFailed($lastError);
    }

    /**
     * Close the connection.
     *
     * @return void
     */
    public function close(): void
    {
        if ($this->connected) {
            $this->dbal->close();
            $this->connected = false;
        }

        if ($this->readConnected && $this->readDbal !== null) {
            $this->readDbal->close();
        }

        $this->readDbal = null;
        $this->readConnected = false;
        $this->afterCommit = [];
        $this->recordsModified = false;
        $this->forceWriteForNextRead = false;
    }

    /**
     * Reset per-borrow state so the connection can be safely reused by the next
     * coroutine that borrows it from a pool.
     *
     * Rolls back any transaction left open, through this class or by a raw
     * `BEGIN` (it would otherwise leak into and be committed by the next
     * borrower), clears what the borrower set on the database session (see
     * cleanSession()), clears read/write-split stickiness and the force-write
     * flag, and flushes/disables the query log (so one request's SQL and bound
     * values never leak into another's, and the buffer cannot grow unbounded).
     * Unlike close(), the primary socket stays open; only a replica socket that
     * could not be cleaned is closed.
     *
     * The server is touched only when the socket is still there. Rolling back
     * a connection already known lost would write into a dead socket (the
     * transaction died with it), and that write is what surfaces as "Send of N
     * bytes failed with errno=32 Broken pipe", a PHP diagnostic no catch can
     * hold.
     *
     * @return bool False when the connection is lost or could not be cleaned: it must not be reused
     */
    public function reset(): bool
    {
        $this->settings = [];
        $this->localSettings = [];

        /**
         * Nothing sent since the last reset: the session is as clean as it was, with no round trip to prove it.
         */
        $cleaned = $this->connected && (!$this->used || $this->cleaned());

        $this->used = false;
        $this->writeApplied = [];
        $this->readApplied = [];
        $this->appliedInTransaction = false;

        $this->afterCommit = [];
        $this->recordsModified = false;
        $this->forceWriteForNextRead = false;
        $this->queryLogEnabled = false;
        $this->queryLog = [];

        return $cleaned;
    }

    /**
     * Roll back and clear the session on the primary socket, then on the
     * replica's when one is open. A replica that cannot be cleaned is dropped,
     * so the next read opens a fresh one, and does not fail the primary.
     *
     * @return bool
     */
    private function cleaned(): bool
    {
        try {
            while ($this->transactionLevel() > 0) {
                $this->rollBack();
            }

            $this->cleanSession($this->dbal, $this->config->dbalParams()['charset'] ?? null);
        } catch (Throwable) {
            return false;
        }

        if ($this->readConnected && $this->readDbal !== null) {
            try {
                $this->cleanSession($this->readDbal, $this->readCharset);
            } catch (Throwable) {
                try {
                    $this->readDbal->close();
                } catch (Throwable) {
                }

                $this->readDbal = null;
                $this->readConnected = false;
            }
        }

        return true;
    }

    /**
     * Undo what a borrower left on one database session, by driver.
     *
     * A transaction this class never saw (a raw `BEGIN`) is rolled back first:
     * the driver asks the server, so it is seen where the transaction level
     * is not, and a setting cleared inside it would come back on its rollback.
     *
     * - PostgreSQL: `SET SESSION AUTHORIZATION DEFAULT` (a `SET ROLE` survives
     *   `RESET ALL`, and row security reads the role), then `RESET ALL`: every
     *   setting a borrower changed with `SET` or `set_config(..., false)`,
     *   whatever its name, goes back to the value the session started with.
     *   Not `DISCARD ALL`: that also drops the prepared statements the
     *   connection keeps, and temporary tables. The client encoding is set again afterwards: the driver sets
     *   it with `SET NAMES` after connecting, which `RESET ALL` undoes.
     * - SQLite: `PRAGMA foreign_keys = ON` again, the one setting connect()
     *   makes. Other pragmas, attached databases and temporary tables can
     *   leak; SQLite has no reset for them, and a pool of SQLite connections
     *   is a test or single-process setup.
     * - MySQL: nothing more. A borrower can leak session variables (`SET
     *   SESSION`, `SET @name`), temporary tables, `LOCK TABLES` and named
     *   locks; the mainstream clear is the protocol's COM_RESET_CONNECTION,
     *   which PDO does not expose, and no single statement does the same.
     *
     * @param DbalConnection $dbal The socket to clean
     * @param mixed $charset The client encoding the socket was opened with, null when none was set
     *
     * @throws Throwable When the server refuses or the socket is lost
     *
     * @return void
     */
    private function cleanSession(DbalConnection $dbal, mixed $charset): void
    {
        $native = $dbal->getNativeConnection();

        if ($native instanceof PDO && $native->inTransaction()) {
            $native->rollBack();
        }

        match ($this->config->driver()) {
            'pgsql' => $dbal->executeStatement(
                'SET SESSION AUTHORIZATION DEFAULT; RESET ALL'
                . (is_string($charset) && $charset !== '' ? '; SET NAMES ' . $dbal->quote($charset) : ''),
            ),
            'sqlite' => $dbal->executeStatement('PRAGMA foreign_keys = ON'),
            default => 0,
        };
    }

    /**
     * Record that the connection is gone, without touching the socket.
     *
     * Called on the paths where a lost connection is detected but deliberately
     * NOT re-established — inside a transaction, where retrying would commit a
     * partial write outside it. Without this the object goes on claiming to be
     * connected: `ping()` writes `SELECT 1` into a dead socket (the broken-pipe
     * notice), and a pool re-pools a corpse. Flipping the flag instead makes
     * the connection tell the truth about itself — `ping()` answers false with
     * no I/O, a pool discards it and refills, and the next use reconnects.
     * `close()` is not used here: it would write to the same dead socket.
     *
     * @return void
     */
    private function markLost(): void
    {
        $this->connected = false;
        $this->lost = true;
        $this->afterCommit = [];
    }

    /**
     * Check if the connection is alive.
     *
     * @return bool
     */
    public function ping(): bool
    {
        if (!$this->connected) {
            return false;
        }

        try {
            $this->dbal->executeQuery('SELECT 1');

            return true;
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Check if the connection is currently established.
     *
     * @return bool
     */
    public function isConnected(): bool
    {
        return $this->connected;
    }

    /**
     * Execute a SELECT query and return a ResultSet.
     *
     * @param string $sql The SQL query
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     *
     * @throws QueryException When the query fails
     *
     * @return ResultSet
     */
    public function select(string $sql, array $bindings = []): ResultSet
    {
        $start = microtime(true);

        try {
            /**
             * @var ResultSet
             */
            return $this->runOnRead(function (DbalConnection $conn) use ($sql, $bindings, $start): ResultSet {
                $result = $conn->executeQuery($sql, $bindings, $this->paramTypes($bindings));
                /**
                 * @var list<array<string, mixed>> $rows
                 */
                $rows = $result->fetchAllAssociative();
                $time = (microtime(true) - $start) * 1000;
                $this->logQuery($sql, $bindings, $time, count($rows));

                return new ResultSet($rows);
            });
        } catch (DbalException $e) {
            throw QueryException::executionFailed($sql, $bindings, $e->getMessage(), $e);
        }
    }

    /**
     * Execute a SELECT query and return the first row.
     *
     * @param string $sql The SQL query
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     *
     * @throws QueryException When the query fails
     *
     * @return array<string, mixed>|null
     */
    public function selectOne(string $sql, array $bindings = []): null|array
    {
        return $this->select($sql, $bindings)->first();
    }

    /**
     * Execute an INSERT statement and return true on success.
     *
     * @param string $sql The SQL statement
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     *
     * @throws QueryException When the statement fails
     *
     * @return bool
     */
    public function insert(string $sql, array $bindings = []): bool
    {
        return $this->affectingStatement($sql, $bindings) >= 0;
    }

    /**
     * Execute an UPDATE statement and return the number of affected rows.
     *
     * @param string $sql The SQL statement
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     *
     * @throws QueryException When the statement fails
     *
     * @return int
     */
    public function update(string $sql, array $bindings = []): int
    {
        return $this->affectingStatement($sql, $bindings);
    }

    /**
     * Execute a DELETE statement and return the number of affected rows.
     *
     * @param string $sql The SQL statement
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     *
     * @throws QueryException When the statement fails
     *
     * @return int
     */
    public function delete(string $sql, array $bindings = []): int
    {
        return $this->affectingStatement($sql, $bindings);
    }

    /**
     * Execute a generic SQL statement that returns true/false.
     *
     * @param string $sql The SQL statement
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     *
     * @throws QueryException When the statement fails
     *
     * @return bool
     */
    public function statement(string $sql, array $bindings = []): bool
    {
        if ($this->pretending) {
            $this->pretendQueries[] = $sql;

            return true;
        }

        $start = microtime(true);

        try {
            /**
             * @var bool
             */
            return $this->runOnWrite(function (DbalConnection $conn) use ($sql, $bindings, $start): bool {
                $rows = $conn->executeStatement($sql, $bindings, $this->paramTypes($bindings));
                $time = (microtime(true) - $start) * 1000;
                $this->logQuery($sql, $bindings, $time, (int) $rows);

                return true;
            });
        } catch (DbalException $e) {
            throw QueryException::executionFailed($sql, $bindings, $e->getMessage(), $e);
        }
    }

    /**
     * Execute a SQL statement and return the number of affected rows.
     *
     * @param string $sql The SQL statement
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     *
     * @throws QueryException When the statement fails
     *
     * @return int
     */
    public function affectingStatement(string $sql, array $bindings = []): int
    {
        if ($this->pretending) {
            $this->pretendQueries[] = $sql;

            return 0;
        }

        $start = microtime(true);

        try {
            /**
             * @var int
             */
            return $this->runOnWrite(function (DbalConnection $conn) use ($sql, $bindings, $start): int {
                $affected = $conn->executeStatement($sql, $bindings, $this->paramTypes($bindings));
                $time = (microtime(true) - $start) * 1000;
                $this->logQuery($sql, $bindings, $time, (int) $affected);

                return (int) $affected;
            });
        } catch (DbalException $e) {
            throw QueryException::executionFailed($sql, $bindings, $e->getMessage(), $e);
        }
    }

    /**
     * Execute a raw, unprepared SQL statement.
     *
     * WARNING: This method does NOT use parameter binding. Do NOT pass user input.
     *
     * @param string $sql The raw SQL statement
     *
     * @throws QueryException When the statement fails
     *
     * @return bool
     */
    public function unprepared(string $sql): bool
    {
        if ($this->pretending) {
            $this->pretendQueries[] = $sql;

            return true;
        }

        $start = microtime(true);

        try {
            /**
             * @var bool
             */
            return $this->runOnWrite(function (DbalConnection $conn) use ($sql, $start): bool {
                $rows = $conn->executeStatement($sql);
                $time = (microtime(true) - $start) * 1000;
                $this->logQuery($sql, [], $time, (int) $rows);

                return true;
            });
        } catch (DbalException $e) {
            throw QueryException::executionFailed($sql, [], $e->getMessage(), $e);
        }
    }

    /**
     * Execute an INSERT that yields a generated id, routed through the write path.
     *
     * Uses the RETURNING value when the compiled SQL provides one (Postgres,
     * SQLite); otherwise falls back to the driver's lastInsertId(). Running on
     * the write connection ensures read-after-write stickiness, reconnection,
     * and query logging all apply — unlike a raw PDO call.
     *
     * @param string $sql The compiled INSERT statement (possibly with RETURNING)
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     * @param string $sequence The generated column name (used to read RETURNING)
     *
     * @throws QueryException When the statement fails
     *
     * @return int
     */
    public function insertGetId(string $sql, array $bindings = [], string $sequence = 'id'): int
    {
        $id = $this->insertReturning($sql, $bindings, $sequence);

        return is_numeric($id) ? (int) $id : 0;
    }

    /**
     * Execute an INSERT and return the key it generated, as a string, so a text
     * key such as a UUID survives. MySQL has no RETURNING: only an auto-increment key comes back.
     *
     * @param string $sql The compiled INSERT statement (possibly with RETURNING)
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     * @param string $column The key column (used to read RETURNING)
     *
     * @throws QueryException When the statement fails
     *
     * @return string The key, or an empty string when none came back
     */
    public function insertGetKey(string $sql, array $bindings = [], string $column = 'id'): string
    {
        $key = $this->insertReturning($sql, $bindings, $column);

        return is_scalar($key) ? (string) $key : '';
    }

    /**
     * The shared body of insertGetId() and insertGetKey(): the write, its log, and the raw key.
     *
     * @param string $sql The compiled INSERT statement (possibly with RETURNING)
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     * @param string $sequence The generated column name (used to read RETURNING)
     *
     * @throws QueryException When the statement fails
     *
     * @return mixed The key the driver reported, or null when none was generated
     */
    private function insertReturning(string $sql, array $bindings, string $sequence): mixed
    {
        if ($this->pretending) {
            $this->pretendQueries[] = $sql;

            return null;
        }

        $start = microtime(true);

        try {
            return $this->runOnWrite(function (DbalConnection $conn) use ($sql, $bindings, $sequence, $start): mixed {
                if (stripos($sql, ' returning ') !== false) {
                    $row = $conn->executeQuery($sql, $bindings, $this->paramTypes($bindings))->fetchAssociative();
                    $id = is_array($row)
                        ? (array_key_exists($sequence, $row) ? $row[$sequence] : reset($row))
                        : null;
                } else {
                    $conn->executeStatement($sql, $bindings, $this->paramTypes($bindings));
                    $native = $conn->getNativeConnection();
                    $generated = $native instanceof PDO ? $native->lastInsertId() : false;
                    $id = is_string($generated) && $generated !== '' && $generated !== '0' ? $generated : null;
                }

                $time = (microtime(true) - $start) * 1000;
                $this->logQuery($sql, $bindings, $time, 1);

                return $id;
            });
        } catch (DbalException $e) {
            throw QueryException::executionFailed($sql, $bindings, $e->getMessage(), $e);
        }
    }

    /**
     * Execute a callback within a transaction, with optional deadlock retry.
     *
     * Deadlock retry only applies to a top-level transaction. When called
     * inside an existing transaction the callback runs in a savepoint, and a
     * deadlock rolls back the entire outer transaction, so retrying the inner
     * block would be unsound — maxRetries is forced to 1 in that case.
     *
     * @template T
     *
     * @param (\Closure(DatabaseConnection): T)|(\Closure(): T) $callback Given this connection; work that takes nothing is run as it is
     * @param int $maxRetries Maximum number of attempts (deadlock retry, top-level only)
     *
     * @throws \Throwable When the transaction fails after all retries
     *
     * @return T
     */
    public function transaction(Closure $callback, int $maxRetries = 1): mixed
    {
        if ($this->transactionLevel() > 0) {
            $maxRetries = 1;
        }

        for ($attempt = 1; $attempt <= $maxRetries; $attempt++) {
            $this->beginTransaction();
            $level = $this->transactionLevel();
            $committing = false;

            try {
                $result = $callback($this);
                $committing = true;
                $this->commit();

                return $result;
            } catch (Throwable $e) {
                if ($committing && $e instanceof AfterCommitException) {
                    throw $e;
                }

                /**
                 * A commit that failed has already ended its transaction: rolling it back again would only throw
                 * "no active transaction" over the error that ended it.
                 */
                if ($this->transactionLevel() === $level) {
                    $this->rollBack();
                }

                if ($this->isDeadlock($e) && $attempt < $maxRetries) {
                    usleep($this->config->options()->retryDelayMs * (2 ** ($attempt - 1)) * 1000);

                    continue;
                }

                throw $e;
            }
        }

        throw new DatabaseException('Transaction failed after max retries');
    }

    /**
     * Record a session setting for the rest of this borrow (PostgreSQL only). Nothing is sent now: before the next
     * statement on the write or the read socket, every value it does not hold yet goes in one round trip
     * (`set_config(name, value, false)`), and again after a reconnect. reset() forgets it.
     *
     * This is how row security learns who is asking. A custom setting is named `prefix.name` in plain words
     * (`app.user_id`); the value is bound, never written into the SQL.
     *
     * @param string $name The setting, `prefix.name`
     * @param string $value Its value; empty is how "nobody" is said
     *
     * @throws DatabaseException When the driver is not PostgreSQL or the name is not a plain `prefix.name`
     *
     * @return void
     */
    public function setting(string $name, string $value): void
    {
        $this->checkSettings([$name => $value]);
        $this->settings[$name] = $value;
    }

    /**
     * Ask one question that sets the session's settings itself (PostgreSQL only): a function that finds out who is asking
     * and calls `set_config(name, value, false)` with what it found, so the answer and the settings take one round trip.
     * What was recorded and not sent yet is not sent before it: the question is given those values and sets them too.
     *
     * The closure says from the row what the question set, for every setting it sets and whatever it answered: that is
     * recorded as setting() would and taken as sent, so a value it says and the function did not set is one this
     * connection believes in and the server does not have.
     *
     * @param string $sql The SQL query
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings
     * @param (Closure(array<string, mixed>|null): array<string, string>) $set What it set, from the row it answered; null when it answered none
     *
     * @throws DatabaseException When the driver is not PostgreSQL, a name is not a plain `prefix.name`, or inside withSettings(), whose values it would write over
     * @throws QueryException When the query fails
     *
     * @return array<string, mixed>|null
     */
    public function selectOneSetting(string $sql, array $bindings, Closure $set): array|null
    {
        $this->checkSettings([]);

        if ($this->localSettings !== []) {
            throw new DatabaseException('A question that sets the session\'s settings is not asked inside withSettings(), whose values it would write over.');
        }

        $start = microtime(true);

        try {
            /**
             * @var array<string, mixed>|null $row
             */
            $row = $this->runOnWrite(function (DbalConnection $conn) use ($sql, $bindings, $start): array|null {
                $rows = $conn->executeQuery($sql, $bindings, $this->paramTypes($bindings))->fetchAllAssociative();
                $this->logQuery($sql, $bindings, (microtime(true) - $start) * 1000, count($rows));

                return $rows[0] ?? null;
            }, false);
        } catch (DbalException $e) {
            throw QueryException::executionFailed($sql, $bindings, $e->getMessage(), $e);
        }

        $settings = $set($row);
        $this->checkSettings($settings);
        $this->settings = $settings + $this->settings;
        $this->writeApplied = $settings + $this->writeApplied;
        $this->appliedInTransaction = $this->appliedInTransaction || $this->transactionLevel() > 0;

        return $row;
    }

    /**
     * Run work with settings that last only for its transaction (PostgreSQL only): for work outside a request (the
     * change drain, queue workers, timers, a write made as another user). Opens a transaction, sets each with
     * `set_config(name, value, true)`, runs the work and commits; a throw rolls back, and the settings end with the
     * transaction either way. Inside an open transaction it opens no other: it sets the values for the work and gives
     * the ones before it back afterwards, so the rest of the outer transaction runs as it did.
     *
     * @template T
     *
     * @param array<string, string> $settings The settings, by `prefix.name`
     * @param (\Closure(DatabaseConnection): T)|(\Closure(): T) $work Given this connection; work that takes nothing is run as it is
     *
     * @throws DatabaseException When the driver is not PostgreSQL or a name is not a plain `prefix.name`
     * @throws \Throwable What the work throws, after the rollback
     *
     * @return T
     */
    public function withSettings(array $settings, Closure $work): mixed
    {
        $this->checkSettings($settings);

        if ($this->transactionLevel() === 0) {
            return $this->transaction(function () use ($settings, $work): mixed {
                $this->applySettings($this->dbal, $settings, true);
                $this->localSettings[] = $settings;

                try {
                    return $work($this);
                } finally {
                    array_pop($this->localSettings);
                }
            });
        }

        try {
            $this->sync($this->dbal);
        } catch (DbalException $e) {
            if ($this->isConnectionLost($e)) {
                $this->markLost();
            }

            throw $e;
        }

        $before = [];

        foreach (array_keys($settings) as $name) {
            $value = $this->dbal->fetchOne('SELECT current_setting(?, true)', [$name]);
            $before[$name] = is_string($value) ? $value : '';
        }

        $this->applySettings($this->dbal, $settings, true);
        $this->localSettings[] = $settings;

        try {
            $result = $work($this);
        } catch (Throwable $e) {
            array_pop($this->localSettings);

            /**
             * After a failed statement the outer transaction is aborted and refuses the restore; it rolls back as a
             * whole, settings with it, so the work's own error is the one that goes up.
             */
            try {
                $this->restoreLocal($before);
            } catch (Throwable) {
            }

            throw $e;
        }

        array_pop($this->localSettings);
        $this->restoreLocal($before);

        return $result;
    }

    /**
     * Start a new database transaction.
     *
     * @throws ConnectionException When the connection is not available
     *
     * @return void
     */
    public function beginTransaction(): void
    {
        $this->ensureConnected();

        try {
            /**
             * Pending settings go first, outside the transaction, so its rollback does not undo them.
             */
            $this->sync($this->dbal);
            $this->dbal->beginTransaction();
        } catch (DbalException $e) {
            throw ConnectionException::disconnected($e->getMessage());
        }
    }

    /**
     * Commit the active transaction.
     *
     * @throws QueryException When the database refuses the commit, typed as a statement's refusal is
     * @throws ConnectionException When the connection is lost
     *
     * @return void
     */
    public function commit(): void
    {
        $level = $this->transactionLevel();

        try {
            $this->dbal->commit();
        } catch (DbalException $e) {
            if ($level === 1) {
                $this->afterCommit = [];

                /**
                 * A failed commit is a rollback on the server: a setting sent inside the transaction is gone.
                 */
                if ($this->appliedInTransaction) {
                    $this->writeApplied = [];
                    $this->appliedInTransaction = false;
                }
            }

            /**
             * A commit the database refuses (a deferred constraint, a deferred trigger's raise) is thrown as the same
             * typed refusal a statement is; only a lost connection is a disconnection.
             */
            if ($this->isConnectionLost($e)) {
                throw ConnectionException::disconnected($e->getMessage());
            }

            throw QueryException::executionFailed('COMMIT', [], $e->getMessage(), $e);
        }

        if ($level > 1) {
            $this->afterCommit[$level - 1] = [...$this->afterCommit[$level - 1] ?? [], ...$this->afterCommit[$level] ?? []];
            unset($this->afterCommit[$level]);

            return;
        }

        $this->appliedInTransaction = false;
        $this->runAfterCommit();
    }

    /**
     * Run the work once what the caller writes is kept: after the outermost transaction commits, in the order it
     * was asked for; dropped when its transaction (or the savepoint it was asked in) rolls back; at once when no
     * transaction is open.
     *
     * @param Closure(): void $work
     *
     * @throws AfterCommitException When the work runs at once and throws
     * @throws ConnectionException When the connection is lost: whatever it was asked inside never commits
     *
     * @return void
     */
    public function afterCommit(Closure $work): void
    {
        if ($this->lost) {
            throw ConnectionException::disconnected('work after a commit was asked on a lost connection, where nothing commits');
        }

        $level = $this->transactionLevel();

        if ($level === 0) {
            $this->afterCommit = [1 => [$work]];
            $this->runAfterCommit();

            return;
        }

        $this->afterCommit[$level][] = $work;
    }

    /**
     * Roll back the active transaction.
     *
     * @throws ConnectionException When the rollback fails
     *
     * @return void
     */
    public function rollBack(): void
    {
        $level = $this->transactionLevel();

        try {
            $this->dbal->rollBack();
        } catch (DbalException $e) {
            throw ConnectionException::disconnected($e->getMessage());
        } finally {
            foreach (array_keys($this->afterCommit) as $waiting) {
                if ($waiting >= $level) {
                    unset($this->afterCommit[$waiting]);
                }
            }
        }

        /**
         * A session setting sent inside a transaction is undone when it, or the savepoint it was sent after, rolls
         * back: the socket's settings count as unsent. Inside withSettings() they are sent at once, its values over them.
         */
        if ($this->appliedInTransaction) {
            $this->writeApplied = [];
            $this->appliedInTransaction = $level > 1;
        }

        try {
            if ($level > 1 && $this->localSettings !== []) {
                $this->sync($this->dbal);
                $this->applySettings($this->dbal, array_merge(...$this->localSettings), true);
            }
        } catch (DbalException) {
            /**
             * The rollback itself went through: the error that caused it stays the one the caller sees, and the next
             * statement reconnects, which sets the kept settings again.
             */
            $this->markLost();
        }
    }

    /**
     * Get the current transaction nesting level.
     *
     * @return int
     */
    public function transactionLevel(): int
    {
        if (!$this->connected) {
            return 0;
        }

        return $this->dbal->getTransactionNestingLevel();
    }

    /**
     * Enable query logging.
     *
     * @param int $maxEntries Maximum log entries (0 = unlimited)
     *
     * @return void
     */
    public function enableQueryLog(int $maxEntries = 0): void
    {
        $this->queryLogEnabled = true;
        $this->queryLogMaxEntries = $maxEntries;
    }

    /**
     * Disable query logging.
     *
     * @return void
     */
    public function disableQueryLog(): void
    {
        $this->queryLogEnabled = false;
    }

    /**
     * Flush and return the query log.
     *
     * @return list<array{query: string, bindings: array<int<0, max>|string, mixed>, time: float}>
     */
    public function flushQueryLog(): array
    {
        $log = $this->queryLog;
        $this->queryLog = [];

        return $log;
    }

    /**
     * Get the current query log without flushing.
     *
     * @return list<array{query: string, bindings: array<int<0, max>|string, mixed>, time: float}>
     */
    public function getQueryLog(): array
    {
        return $this->queryLog;
    }

    /**
     * Whether statements are being recorded by pretend() instead of sent.
     *
     * @return bool
     */
    public function isPretending(): bool
    {
        return $this->pretending;
    }

    /**
     * Run a callback in "pretend" (dry-run) mode.
     *
     * Write statements executed during the callback are recorded and their SQL
     * returned, but never sent to the database. Read queries still execute.
     * This deliberately does NOT rely on a transaction rollback, because MySQL
     * implicitly commits DDL — so a transactional dry-run would both fail and
     * leave the schema changed.
     *
     * @param \Closure(): void $callback The operations to preview
     *
     * @return list<string> The SQL that would have been executed
     */
    public function pretend(Closure $callback): array
    {
        $previous = $this->pretending;
        $this->pretending = true;
        $this->pretendQueries = [];

        try {
            $callback();
        } finally {
            $this->pretending = $previous;
        }

        $queries = $this->pretendQueries;
        $this->pretendQueries = [];

        return $queries;
    }

    /**
     * Get the underlying Doctrine DBAL connection.
     *
     * @throws ConnectionException When not connected
     *
     * @return DbalConnection
     */
    public function getDbal(): DbalConnection
    {
        $this->ensureConnected();
        $this->syncHandedOut();

        return $this->dbal;
    }

    /**
     * Get the underlying PDO instance.
     *
     * @throws ConnectionException When the native connection is not \PDO
     *
     * @return \PDO
     */
    public function getPdo(): PDO
    {
        $this->ensureConnected();
        $this->syncHandedOut();

        $native = $this->dbal->getNativeConnection();

        if (!$native instanceof PDO) {
            throw ConnectionException::disconnected('Native connection is not PDO');
        }

        return $native;
    }

    /**
     * Get the configured driver name.
     *
     * @return string
     */
    public function getDriverName(): string
    {
        return $this->config->driver();
    }

    /**
     * Get the configured database name.
     *
     * @return string
     */
    public function getDatabaseName(): string
    {
        return $this->config->database();
    }

    /**
     * Get the configured table prefix.
     *
     * @return string
     */
    public function getTablePrefix(): string
    {
        return $this->config->options()->prefix;
    }

    /**
     * Create a raw SQL expression.
     *
     * @param string $expression The raw SQL
     *
     * @return Expression
     */
    public function raw(string $expression): Expression
    {
        return new Expression($expression);
    }

    /**
     * Begin a fluent query against a database table.
     *
     * @param string $table The table name
     *
     * @return Builder
     */
    public function table(string $table): Builder
    {
        $this->ensureConnected();
        $builder = new Builder($this, $this->grammar);

        return $builder->from($table);
    }

    /**
     * Get the Grammar instance for this connection.
     *
     * @return Grammar
     */
    public function getGrammar(): Grammar
    {
        return $this->grammar;
    }

    /**
     * Get a SchemaBuilder instance for DDL operations.
     *
     * @return SchemaBuilder
     */
    public function schema(): SchemaBuilder
    {
        $schemaGrammar = match ($this->config->driver()) {
            'mysql' => new MySqlSchemaGrammar(),
            'pgsql' => new PostgresSchemaGrammar(),
            'sqlite' => new SqliteSchemaGrammar(),
            default => throw new ConnectionException("No schema grammar for the driver '{$this->config->driver()}'."),
        };
        $schemaGrammar->setTablePrefix($this->config->options()->prefix);

        return new SchemaBuilder($this, $schemaGrammar);
    }

    /**
     * Get the appropriate DBAL connection for read queries.
     *
     * Returns the read replica when configured, unless:
     * - No replicas are configured
     * - The next read is explicitly forced to write via forceWriteConnection()
     * - Sticky mode is active and records have been modified
     * - A transaction is in progress on the write connection
     *
     * @return DbalConnection
     */
    private function getReadConnection(): DbalConnection
    {
        if ($this->forceWriteForNextRead) {
            $this->forceWriteForNextRead = false;
            $this->ensureConnected();

            return $this->dbal;
        }

        if ($this->config->options()->read === []) {
            $this->ensureConnected();

            return $this->dbal;
        }

        if ($this->config->options()->sticky && $this->recordsModified) {
            $this->ensureConnected();

            return $this->dbal;
        }

        if ($this->connected && $this->dbal->getTransactionNestingLevel() > 0) {
            return $this->dbal;
        }

        $this->ensureReadConnected();

        if ($this->readDbal === null) {
            $this->ensureConnected();

            return $this->dbal;
        }

        return $this->readDbal;
    }

    /**
     * Force the next read query to use the write connection.
     *
     * This flag is automatically reset after the next read.
     *
     * @return void
     */
    public function forceWriteConnection(): void
    {
        $this->forceWriteForNextRead = true;
    }

    /**
     * Check whether records have been modified on this connection.
     *
     * @return bool
     */
    public function hasModifiedRecords(): bool
    {
        return $this->recordsModified;
    }

    /**
     * Ensure the read replica connection is alive, connecting as needed.
     *
     * @return void
     */
    private function ensureReadConnected(): void
    {
        if ($this->readConnected && $this->readDbal !== null) {
            return;
        }

        $this->connectRead();
    }

    /**
     * Create the read replica DBAL connection.
     *
     * Picks a random replica from the configured list. Falls back to the
     * primary connection on failure.
     *
     * @return void
     */
    private function connectRead(): void
    {
        $params = $this->config->readReplicaParams();

        if ($params === null) {
            return;
        }

        try {
            $this->readDbal = DriverManager::getConnection($params, $this->dbalConfiguration());
            $this->readDbal->getNativeConnection();

            $this->readApplied = [];
            $this->readConnected = true;
            $this->readCharset = $params['charset'] ?? null;
        } catch (DbalException $e) {
            $this->tracer?->channel(self::CHANNEL)->warning('replica.unreachable', [
                'outcome' => 'primary_used',
                'host' => $params['host'] ?? '',
                'error' => $e->getMessage(),
            ]);
            $this->readDbal = null;
            $this->readConnected = false;
        }
    }

    /**
     * Execute a callback on the read connection with automatic reconnection.
     *
     * A lost replica is retried on a freshly picked replica, then falls back
     * to the primary. The primary itself is never reconnected mid-transaction
     * (see runOnWrite); the exception propagates so the transaction fails
     * atomically.
     *
     * @template T
     *
     * @param \Closure(DbalConnection): T $callback
     *
     * @throws DbalException When the query fails, or the connection is lost mid-transaction
     *
     * @return T
     */
    private function runOnRead(Closure $callback): mixed
    {
        $connection = $this->getReadConnection();
        $inTransaction = $this->transactionLevel() > 0;

        try {
            $this->sync($connection);

            return $callback($connection);
        } catch (DbalException $e) {
            if ($this->isConnectionLost($e)) {
                if (!$inTransaction && $this->config->options()->read !== [] && $connection === $this->readDbal) {
                    $this->readConnected = false;
                    $this->readDbal = null;
                    $this->connectRead();

                    $replica = $this->readDbal;

                    if ($replica !== null) {
                        $this->sync($replica);

                        return $callback($replica);
                    }
                }

                if ($inTransaction) {
                    $this->markLost();

                    throw $e;
                }

                $this->reconnect();
                $this->sync($this->dbal);

                return $callback($this->dbal);
            }

            throw $e;
        }
    }

    /**
     * Execute a callback on the write connection with automatic reconnection.
     *
     * Sets the recordsModified flag on success. When the connection is lost
     * inside an open transaction, the statement is never retried: reconnecting
     * would silently re-execute it in autocommit mode outside the transaction,
     * committing a partial write while the transaction appears to roll back.
     * The exception propagates so the transaction fails atomically.
     *
     * @template T
     *
     * @param \Closure(DbalConnection): T $callback
     * @param bool $synced Whether the recorded settings go first; the callback sets them itself when not
     *
     * @throws DbalException When the query fails, or the connection is lost mid-transaction
     *
     * @return T
     */
    private function runOnWrite(Closure $callback, bool $synced = true): mixed
    {
        $this->ensureConnected();
        $this->used = true;
        $inTransaction = $this->transactionLevel() > 0;
        $run = function () use ($callback, $synced): mixed {
            if ($synced) {
                $this->sync($this->dbal);
            }

            $result = $callback($this->dbal);
            $this->recordsModified = true;

            return $result;
        };

        try {
            return $run();
        } catch (DbalException $e) {
            if ($this->isConnectionLost($e)) {
                if (!$inTransaction) {
                    $this->reconnect();

                    return $run();
                }

                $this->markLost();
            }

            throw $e;
        }
    }

    /**
     * Sends, in one round trip, every recorded setting this socket does not hold yet; marks the connection used.
     *
     * @throws DbalException When the server refuses or the socket is lost
     */
    private function sync(DbalConnection $dbal): void
    {
        $this->used = true;
        $read = $this->readDbal !== null && $dbal === $this->readDbal;
        $pending = array_diff_assoc($this->settings, $read ? $this->readApplied : $this->writeApplied);

        if ($pending === []) {
            return;
        }

        $this->applySettings($dbal, $pending);

        if ($read) {
            $this->readApplied = $pending + $this->readApplied;

            return;
        }

        $this->writeApplied = $pending + $this->writeApplied;
        $this->appliedInTransaction = $this->appliedInTransaction || $dbal->getTransactionNestingLevel() > 0;
    }

    /**
     * The raw socket is handed out to send something: the pending settings go first.
     *
     * @throws ConnectionException When they cannot be sent
     */
    private function syncHandedOut(): void
    {
        try {
            $this->sync($this->dbal);
        } catch (DbalException $e) {
            if ($this->isConnectionLost($e)) {
                $this->markLost();
            }

            throw ConnectionException::disconnected($e->getMessage());
        }
    }

    /**
     * Gives an open transaction back the values it had before a nested withSettings().
     *
     * @param array<string, string> $before
     */
    private function restoreLocal(array $before): void
    {
        if ($this->connected && $this->transactionLevel() > 0) {
            $this->applySettings($this->dbal, $before, true);
        }
    }

    /**
     * Refuse settings this connection cannot keep: a driver other than PostgreSQL, or a name that is not a plain
     * `prefix.name` (a setting's name cannot be bound, so it is checked instead).
     *
     * @param array<array-key, mixed> $settings
     *
     * @throws DatabaseException When one cannot be kept
     *
     * @return void
     */
    private function checkSettings(array $settings): void
    {
        if ($this->config->driver() !== 'pgsql') {
            throw new DatabaseException("Session settings are PostgreSQL only; this connection is {$this->config->driver()}.");
        }

        foreach ($settings as $name => $value) {
            if (!is_string($name) || preg_match('/^[a-z_][a-z0-9_]*\.[a-z_][a-z0-9_]*$/D', $name) !== 1 || !is_string($value)) {
                throw new DatabaseException('A session setting is a plain `prefix.name` in lower-case words, with a string value.');
            }
        }
    }

    /**
     * Set the settings on one socket in one round trip, for the session or, local, for the open transaction only.
     * Straight on the socket: no read/write routing, no sticky mark; written in the query log as any statement sent.
     *
     * @param array<string, string> $settings
     * @param DbalConnection $dbal
     * @param bool $local
     *
     * @throws DbalException When the server refuses or the socket is lost
     *
     * @return void
     */
    private function applySettings(DbalConnection $dbal, array $settings, bool $local = false): void
    {
        if ($settings === []) {
            return;
        }

        $calls = [];
        $bindings = [];

        foreach ($settings as $name => $value) {
            $calls[] = 'set_config(?, ?, ' . ($local ? 'true' : 'false') . ')';
            $bindings[] = $name;
            $bindings[] = $value;
        }

        $sql = 'SELECT ' . implode(', ', $calls);
        $start = microtime(true);
        $dbal->executeQuery($sql, $bindings);
        $this->logQuery($sql, $bindings, (microtime(true) - $start) * 1000, 1);
    }

    /**
     * Infer DBAL parameter types from the PHP binding values.
     *
     * Without this, all bindings are sent as strings, which breaks SQLite
     * comparisons against affinity-less operands — e.g. an integer bound as a
     * string makes `json_array_length(col) = '2'` never match, and a recursive
     * CTE's `n < '5'` is always true (SQLite sorts every integer before any
     * text), causing an infinite loop. Typing integers as integers fixes this
     * without changing behaviour for ordinary typed columns on any driver.
     *
     * @param array<int<0, max>|string, mixed> $bindings The parameter bindings
     *
     * @return array<int<0, max>|string, ParameterType>
     */
    private function paramTypes(array $bindings): array
    {
        $types = [];

        foreach ($bindings as $key => $value) {
            $types[$key] = match (true) {
                is_int($value) => ParameterType::INTEGER,
                is_bool($value) => ParameterType::BOOLEAN,
                $value === null => ParameterType::NULL,
                default => ParameterType::STRING,
            };
        }

        return $types;
    }

    /**
     * Driver error codes that mean the connection is gone and that DBAL's own
     * converters do NOT map to its ConnectionException hierarchy.
     *
     * Deliberately short: everything DBAL already classifies is caught by the
     * typed check below and must not be duplicated here, or the two lists
     * drift. MySQL 2006 (gone away) and 4031 (server closed an idle
     * connection) are Doctrine's; 2013 is the notable omission — verified
     * absent from its MySQL converter — and 2055 and 1053 are the same family.
     *
     * @var list<int>
     */
    /**
     * The tracer channel every line of this connection is written on.
     */
    private const string CHANNEL = 'database';

    private const array LOST_CONNECTION_CODES = [
        2013, // MySQL: lost connection to server during query
        2055, // MySQL: lost connection to server, system error
        1053, // MySQL: server shutdown in progress
    ];

    /**
     * Determine if the given exception indicates a lost connection.
     *
     * Three code-based tiers, no message parsing. Messages are localized,
     * reworded between releases, and differ per driver, so matching on them is
     * a guess that silently stops working; every tier here reads a value the
     * driver assigns.
     *
     *   1. DBAL's typed ConnectionException hierarchy — which its converters
     *      populate FROM driver codes (MySQL 2006 and 4031 become
     *      ConnectionLost). This catches the common cases already.
     *   2. SQLSTATE — the ANSI class-08 "connection exception" family, plus
     *      PostgreSQL's 57P01 admin shutdown. A standardized code that happens
     *      to be spelled with characters; its first two are the class. Note
     *      MySQL reports HY000 for a lost connection, so this tier is really
     *      PostgreSQL's and must not be relied on alone.
     *   3. The driver codes DBAL misses, above.
     *
     * @param \Throwable $e The exception to inspect
     *
     * @return bool
     */
    private function isConnectionLost(Throwable $e): bool
    {
        if ($e instanceof DbalConnectionException) {
            return true;
        }

        for ($prev = $e; $prev !== null; $prev = $prev->getPrevious()) {
            if (!$prev instanceof DbalDriverException) {
                continue;
            }

            $state = $prev->getSQLState();

            if ($state !== null && (str_starts_with($state, '08') || $state === '57P01')) {
                return true;
            }

            if (in_array($prev->getCode(), self::LOST_CONNECTION_CODES, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Log a query execution: its shape only (the SQL with its placeholders, the connection, the time, the rows), never
     * the bound values, which carry emails, password hashes and tokens. The values are written only when the
     * connection's `logBindings` is on, which the provider refuses in production.
     *
     * @param string $sql The SQL query
     * @param array<int<0, max>|string, mixed> $bindings Parameter bindings, kept in the opt-in query log only
     * @param float $timeMs Execution time in milliseconds
     * @param int $rows The rows read or changed
     *
     * @return void
     */
    private function logQuery(string $sql, array $bindings, float $timeMs, int $rows): void
    {
        if ($this->queryLogEnabled) {
            $this->queryLog[] = ['query' => $sql, 'bindings' => $bindings, 'time' => $timeMs];

            if ($this->queryLogMaxEntries > 0 && count($this->queryLog) > $this->queryLogMaxEntries) {
                array_shift($this->queryLog);
            }
        }

        $options = $this->config->options();
        $shape = [
            'query' => $sql,
            'connection' => $options->connection,
            'time_ms' => $timeMs,
            'rows' => $rows,
        ];

        $this->tracer?->channel(self::CHANNEL)->debug('query.executed', $options->logBindings ? [...$shape, 'bindings' => $bindings] : $shape);

        if ($timeMs > $options->slowQueryThreshold) {
            $this->tracer?->channel(self::CHANNEL)->warning('query.slow', $shape);
        }
    }

    /**
     * Create the appropriate Grammar instance for the configured driver.
     *
     * @return Grammar
     */
    private function createGrammar(): Grammar
    {
        $grammar = match ($this->config->driver()) {
            'mysql' => new MySqlGrammar(),
            'pgsql' => new PostgresGrammar(),
            'sqlite' => new SqliteGrammar(),
            default => throw new ConnectionException("No query grammar for the driver '{$this->config->driver()}'."),
        };
        $grammar->setTablePrefix($this->config->options()->prefix);

        return $grammar;
    }

    /**
     * Determine if the given exception was caused by a deadlock.
     *
     * Code-based, no message parsing — the same standard isConnectionLost()
     * documents: messages are localized, reworded between releases, and
     * differ per driver. Walks the previous chain because query failures
     * arrive wrapped in QueryException.
     *
     *   1. DBAL's RetryableException marker — its converters map MySQL 1213
     *      and 1205, PostgreSQL 40001 and 40P01, and SQLite "database is
     *      locked" to DeadlockException / LockWaitTimeoutException, both of
     *      which a fresh attempt can win.
     *   2. SQLSTATE — 40001 (serialization failure) and 40P01 (PostgreSQL
     *      deadlock) for any driver exception DBAL leaves unclassified.
     *
     * @param \Throwable $e
     *
     * @return bool
     */
    private function isDeadlock(Throwable $e): bool
    {
        for ($prev = $e; $prev !== null; $prev = $prev->getPrevious()) {
            if ($prev instanceof DbalRetryableException) {
                return true;
            }

            if (!$prev instanceof DbalDriverException) {
                continue;
            }

            $state = $prev->getSQLState();

            if ($state === '40001' || $state === '40P01') {
                return true;
            }
        }

        return false;
    }

    /**
     * Runs every piece of work waiting for the outermost commit. One that throws does not stop the rest; the first
     * failure is thrown when all have run.
     *
     * @throws AfterCommitException
     *
     * @return void
     */
    private function runAfterCommit(): void
    {
        $waiting = $this->afterCommit[1] ?? [];
        $this->afterCommit = [];
        $first = null;
        $failures = 0;

        foreach ($waiting as $work) {
            try {
                $work();
            } catch (Throwable $failure) {
                $first ??= $failure;
                $failures++;
            }
        }

        if ($first !== null) {
            throw AfterCommitException::failed($first, $failures);
        }
    }
}
