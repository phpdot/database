<?php

declare(strict_types=1);

/**
 * One pooled connection per name in config/database.php's connections: the default resolves as
 * DatabaseConnection, every other as `db.<name>`, for `#[Inject('db.<name>')] DatabaseConnection`.
 *
 * Each is a pool `database.<name>` whose connector the ConnectionFactory builds from that
 * connection's own block, so the driver is the block's own and its `pool` key sizes the pool.
 * The application binds nothing; binding the same id overrides it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database;

use PHPdot\Config\Configuration;
use PHPdot\Database\Config\DatabaseConfig;
use PHPdot\Database\Connection\ConnectionFactory;
use PHPdot\Database\Exception\DatabaseException;
use PHPdot\Package\Attribute\Definitions;
use PHPdot\Package\Contract\DefinitionsProvider;
use PHPdot\Pool\ConnectorFactory;

use function PHPdot\Pool\pooled;

#[Definitions]
final class DatabaseDefinitions implements DefinitionsProvider
{
    /**
     * @throws DatabaseException When the default connection is not among the connections
     */
    public static function definitions(Configuration $config): array
    {
        $database = $config->dto('database', DatabaseConfig::class);

        if (!$database->has($database->default)) {
            throw new DatabaseException("config/database.php names '{$database->default}' as its default connection and defines no connection by that name.");
        }

        $factory = new ConnectionFactory();
        $definitions = [];

        foreach ($database->connections as $name => $block) {
            $definitions[self::id($name, $database->default)] = pooled('database.' . $name, new ConnectorFactory(
                $block,
                static fn(array $connection): DatabaseConnector => $factory->connector($name, $connection),
            ));
        }

        return $definitions;
    }

    /**
     * The id a named connection resolves by: the default as the class itself, every other by name.
     *
     * @param string $name The connection's name in config/database.php
     * @param string $default The default connection's name
     *
     * @return string
     */
    private static function id(string $name, string $default): string
    {
        return $name === $default ? DatabaseConnection::class : 'db.' . $name;
    }
}
