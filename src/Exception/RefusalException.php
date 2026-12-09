<?php

declare(strict_types=1);

/**
 * A statement the database itself refused, for a reason it names: a constraint, a privilege, a
 * lock or a conflict with another transaction. Carries the SQLSTATE and whatever the database
 * said about where, so a repository maps a constraint to a field without reading a message.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

use Throwable;

class RefusalException extends QueryException
{
    private string $sqlState = '';

    private string|null $constraint = null;

    private string|null $table = null;

    private string|null $column = null;

    /**
     * @param array<int|string, mixed> $bindings
     */
    final public static function refused(string $sql, array $bindings, string $error, string $sqlState, Throwable|null $previous = null): static
    {
        $refusal = new static($sql, $bindings, sprintf('Query execution failed: %s (SQL: %s)', $error, $sql), $previous);
        $refusal->sqlState = $sqlState;
        $refusal->constraint = self::named('/constraint "((?:[^"]|"")+)"/', $error) ?? self::named('/policy "((?:[^"]|"")+)"/', $error);
        $refusal->table = self::named('/(?:on table|for relation|of relation|in relation|for table) "?((?:[^"\s]|"")+)"?/', $error);
        $refusal->column = self::named('/in column "((?:[^"]|"")+)"/', $error);

        return $refusal;
    }

    /**
     * The five-character SQLSTATE the database answered with.
     */
    final public function getSqlState(): string
    {
        return $this->sqlState;
    }

    /**
     * The constraint (or row-security policy) that refused, when the database named one.
     */
    final public function getConstraint(): string|null
    {
        return $this->constraint;
    }

    /**
     * The table the refusal is about, when the database named it.
     */
    final public function getTable(): string|null
    {
        return $this->table;
    }

    /**
     * The column the refusal is about, when the database named it.
     */
    final public function getColumn(): string|null
    {
        return $this->column;
    }

    private static function named(string $pattern, string $error): string|null
    {
        return preg_match($pattern, $error, $found) === 1 ? str_replace('""', '"', $found[1]) : null;
    }
}
