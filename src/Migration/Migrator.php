<?php

declare(strict_types=1);

/**
 * Runs and rolls back database migrations.
 *
 * Reads the migration files under a root, flat or in year and month folders,
 * compares them with the repository to find pending migrations, and executes
 * them oldest name first.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Migration;

use Closure;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\MigrationException;
use PHPdot\Database\Schema\SchemaBuilder;
use Throwable;

final class Migrator
{
    /**
     * Wire the migrator to its connection and migration repository.
     *
     * @param DatabaseConnection $connection The database connection
     * @param MigrationRepository $repository The migration state repository
     * @param MigrationFiles $files Finds the migration files under a root
     */
    public function __construct(
        private readonly DatabaseConnection $connection,
        private readonly MigrationRepository $repository,
        private readonly MigrationFiles $files = new MigrationFiles(),
    ) {}

    /**
     * Run all pending migrations.
     *
     * @param string $path The directory containing migration files
     *
     * @throws MigrationException When a migration fails
     *
     * @return list<string> The names of the migrations that were run
     */
    public function run(string $path): array
    {
        $this->ensureRepository();

        $files = $this->files->under($path);
        $ran = $this->repository->getRan();
        $pending = array_diff(array_keys($files), $ran);

        if ($pending === []) {
            return [];
        }

        $batch = $this->repository->getNextBatchNumber();
        $schema = $this->connection->schema();
        $executed = [];

        foreach ($pending as $migration) {
            $this->runMigration($files, $migration, $schema, 'up', fn() => $this->repository->log($migration, $batch));
            $executed[] = $migration;
        }

        return $executed;
    }

    /**
     * Roll back the last batch of migrations.
     *
     * @param string $path The directory containing migration files
     *
     * @throws MigrationException When a rollback fails
     *
     * @return list<string> The names of the migrations that were rolled back
     */
    public function rollback(string $path): array
    {
        $this->ensureRepository();

        $migrations = $this->repository->getLast();

        if ($migrations === []) {
            return [];
        }

        $files = $this->files->under($path);
        $schema = $this->connection->schema();
        $rolledBack = [];

        foreach ($migrations as $migration) {
            try {
                $this->runMigration($files, $migration, $schema, 'down', fn() => $this->repository->delete($migration));
            } catch (Throwable $e) {
                throw MigrationException::rollbackFailed($migration, $e->getMessage());
            }

            $rolledBack[] = $migration;
        }

        return $rolledBack;
    }

    /**
     * Roll back all migrations.
     *
     * @param string $path The directory containing migration files
     *
     * @throws MigrationException When a rollback fails
     *
     * @return list<string> The names of the migrations that were rolled back
     */
    public function reset(string $path): array
    {
        $this->ensureRepository();

        $ran = $this->repository->getRan();
        $reversed = array_reverse($ran);
        $files = $this->files->under($path);
        $schema = $this->connection->schema();
        $rolledBack = [];

        foreach ($reversed as $migration) {
            try {
                $this->runMigration($files, $migration, $schema, 'down', fn() => $this->repository->delete($migration));
            } catch (Throwable $e) {
                throw MigrationException::rollbackFailed($migration, $e->getMessage());
            }

            $rolledBack[] = $migration;
        }

        return $rolledBack;
    }

    /**
     * Get the list of pending migration names.
     *
     * @param string $path The directory containing migration files
     *
     * @return list<string>
     */
    public function getPending(string $path): array
    {
        $this->ensureRepository();

        $ran = $this->repository->getRan();

        return array_values(array_diff(array_keys($this->files->under($path)), $ran));
    }

    /**
     * Compute pending migrations without creating the repository table. Used by
     * the dry-run pretend() so it has no side effects; a missing repository is
     * treated as "nothing has run yet".
     *
     * @param string $path The directory containing migration files
     *
     * @return array<string, string> Migration name to its file path
     */
    private function pendingWithoutRepository(string $path): array
    {
        $files = $this->files->under($path);
        $ran = $this->repository->repositoryExists() ? $this->repository->getRan() : [];

        return array_diff_key($files, array_flip($ran));
    }

    /**
     * Dry-run pending migrations, capturing the SQL each would run without
     * executing anything or touching the database.
     *
     * The migrations repository table is not created and no queries are sent;
     * each migration's up() runs against the connection's capture mode, which
     * records the SQL instead of executing it. When the repository table does
     * not yet exist, every migration file is treated as pending.
     *
     * @param string $path The directory containing migration files
     *
     * @return list<array{migration: string, queries: list<string>}>
     */
    public function pretend(string $path): array
    {
        $result = [];

        foreach ($this->pendingWithoutRepository($path) as $migration => $filePath) {
            /**
             * @var Migration|mixed $instance
             */
            $instance = require $filePath;

            if (!$instance instanceof Migration) {
                throw MigrationException::migrationFailed($migration, 'Migration file must return a Migration instance');
            }

            $queries = $this->connection->pretend(function () use ($instance): void {
                $instance->up($this->connection->schema());
            });

            $result[] = ['migration' => $migration, 'queries' => $this->wrapped($instance) ? ['BEGIN', ...$queries, 'COMMIT'] : $queries];
        }

        return $result;
    }

    /**
     * Reset all migrations and re-run them from scratch.
     *
     * @param string $path The directory containing migration files
     *
     * @throws MigrationException When a migration fails
     *
     * @return list<string> The names of the migrations that were run
     */
    public function refresh(string $path): array
    {
        $this->reset($path);

        return $this->run($path);
    }

    /**
     * Get the status of all migrations (ran or pending).
     *
     * @param string $path The directory containing migration files
     *
     * @return list<array{migration: string, status: string, batch: int|null}>
     */
    public function status(string $path): array
    {
        $this->ensureRepository();

        $ran = $this->repository->getRan();
        $result = [];

        foreach (array_keys($this->files->under($path)) as $name) {
            $result[] = [
                'migration' => $name,
                'status' => in_array($name, $ran, true) ? 'ran' : 'pending',
                'batch' => $this->repository->getBatch($name),
            ];
        }

        return $result;
    }

    /**
     * Ensure the migrations repository exists.
     *
     * @return void
     */
    private function ensureRepository(): void
    {
        if (!$this->repository->repositoryExists()) {
            $this->repository->createRepository();
        }
    }

    /**
     * Run a single migration's up or down method.
     *
     * @param array<string, string> $files Migration name to its file path
     * @param string $migration The migration file name (without extension)
     * @param SchemaBuilder $schema The schema builder
     * @param string $direction Either 'up' or 'down'
     * @param Closure(): void $record Writes or deletes the row that records the migration
     *
     * @throws MigrationException When the migration fails
     *
     * @return void
     */
    private function runMigration(array $files, string $migration, SchemaBuilder $schema, string $direction, Closure $record): void
    {
        $filePath = $files[$migration] ?? null;

        if ($filePath === null) {
            throw MigrationException::migrationFailed($migration, 'Migration file not found');
        }

        /**
         * @var Migration|mixed $instance
         */
        $instance = require $filePath;

        if (!$instance instanceof Migration) {
            throw MigrationException::migrationFailed($migration, 'Migration file must return a Migration instance');
        }

        $work = static function () use ($instance, $schema, $direction, $record): void {
            if ($direction === 'up') {
                $instance->up($schema);
            } else {
                $instance->down($schema);
            }

            $record();
        };

        try {
            if ($this->wrapped($instance)) {
                $this->connection->transaction($work);
            } else {
                $work();
            }
        } catch (MigrationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw MigrationException::migrationFailed($migration, $e->getMessage());
        }
    }

    /**
     * Whether a migration runs inside one transaction with its record: only where the driver can undo table changes.
     * MySQL commits on every table change, so a transaction there would only pretend to hold the migration together.
     *
     * @param Migration $migration The migration about to run
     *
     * @return bool
     */
    private function wrapped(Migration $migration): bool
    {
        return $migration->withinTransaction && in_array($this->connection->getDriverName(), ['pgsql', 'sqlite'], true);
    }
}
