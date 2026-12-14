<?php

declare(strict_types=1);

/**
 * One pooled connection per name in config/database.php's connections: the default resolves as
 * DatabaseConnection, every other as `db.<name>`, for `#[Inject('db.<name>')] DatabaseConnection`.
 *
 * Each is a pool `database.<name>` whose connector the ConnectionFactory builds from that
 * connection's own block, so the driver is the block's own and its `pool` key sizes the pool.
 * A unit of work (TransactionInterface) is the default connection's, and migrations run on the connection the
 * `migrations` key names. The application binds nothing; binding the same id overrides it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database;

use function PHPdot\Container\scoped;

use PHPdot\Contracts\Config\ConfigurationInterface;
use PHPdot\Contracts\Database\AfterCommitInterface;
use PHPdot\Contracts\Database\TransactionInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Package\Definitions;
use PHPdot\Contracts\Package\DefinitionsProviderInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Database\Config\DatabaseConfig;
use PHPdot\Database\Connection\ConnectionFactory;
use PHPdot\Database\Exception\DatabaseException;
use PHPdot\Database\Migration\MigrationRepository;
use PHPdot\Database\Migration\Migrator;
use PHPdot\Pool\ConnectorFactory;

use function PHPdot\Pool\pooled;

use Psr\Container\ContainerInterface;

#[Definitions]
final class DatabaseDefinitions implements DefinitionsProviderInterface
{
    /**
     * @throws DatabaseException When phpdot/pool is absent, or the default or the migrations connection is not among the connections
     */
    public static function definitions(ConfigurationInterface $config, ManifestInterface $manifest): array
    {
        if (!function_exists('PHPdot\\Pool\\pooled')) {
            throw new DatabaseException('phpdot/database pools every connection: install phpdot/pool. A connection per request is never chosen silently.');
        }

        $database = $config->dto('database', DatabaseConfig::class);

        if (!$database->has($database->default)) {
            throw new DatabaseException("config/database.php names '{$database->default}' as its default connection and defines no connection by that name.");
        }

        $migrations = $database->migrations === '' ? $database->default : $database->migrations;

        if (!$database->has($migrations)) {
            throw new DatabaseException("config/database.php names '{$migrations}' as its migrations connection and defines no connection by that name.");
        }

        foreach ($database->connections as $name => $block) {
            if (($block['logBindings'] ?? false) === true && $config->environment() === 'production') {
                throw new DatabaseException("config/database.php turns on 'logBindings' for the connection '{$name}' in production, where bound values (emails, hashes, tokens) must never reach the logs.");
            }
        }

        $factory = new ConnectionFactory();
        $definitions = [];

        foreach ($database->connections as $name => $block) {
            $definitions[$database->id($name)] = pooled('database.' . $name, new ConnectorFactory(
                $block,
                static fn(array $connection, ContainerInterface $c): DatabaseConnector => $factory->connector($name, $connection, self::tracer($c)),
            ));
        }

        $owner = $database->id($migrations);

        $definitions[TransactionInterface::class] = scoped(static fn(ContainerInterface $c): TransactionInterface => self::connection($c, DatabaseConnection::class));
        $definitions[AfterCommitInterface::class] = scoped(static fn(ContainerInterface $c): AfterCommitInterface => self::connection($c, DatabaseConnection::class));
        $table = $database->migrationsTable;
        $definitions[MigrationRepository::class] = scoped(static fn(ContainerInterface $c): MigrationRepository => new MigrationRepository(self::connection($c, $owner), $table));
        $definitions[Migrator::class] = scoped(static fn(ContainerInterface $c): Migrator => new Migrator(self::connection($c, $owner), self::repository($c)));

        return $definitions;
    }

    /**
     * The application's tracer, when one is installed: every connection logs its queries there.
     */
    private static function tracer(ContainerInterface $container): null|TracerInterface
    {
        if (!$container->has(TracerInterface::class)) {
            return null;
        }

        $tracer = $container->get(TracerInterface::class);

        return $tracer instanceof TracerInterface ? $tracer : null;
    }

    /**
     * @throws DatabaseException When the entry is not the migration repository
     */
    private static function repository(ContainerInterface $container): MigrationRepository
    {
        $repository = $container->get(MigrationRepository::class);

        return $repository instanceof MigrationRepository
            ? $repository
            : throw new DatabaseException('The container entry ' . MigrationRepository::class . ' is not the migration repository.');
    }

    /**
     * @throws DatabaseException When the entry is not a connection
     */
    private static function connection(ContainerInterface $container, string $id): DatabaseConnection
    {
        $connection = $container->get($id);

        return $connection instanceof DatabaseConnection
            ? $connection
            : throw new DatabaseException("The container entry '{$id}' is not a database connection.");
    }
}
