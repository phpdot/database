<?php

declare(strict_types=1);

/**
 * Generates migration file stubs.
 *
 * Creates timestamped migration files with a standard template
 * for defining up() and down() methods.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Migration;

use PHPdot\Database\Exception\MigrationException;

final class MigrationCreator
{
    /**
     * Length of the "YYYY_MM_DD_HHMMSS_" prefix of a migration name.
     */
    private const int DATE_LENGTH = 18;

    /**
     * Create a new migration file.
     *
     * The name is converted to snake case, so "CreateUsersTable", "create users table" and
     * "create-users-table" all become "create_users_table".
     *
     * @param string $name The migration name as typed
     * @param string $path The directory to create the file in
     * @param string $table The table name for the migration stub
     * @param bool $create Whether this is a create table migration (vs. alter)
     *
     * @throws MigrationException When the name cannot be a migration name, is already taken
     *                            by a migration under the path, or the file cannot be created
     *
     * @return string The full path to the created migration file
     */
    public function create(string $name, string $path, string $table = '', bool $create = false): string
    {
        $name = $this->snakeName($name);

        foreach (array_keys(new MigrationFiles()->under($path)) as $existing) {
            if (substr($existing, self::DATE_LENGTH) === $name) {
                throw MigrationException::nameTaken($name, $existing);
            }
        }

        $fileName = $this->getFileName($name);
        $filePath = rtrim($path, '/') . '/' . $fileName . '.php';

        if (file_exists($filePath)) {
            throw MigrationException::migrationFailed($name, 'Migration file already exists: ' . $filePath);
        }

        $stub = $this->getStub($table, $create);

        $directory = dirname($filePath);
        if (!is_dir($directory)) {
            mkdir($directory, 0o755, true);
        }

        $result = file_put_contents($filePath, $stub);

        if ($result === false) {
            throw MigrationException::migrationFailed($name, 'Failed to write migration file: ' . $filePath);
        }

        return $filePath;
    }

    /**
     * Convert the typed name to snake case.
     *
     * @param string $typed The migration name as typed
     *
     * @throws MigrationException When the result is empty, starts with a digit, or holds
     *                            anything but lower-case letters, digits and underscores
     *
     * @return string
     */
    private function snakeName(string $typed): string
    {
        $words = preg_replace('/(?<=[a-z0-9])(?=[A-Z])|(?<=[A-Z])(?=[A-Z][a-z])/', '_', trim($typed)) ?? '';
        $name = trim(strtolower(preg_replace('/[\s\-_]+/', '_', $words) ?? ''), '_');

        if (preg_match('/^[a-z][a-z0-9_]*$/D', $name) !== 1) {
            throw MigrationException::invalidName($typed);
        }

        return $name;
    }

    /**
     * Generate a timestamped file name for the migration.
     *
     * @param string $name The migration name
     *
     * @return string
     */
    private function getFileName(string $name): string
    {
        return date('Y_m_d_His') . '_' . $name;
    }

    /**
     * Get the migration stub content.
     *
     * @param string $table The table name
     * @param bool $create Whether this is a create migration
     *
     * @return string
     */
    private function getStub(string $table, bool $create): string
    {
        if ($create && $table !== '') {
            return $this->getCreateStub($table);
        }

        if ($table !== '') {
            return $this->getAlterStub($table);
        }

        return $this->getBlankStub();
    }

    /**
     * Get a create table migration stub.
     *
     * @param string $table The table name
     *
     * @return string
     */
    private function getCreateStub(string $table): string
    {
        return <<<PHP
            <?php

            declare(strict_types=1);

            use PHPdot\\Database\\Migration\\Migration;
            use PHPdot\\Database\\Schema\\Blueprint;
            use PHPdot\\Database\\Schema\\SchemaBuilder;

            return new class extends Migration
            {
                /** {@inheritDoc} */
                public function up(SchemaBuilder \$schema): void
                {
                    \$schema->create('{$table}', static function (Blueprint \$table): void {
                        \$table->id();
                        \$table->timestamps();
                    });
                }

                /** {@inheritDoc} */
                public function down(SchemaBuilder \$schema): void
                {
                    \$schema->dropIfExists('{$table}');
                }
            };

            PHP;
    }

    /**
     * Get an alter table migration stub.
     *
     * @param string $table The table name
     *
     * @return string
     */
    private function getAlterStub(string $table): string
    {
        return <<<PHP
            <?php

            declare(strict_types=1);

            use PHPdot\\Database\\Migration\\Migration;
            use PHPdot\\Database\\Schema\\Blueprint;
            use PHPdot\\Database\\Schema\\SchemaBuilder;

            return new class extends Migration
            {
                /** {@inheritDoc} */
                public function up(SchemaBuilder \$schema): void
                {
                    \$schema->table('{$table}', static function (Blueprint \$table): void {
                        //
                    });
                }

                /** {@inheritDoc} */
                public function down(SchemaBuilder \$schema): void
                {
                    \$schema->table('{$table}', static function (Blueprint \$table): void {
                        //
                    });
                }
            };

            PHP;
    }

    /**
     * Get a blank migration stub.
     *
     * @return string
     */
    private function getBlankStub(): string
    {
        return <<<'PHP'
            <?php

            declare(strict_types=1);

            use PHPdot\Database\Migration\Migration;
            use PHPdot\Database\Schema\SchemaBuilder;

            return new class extends Migration
            {
                /** {@inheritDoc} */
                public function up(SchemaBuilder $schema): void
                {
                    //
                }

                /** {@inheritDoc} */
                public function down(SchemaBuilder $schema): void
                {
                    //
                }
            };

            PHP;
    }
}
