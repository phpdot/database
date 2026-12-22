<?php

declare(strict_types=1);

/**
 * Query Exception
 *
 * Thrown when a SQL query fails to execute, capturing the offending SQL and its bindings.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

use Doctrine\DBAL\Driver\Exception as DriverException;
use Throwable;

class QueryException extends DatabaseException
{
    /** */
    /**
     * The refusals the database names by SQLSTATE; anything else stays a plain QueryException.
     *
     * @var array<int|string, class-string<RefusalException>>
     */
    private const array REFUSALS = [
        '23505' => UniqueViolationException::class,
        '23503' => ForeignKeyViolationException::class,
        '23514' => CheckViolationException::class,
        '23502' => NotNullViolationException::class,
        '42501' => InsufficientPrivilegeException::class,
        'P0002' => NoDataFoundException::class,
        '55P03' => LockNotAvailableException::class,
        '40001' => SerializationFailureException::class,
        '40P01' => DeadlockException::class,
    ];

    private readonly string $sql;

    /**
     * @var array<int|string, mixed>
     */
    private readonly array $bindings;

    /**
     * @param string $sql The SQL query that failed
     * @param array<int|string, mixed> $bindings The parameter bindings
     * @param string $message Error description
     * @param \Throwable|null $previous Previous exception
     */
    final public function __construct(
        string $sql,
        array $bindings,
        string $message,
        null|Throwable $previous = null,
    ) {
        $this->sql = $sql;
        $this->bindings = $bindings;

        parent::__construct($message, 0, $previous);
    }

    /**
     * The SQLSTATE the driver reported, read from the chain of causes.
     */
    private static function sqlState(Throwable|null $cause): string
    {
        for (; $cause !== null; $cause = $cause->getPrevious()) {
            if ($cause instanceof DriverException && is_string($cause->getSQLState())) {
                return $cause->getSQLState();
            }
        }

        return '';
    }

    /**
     * The SQL statement that triggered this exception.
     *
     * @return string The SQL query that caused the exception
     */
    public function getSql(): string
    {
        return $this->sql;
    }

    /**
     * The parameter bindings that were bound to the failed statement.
     *
     * @return array<int|string, mixed> The parameter bindings
     */
    public function getBindings(): array
    {
        return $this->bindings;
    }

    /**
     * Build an exception for a query that failed to execute.
     *
     * @param string $sql The SQL query that failed
     * @param array<int|string, mixed> $bindings The parameter bindings
     * @param string $error Error message from the driver
     * @param \Throwable|null $previous The originating driver exception, preserved for the chain
     *
     * @return QueryException
     */
    public static function executionFailed(string $sql, array $bindings, string $error, null|Throwable $previous = null): self
    {
        $refusal = self::REFUSALS[self::sqlState($previous)] ?? null;

        if ($refusal !== null) {
            return $refusal::refused($sql, $bindings, $error, self::sqlState($previous), $previous);
        }

        return new self(
            $sql,
            $bindings,
            sprintf('Query execution failed: %s (SQL: %s)', $error, $sql),
            $previous,
        );
    }

    /**
     * Build an exception for a query aborted by a deadlock.
     *
     * @param string $sql The SQL query that caused a deadlock
     *
     * @return QueryException
     */
    public static function deadlock(string $sql): self
    {
        return new self(
            $sql,
            [],
            sprintf('Deadlock detected (SQL: %s)', $sql),
        );
    }

    /**
     * Build an exception for a query that exceeded its time limit.
     *
     * @param string $sql The SQL query that timed out
     *
     * @return QueryException
     */
    public static function timeout(string $sql): self
    {
        return new self(
            $sql,
            [],
            sprintf('Query timed out (SQL: %s)', $sql),
        );
    }

    /**
     * Build an exception for a query feature the driver cannot express.
     *
     * @param string $feature What was asked for
     * @param string $driver The driver that cannot do it
     *
     * @return QueryException
     */
    public static function unsupported(string $feature, string $driver): self
    {
        return new self(
            '',
            [],
            sprintf('%s is not supported by the %s driver.', ucfirst($feature), $driver),
        );
    }
}
