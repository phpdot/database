<?php

declare(strict_types=1);

/**
 * Writes a migration a package hands over into the project's database/migrations, once. The file is
 * the project's from then on; a migration of the same name already there means nothing is written.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Migration;

use PHPdot\Database\Exception\MigrationException;
use PHPdot\Path\Contract\PathRegistryInterface;

final readonly class MigrationWriter
{
    private const int DATE_LENGTH = 18;

    public function __construct(
        private PathRegistryInterface $path,
    ) {}

    /**
     * @param string $name The migration's name after its date, in snake case
     * @param string $source The whole file
     *
     * @throws MigrationException When the name is not snake case or the file cannot be written
     */
    public function write(string $name, string $source): WrittenMigration
    {
        if (preg_match('/^[a-z][a-z0-9_]*$/D', $name) !== 1) {
            throw MigrationException::invalidName($name);
        }

        $folder = $this->path->get('database') . '/migrations';

        foreach (new MigrationFiles()->under($folder) as $existing => $file) {
            if (substr($existing, self::DATE_LENGTH) === $name) {
                return new WrittenMigration($file, false);
            }
        }

        $directory = $folder . '/' . date('Y/m');
        $file = $directory . '/' . date('Y_m_d_His') . '_' . $name . '.php';

        if (!is_dir($directory) && !mkdir($directory, 0o755, true) && !is_dir($directory)) {
            throw MigrationException::migrationFailed($name, 'Failed to create ' . $directory);
        }

        if (file_put_contents($file, $source, LOCK_EX) === false) {
            throw MigrationException::migrationFailed($name, 'Failed to write migration file: ' . $file);
        }

        return new WrittenMigration($file, true);
    }
}
