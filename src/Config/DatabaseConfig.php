<?php

declare(strict_types=1);

/**
 * The database configuration set: a map of named connections plus the default.
 *
 * Each entry in $connections is a driver-tagged parameter block (an array whose
 * 'driver' key selects the engine), letting heterogeneous engines and several
 * instances of the same engine coexist. Blocks are resolved into typed
 * ConnectionConfig objects by ConnectionFactory.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Config;

use PHPdot\Container\Attribute\Config;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\DatabaseException;

#[Config('database')]
final readonly class DatabaseConfig
{
    /**
     * Hold the raw multi-connection database configuration block.
     *
     * @param string $default The name of the connection used when none is specified
     * @param array<string, array<string, mixed>> $connections Named driver-tagged parameter blocks
     * @param string $migrations The name of the connection database:migrate runs on; empty for the default
     * @param string $migrationsTable The table that records which migrations ran
     */
    public function __construct(
        public string $default = 'default',
        public array $connections = [
            'default' => [
                'driver' => 'mysql',
                'host' => '127.0.0.1',
                'port' => 3306,
                'database' => '',
                'username' => 'root',
                'password' => '',
                'charset' => 'utf8mb4',
            ],
        ],
        public string $migrations = '',
        public string $migrationsTable = 'migrations',
    ) {}

    /**
     * Determine whether a connection with the given name is defined.
     *
     * @param string $name The connection name
     *
     * @return bool
     */
    public function has(string $name): bool
    {
        return isset($this->connections[$name]);
    }

    /**
     * The container id a feature asks for to get a named connection: the default's is DatabaseConnection itself,
     * every other `db.<name>`.
     *
     * @param string|null $name The connection's name; null for the default
     *
     * @throws DatabaseException When no connection has the name
     *
     * @return string
     */
    public function id(string|null $name): string
    {
        $name ??= $this->default;

        if (!$this->has($name)) {
            throw new DatabaseException("config/database.php defines no connection named '{$name}'; it defines: " . implode(', ', $this->names()) . '.');
        }

        return $name === $this->default ? DatabaseConnection::class : 'db.' . $name;
    }

    /**
     * Get all defined connection names.
     *
     * @return list<string>
     */
    public function names(): array
    {
        return array_keys($this->connections);
    }
}
