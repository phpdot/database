<?php

declare(strict_types=1);

/**
 * The statements one PostgreSQL connection has prepared, by their SQL, for the connection's life: the same question
 * asked again is run by its name, and the server neither reads nor plans it anew.
 *
 * The server drops a prepared statement when its object here is let go of, so the objects are what is kept: at most so
 * many, the one used longest ago the first to go. A list of ids of another length is another SQL.
 *
 * What cleans a connection for its next borrower (`RESET ALL`) leaves them, and nothing of a borrower is in them: a
 * plan never holds the value of a setting, which is read as the statement runs, and one that hangs on the role
 * (row security) is planned anew when the role is another.
 *
 * A migration may change what a kept statement answers with, or something else may have dropped it from the session:
 * the server then refuses it once. All of them are let go of, and the question is prepared anew and asked again; but
 * never inside a transaction, which the refusal has already ended: there the caller hears it, and they are let go of
 * once the transaction is over.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Connection\Postgres\Statements;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\PDO\Exception as PdoRefusal;
use Doctrine\DBAL\Driver\PDO\Result as PdoResult;
use Doctrine\DBAL\Driver\PDO\Statement as PdoStatement;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\ParameterType;
use PDO;
use Pdo\Pgsql;
use PDOException;

final class KeptStatements
{
    /**
     * Written anywhere in a statement, it is planned with its values each time it is asked, and never kept.
     */
    public const string WITH_VALUES = '/* planned with its values */';

    /**
     * `feature_not_supported` is the state of "cached plan must not change result type", whose words are in the
     * server's language; `invalid_sql_statement_name` says the session holds no such statement any more.
     */
    private const array REFUSED = ['0A000', '26000'];

    /**
     * The classes of what a value is refused for (out of range, of another type). A statement keeps the types its values
     * had when it was prepared, so after a column took another type it may refuse what the table would take.
     */
    private const array VALUE_REFUSED = ['22', '42'];

    /**
     * The one used longest ago first.
     *
     * @var array<string, KeptStatement>
     */
    private array $kept = [];

    /**
     * Refused inside a transaction that is not over yet.
     */
    private bool $isRefused = false;

    /**
     * Those that refused a value inside a transaction that is not over yet: they go when it is.
     *
     * @var array<string, true>
     */
    private array $doubted = [];

    /**
     * @param Connection $connection The driver's own, which keeps nothing
     * @param PDO $native The same connection as PDO has it
     * @param int $limit How many are kept at most
     */
    public function __construct(
        private readonly Connection $connection,
        private readonly PDO $native,
        private readonly int $limit,
    ) {}

    /**
     * Whether it is a question the server plans, and one alone: nothing else gains by being prepared, and some of it
     * cannot be.
     */
    public function keeps(string $sql): bool
    {
        return isset($this->kept[$sql]) || (!str_contains($sql, ';') && !self::isPlannedWithItsValues($sql) && preg_match('/^[\s(]*(?:select|with|insert|update|delete|merge|values)\b/i', $sql) === 1);
    }

    public static function isPlannedWithItsValues(string $sql): bool
    {
        return str_contains($sql, self::WITH_VALUES);
    }

    /**
     * @param array<int|string, array{mixed, ParameterType}> $values By position or name
     *
     * @throws Exception What the server refuses
     */
    public function run(string $sql, array $values): Result
    {
        if (self::isPlannedWithItsValues($sql)) {
            return $this->withItsValues($sql, $values);
        }

        if ($this->isRefused && !$this->native->inTransaction()) {
            $this->forget();
        }

        if ($this->doubted !== [] && !$this->native->inTransaction()) {
            $this->kept = array_diff_key($this->kept, $this->doubted);
            $this->doubted = [];
        }

        $statement = $this->kept[$sql] ?? null;

        if ($this->isRefused || isset($this->doubted[$sql]) || ($statement !== null && !$statement->isFree($values)) || self::isBinary($values)) {
            return $this->once($sql, $values);
        }

        $statement ??= $this->prepared($sql, array_keys($values));

        try {
            $answer = $statement->run($values);
        } catch (Exception $refused) {
            if ($statement->hasRun && in_array(substr((string) $refused->getSQLState(), 0, 2), self::VALUE_REFUSED, true)) {
                return $this->doubt($sql, $values, $refused);
            }

            if (!$statement->hasRun || !in_array($refused->getSQLState(), self::REFUSED, true)) {
                throw $refused;
            }

            if ($this->native->inTransaction()) {
                $this->isRefused = true;

                throw $refused;
            }

            $this->forget();

            return $this->run($sql, $values);
        }

        /**
         * Used last, so it stands last. The first goes only now that this one ran: a transaction that is broken would
         * refuse to drop it on the server.
         */
        unset($this->kept[$sql]);
        $this->kept[$sql] = $statement;

        if (count($this->kept) > $this->limit) {
            array_shift($this->kept);
        }

        return $answer;
    }

    /**
     * Whether the value is wrong or the statement old, only one planned from nothing can say. A transaction has ended by
     * the refusal, so there the caller hears it, and the statement goes when the transaction is over.
     *
     * @param array<int|string, array{mixed, ParameterType}> $values
     *
     * @throws Exception What the server refuses from that one too
     */
    private function doubt(string $sql, array $values, Exception $refused): Result
    {
        if ($this->native->inTransaction()) {
            $this->doubted[$sql] = true;

            throw $refused;
        }

        unset($this->kept[$sql]);

        return $this->once($sql, $values);
    }

    private function forget(): void
    {
        $this->isRefused = false;
        $this->doubted = [];
        $this->kept = [];
    }

    /**
     * Prepared on the server as it runs for the first time: the connection's own setting, which has every statement
     * sent whole and planned from nothing, is lifted for this one alone.
     *
     * @param list<int|string> $params
     */
    private function prepared(string $sql, array $params): KeptStatement
    {
        $this->native->setAttribute(Pgsql::ATTR_DISABLE_PREPARES, false);

        try {
            return new KeptStatement($this->connection->prepare($sql), $params);
        } finally {
            $this->native->setAttribute(Pgsql::ATTR_DISABLE_PREPARES, true);
        }
    }

    /**
     * The driver quotes the values into the statement. Sent apart from it, they are not looked at where the server is told
     * to plan for any value (`plan_cache_mode = force_generic_plan`), a statement nobody keeps included.
     *
     * A number goes as text, as it does when it is sent apart: the driver would write it unquoted, and behind a minus a
     * negative one would begin a comment, with whatever the next value holds read as SQL.
     *
     * A value the driver cannot quote (a text that is not valid UTF-8) makes it send nothing and answer false, without an
     * exception. Left so, a read would find no rows and a write would be done that never was.
     *
     * @param array<int|string, array{mixed, ParameterType}> $values
     *
     * @throws Exception What the server refuses, and what was never sent to it
     */
    private function withItsValues(string $sql, array $values): Result
    {
        try {
            $native = $this->native->prepare($sql, [PDO::ATTR_EMULATE_PREPARES => true]);

            if ($native !== false) {
                $statement = new PdoStatement($native);

                foreach ($values as $param => [$value, $type]) {
                    if ($type === ParameterType::INTEGER && $value !== null) {
                        [$value, $type] = [is_bool($value) ? (string) (int) $value : $value, ParameterType::STRING];
                    }

                    $statement->bindValue($param, $value, $type);
                }

                if ($native->execute()) {
                    return new PdoResult($native);
                }
            }
        } catch (PDOException $refused) {
            throw PdoRefusal::new($refused);
        }

        throw PdoRefusal::new(new PDOException('A value cannot be written into the statement, so it was not sent.'));
    }

    /**
     * @param array<int|string, array{mixed, ParameterType}> $values
     */
    private function once(string $sql, array $values): Result
    {
        $statement = $this->connection->prepare($sql);

        foreach ($values as $param => [$value, $type]) {
            $statement->bindValue($param, $value, $type);
        }

        return $statement->execute();
    }

    /**
     * A value sent as bytes makes another statement of the same SQL.
     *
     * @param array<int|string, array{mixed, ParameterType}> $values
     */
    private static function isBinary(array $values): bool
    {
        foreach ($values as [, $type]) {
            if ($type === ParameterType::BINARY || $type === ParameterType::LARGE_OBJECT) {
                return true;
            }
        }

        return false;
    }
}
