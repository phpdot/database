<?php

declare(strict_types=1);

/**
 * Migration Exception
 *
 * Thrown when a database migration fails to run, roll back, or set up its tracking table.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class MigrationException extends DatabaseException
{
    /**
     * Build an exception for a migration that failed to run.
     *
     * @param string $migration The migration that failed
     * @param string $error Error message from the driver
     *
     * @return self
     */
    public static function migrationFailed(string $migration, string $error): self
    {
        return new self(
            sprintf('Migration "%s" failed: %s', $migration, $error),
        );
    }

    /**
     * Build an exception for a migrations folder that breaks the layout rule.
     *
     * @param string $reason What was found, and where
     *
     * @return self
     */
    public static function brokenLayout(string $reason): self
    {
        return new self($reason);
    }

    /**
     * Build an exception for a typed name that cannot become a migration name.
     *
     * @param string $typed The name as typed
     *
     * @return self
     */
    public static function invalidName(string $typed): self
    {
        return new self(sprintf(
            "'%s' cannot be a migration name: after converting to snake case it must start with a letter and hold only a-z, 0-9 and _.",
            $typed,
        ));
    }

    /**
     * Build an exception for a migration name another migration already carries.
     *
     * @param string $name The snake-case name
     * @param string $existing The migration that carries it
     *
     * @return self
     */
    public static function nameTaken(string $name, string $existing): self
    {
        return new self(sprintf("A migration named '%s' already exists: %s.", $name, $existing));
    }

    /**
     * Build an exception for a migrations table that could not be created.
     *
     * @return self When the migrations table could not be created
     */
    public static function tableNotCreated(): self
    {
        return new self('Failed to create migrations table');
    }

    /**
     * Build an exception for a migration rollback that failed.
     *
     * @param string $migration The migration that failed to roll back
     * @param string $error Error message from the driver
     *
     * @return MigrationException
     */
    public static function rollbackFailed(string $migration, string $error): self
    {
        return new self(
            sprintf('Rollback of migration "%s" failed: %s', $migration, $error),
        );
    }
}
