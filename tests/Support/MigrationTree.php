<?php

declare(strict_types=1);

/**
 * A throwaway migrations directory for tests: writes files at given relative paths and removes itself.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Support;

use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

final class MigrationTree
{
    public readonly string $root;

    public function __construct()
    {
        $root = sys_get_temp_dir() . '/phpdot-migrations-' . bin2hex(random_bytes(6));

        mkdir($root, 0o700, true);

        $this->root = (string) realpath($root);
    }

    /**
     * Writes an empty file, which is enough for the layout to be read.
     */
    public function put(string $path): void
    {
        $this->write($path, '');
    }

    /**
     * Writes a migration that creates, and on the way down drops, the given table.
     */
    public function migration(string $path, string $table): void
    {
        $this->write($path, <<<PHP
            <?php

            declare(strict_types=1);

            use PHPdot\\Database\\Migration\\Migration;
            use PHPdot\\Database\\Schema\\Blueprint;
            use PHPdot\\Database\\Schema\\SchemaBuilder;

            return new class extends Migration {
                public function up(SchemaBuilder \$schema): void
                {
                    \$schema->create('{$table}', static function (Blueprint \$table): void {
                        \$table->id();
                    });
                }

                public function down(SchemaBuilder \$schema): void
                {
                    \$schema->dropIfExists('{$table}');
                }
            };

            PHP);
    }

    public function folder(string $path): void
    {
        mkdir("{$this->root}/{$path}", 0o700, true);
    }

    public function remove(): void
    {
        $entries = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );

        foreach ($entries as $entry) {
            if (!$entry instanceof SplFileInfo) {
                continue;
            }

            $entry->isDir() ? rmdir($entry->getPathname()) : unlink($entry->getPathname());
        }

        rmdir($this->root);
    }

    private function write(string $path, string $contents): void
    {
        $file = "{$this->root}/{$path}";

        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0o700, true);
        }

        file_put_contents($file, $contents);
    }
}
