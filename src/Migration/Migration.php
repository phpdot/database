<?php

declare(strict_types=1);

/**
 * Abstract base class for database migrations.
 *
 * Each migration defines an up() method to apply changes and a down()
 * method to reverse them.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Migration;

use PHPdot\Database\Schema\SchemaBuilder;

abstract class Migration
{
    /**
     * Whether the migration and the row recording it run inside one transaction, where the driver can undo table
     * changes (PostgreSQL, SQLite). Only a migration that cannot run inside one (`CREATE INDEX CONCURRENTLY`) sets
     * it false, and is then written to be safe to run again.
     */
    public bool $withinTransaction = true;

    /**
     * Run the migration.
     *
     * @param SchemaBuilder $schema The schema builder for DDL operations
     *
     * @return void
     */
    abstract public function up(SchemaBuilder $schema): void;

    /**
     * Reverse the migration.
     *
     * @param SchemaBuilder $schema The schema builder for DDL operations
     *
     * @return void
     */
    abstract public function down(SchemaBuilder $schema): void;
}
