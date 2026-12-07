<?php

declare(strict_types=1);

/**
 * Finds the migration files under a root, flat or in year and month folders, and refuses a tree that breaks the layout.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Migration;

use PHPdot\Database\Exception\MigrationException;

final class MigrationFiles
{
    private const string DATED_NAME = '\d{2}_\d{6}_[a-z0-9_]+\.php';

    /**
     * @throws MigrationException When a folder or a file does not fit the layout, or one name exists twice.
     *
     * @return array<string, string> Migration name to its file path, oldest name first.
     */
    public function under(string $root): array
    {
        $root = realpath($root);

        if ($root === false || !is_dir($root)) {
            return [];
        }

        $files = [];

        foreach ($this->entries($root) as $entry) {
            if (is_dir("{$root}/{$entry}")) {
                $files = $this->merge($files, $this->year($root, $entry));
            } elseif (str_ends_with($entry, '.php')) {
                $files = $this->merge($files, [$this->flat($root, $entry)]);
            }
        }

        ksort($files, SORT_STRING);

        return $files;
    }

    /**
     * @throws MigrationException When the name does not start with a date.
     *
     * @return array{string, string}
     */
    private function flat(string $root, string $file): array
    {
        if (preg_match('/^\d{4}_\d{2}_' . self::DATED_NAME . '$/D', $file) !== 1) {
            throw MigrationException::brokenLayout("Migration '{$file}' is misnamed: its name must start with a date.");
        }

        return [basename($file, '.php'), "{$root}/{$file}"];
    }

    /**
     * @throws MigrationException When the folder is not a year, or holds anything but month folders.
     *
     * @return list<array{string, string}>
     */
    private function year(string $root, string $year): array
    {
        if (preg_match('/^\d{4}$/D', $year) !== 1) {
            throw MigrationException::brokenLayout("database/migrations holds '{$year}'; only year folders belong there.");
        }

        $files = [];

        foreach ($this->entries("{$root}/{$year}") as $month) {
            if (!is_dir("{$root}/{$year}/{$month}") || preg_match('/^(0[1-9]|1[0-2])$/D', $month) !== 1) {
                throw MigrationException::brokenLayout(
                    "database/migrations/{$year} holds '{$month}'; only month folders belong there.",
                );
            }

            foreach ($this->entries("{$root}/{$year}/{$month}") as $file) {
                if (preg_match("/^{$year}_{$month}_" . self::DATED_NAME . '$/D', $file) !== 1) {
                    throw MigrationException::brokenLayout(
                        "Migration '{$file}' does not belong in {$year}/{$month}, or is misnamed.",
                    );
                }

                $files[] = [basename($file, '.php'), "{$root}/{$year}/{$month}/{$file}"];
            }
        }

        return $files;
    }

    /**
     * @param array<string, string> $files
     * @param list<array{string, string}> $found
     *
     * @throws MigrationException When a name is already taken by a file in another folder.
     *
     * @return array<string, string>
     */
    private function merge(array $files, array $found): array
    {
        foreach ($found as [$name, $path]) {
            if (isset($files[$name])) {
                throw MigrationException::brokenLayout("Migration '{$name}' exists in more than one folder.");
            }

            $files[$name] = $path;
        }

        return $files;
    }

    /**
     * @throws MigrationException When the folder cannot be read.
     *
     * @return list<string>
     */
    private function entries(string $folder): array
    {
        $entries = scandir($folder);

        if ($entries === false) {
            throw MigrationException::brokenLayout("Cannot read {$folder}.");
        }

        return array_values(array_filter(
            $entries,
            static fn(string $entry): bool => $entry !== '.' && $entry !== '..' && $entry !== '.DS_Store',
        ));
    }
}
