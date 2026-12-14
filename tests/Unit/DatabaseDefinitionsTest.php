<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Unit;

use PHPdot\Config\Configuration;
use PHPdot\Container\ContainerBuilder;
use PHPdot\Container\Context\ArrayContextProvider;
use PHPdot\Container\Definition\ScopedDefinition;
use PHPdot\Container\Scope;
use PHPdot\Container\ScopedContainer;
use PHPdot\Contracts\Database\AfterCommitInterface;
use PHPdot\Contracts\Database\TransactionInterface;
use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Package\ManifestInterface;
use PHPdot\Database\Config\DatabaseConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\DatabaseConnector;
use PHPdot\Database\DatabaseDefinitions;
use PHPdot\Database\Exception\DatabaseException;
use PHPdot\Database\Migration\MigrationRepository;
use PHPdot\Database\Migration\Migrator;
use PHPdot\Database\Tests\Fixtures\Injected\ReportsReader;
use PHPdot\Database\Tests\Fixtures\RecordingWriter;
use PHPdot\Logs\CoreTracer;
use PHPdot\Logs\ScopeManager;
use PHPdot\Package\PackageManager;
use PHPdot\Pool\PoolConfig;
use PHPdot\Pool\PoolRegistry;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;

use function Swoole\Coroutine\run;

final class DatabaseDefinitionsTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/phpdot-database-definitions-' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/config', 0o755, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    #[Test]
    public function theDefaultIsTheClassItselfAndEveryOtherIsBoundByName(): void
    {
        $this->database('main', ['main' => $this->sqlite('main'), 'reports' => $this->sqlite('reports'), 'audit' => $this->sqlite('audit')]);

        $definitions = DatabaseDefinitions::definitions($this->config(), self::manifest());

        self::assertSame(
            [DatabaseConnection::class, 'db.reports', 'db.audit', TransactionInterface::class, AfterCommitInterface::class, MigrationRepository::class, Migrator::class],
            array_keys($definitions),
        );

        foreach ($definitions as $definition) {
            self::assertInstanceOf(ScopedDefinition::class, $definition);
            self::assertSame(Scope::SCOPED, $definition->scope, 'borrowed per coroutine and released at its end, as pooled() does');
        }
    }

    #[Test]
    public function eachNameConnectsToItsOwnDatabase(): void
    {
        $this->database('main', ['main' => $this->sqlite('main'), 'reports' => $this->sqlite('reports')]);
        $container = $this->container();

        $main = $container->get(DatabaseConnection::class);
        $reports = $container->get('db.reports');
        self::assertInstanceOf(DatabaseConnection::class, $main);
        self::assertInstanceOf(DatabaseConnection::class, $reports);

        $reports->statement('CREATE TABLE totals (amount TEXT)');

        self::assertFileExists($this->dir . '/reports.sqlite');
        self::assertSame([], $main->select("SELECT name FROM sqlite_master WHERE name = 'totals'")->toArray(), 'the table is in reports only');
    }

    #[Test]
    public function aServiceGetsANamedConnectionByInject(): void
    {
        $this->database('main', ['main' => $this->sqlite('main'), 'reports' => $this->sqlite('reports')]);
        $container = $this->container();

        $reader = $container->get(ReportsReader::class);
        self::assertInstanceOf(ReportsReader::class, $reader);

        $reader->reports->statement('CREATE TABLE totals (amount TEXT)');

        self::assertSame(1, count($reader->reports->select("SELECT name FROM sqlite_master WHERE name = 'totals'")->toArray()));
        self::assertSame([], $reader->main->select("SELECT name FROM sqlite_master WHERE name = 'totals'")->toArray());
    }

    #[Test]
    public function aConnectionsOwnPoolKeySizesItsPool(): void
    {
        $this->database('main', [
            'main' => $this->sqlite('main') + ['pool' => ['min' => 1, 'max' => 40]],
            'reports' => $this->sqlite('reports') + ['pool' => ['min' => 1, 'max' => 3]],
        ]);
        $container = $this->container();
        $sizes = [];

        run(static function () use ($container, &$sizes): void {
            $container->get(DatabaseConnection::class);
            $container->get('db.reports');

            $registry = $container->get(PoolRegistry::class);
            self::assertInstanceOf(PoolRegistry::class, $registry);

            foreach (['database.main', 'database.reports'] as $name) {
                $pool = $registry->pool($name, DatabaseConnector::class);
                $config = new ReflectionProperty($pool, 'config')->getValue($pool);
                self::assertInstanceOf(PoolConfig::class, $config);
                $sizes[$name] = $config->maxConnections;
            }

            $registry->drainAll();
        });

        self::assertSame(['database.main' => 40, 'database.reports' => 3], $sizes);
    }

    #[Test]
    public function aUnitOfWorkIsTheDefaultConnections(): void
    {
        $this->database('main', ['main' => $this->sqlite('main'), 'reports' => $this->sqlite('reports')]);
        $container = $this->container();

        self::assertSame($container->get(DatabaseConnection::class), $container->get(TransactionInterface::class));
        self::assertSame($container->get(DatabaseConnection::class), $container->get(AfterCommitInterface::class), 'work after commit waits for the same transaction');
    }

    #[Test]
    public function migrationsRunOnTheConnectionTheConfigNames(): void
    {
        mkdir($this->dir . '/migrations');

        foreach (['' => 'main', 'main' => 'main', 'owner' => 'owner'] as $named => $expected) {
            $this->database('main', ['main' => $this->sqlite('main'), 'owner' => $this->sqlite('owner')], $named);
            $migrator = $this->container()->get(Migrator::class);
            self::assertInstanceOf(Migrator::class, $migrator);

            $migrator->status($this->dir . '/migrations');

            self::assertFileExists($this->dir . '/' . $expected . '.sqlite');
            self::assertFileDoesNotExist($this->dir . '/' . ($expected === 'main' ? 'owner' : 'main') . '.sqlite');
            unlink($this->dir . '/' . $expected . '.sqlite');
        }
    }

    #[Test]
    public function theMigratorRecordsInTheBoundRepositoryOnTheTableTheConfigNames(): void
    {
        $this->database('main', ['main' => $this->sqlite('main')], '', 'schema_runs');
        $container = $this->container();
        $migrator = $container->get(Migrator::class);
        $repository = $container->get(MigrationRepository::class);
        self::assertInstanceOf(Migrator::class, $migrator);
        self::assertInstanceOf(MigrationRepository::class, $repository);

        self::assertSame($repository, new ReflectionProperty(Migrator::class, 'repository')->getValue($migrator), 'the migrator uses the repository the container binds');

        $repository->createRepository();
        $connection = $container->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        self::assertSame([['name' => 'schema_runs']], $connection->select("SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%'")->toArray());
    }

    #[Test]
    public function everyConnectionLogsItsQueriesToTheApplicationsTracerOnTheDatabaseChannel(): void
    {
        $this->database('main', ['main' => $this->sqlite('main') + ['slowQueryThreshold' => 0]]);
        $writer = new RecordingWriter();
        $config = $this->config();
        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            Configuration::class => $config,
            TracerInterface::class => new CoreTracer(new ScopeManager(new ArrayContextProvider()), $writer),
        ]);
        $builder->addDefinitions(DatabaseDefinitions::definitions($config, self::manifest()));
        $connection = $builder->build()->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);

        $connection->select('SELECT 1 AS one');
        $lines = array_map(static fn(array $record): array => [$record['channel'] ?? null, $record['level'] ?? null, $record['message'] ?? null], $writer->records);

        self::assertContains(['database', 'debug', 'query.executed'], $lines);
        self::assertContains(['database', 'warning', 'query.slow'], $lines);
    }

    #[Test]
    public function aQueryWithASecretBindingLeavesNoTraceOfItInTheLog(): void
    {
        $secret = 'ada.lovelace@example.com|$argon2id$v=19$secret-hash|tok_9f8e7d6c';
        $writer = new RecordingWriter();
        $connection = $this->logged(['main' => $this->sqlite('main') + ['slowQueryThreshold' => 0]], $writer);

        $connection->statement('CREATE TABLE people (email TEXT)');
        $connection->insert('INSERT INTO people (email) VALUES (?)', [$secret]);
        $connection->update('UPDATE people SET email = ? WHERE email = ?', [$secret, $secret]);
        $connection->select('SELECT email FROM people WHERE email = ?', [$secret]);

        self::assertStringNotContainsString('secret-hash', (string) json_encode($writer->records));
        self::assertStringNotContainsString('example.com', (string) json_encode($writer->records));

        $contexts = array_map(static fn(array $record): mixed => $record['context'] ?? null, array_filter($writer->records, static fn(array $record): bool => ($record['message'] ?? null) === 'query.executed'));
        $selects = array_values(array_filter($contexts, static fn(mixed $context): bool => is_array($context) && ($context['query'] ?? null) === 'SELECT email FROM people WHERE email = ?'));
        self::assertCount(1, $selects);
        $context = $selects[0];
        self::assertSame('SELECT email FROM people WHERE email = ?', $context['query']);
        self::assertSame('main', $context['connection'] ?? null);
        self::assertSame(1, $context['rows'] ?? null);
        self::assertArrayHasKey('time_ms', $context);
        self::assertArrayNotHasKey('bindings', $context);
    }

    #[Test]
    public function boundValuesAreLoggedOnlyByOptInAndNeverInProduction(): void
    {
        $writer = new RecordingWriter();
        $connection = $this->logged(['main' => $this->sqlite('main') + ['logBindings' => true]], $writer);

        $connection->select('SELECT ? AS shown', ['opted-in-value']);

        self::assertStringContainsString('opted-in-value', (string) json_encode($writer->records), 'a developer turned it on for this connection');

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage("turns on 'logBindings' for the connection 'main' in production");

        DatabaseDefinitions::definitions(new Configuration($this->dir . '/config', 'production'), self::manifest());
    }

    #[Test]
    public function aFeatureAsksForANamedConnectionByItsId(): void
    {
        $database = new DatabaseConfig(default: 'main', connections: ['main' => $this->sqlite('main'), 'owner' => $this->sqlite('owner')]);

        self::assertSame(DatabaseConnection::class, $database->id(null));
        self::assertSame(DatabaseConnection::class, $database->id('main'), 'naming the default is the default');
        self::assertSame('db.owner', $database->id('owner'));

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage("defines no connection named 'gone'; it defines: main, owner.");
        $database->id('gone');
    }

    #[Test]
    public function aMigrationsConnectionThatIsNotDefinedIsRefused(): void
    {
        $this->database('main', ['main' => $this->sqlite('main')], 'missing');

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage("'missing' as its migrations connection");

        DatabaseDefinitions::definitions($this->config(), self::manifest());
    }

    #[Test]
    public function aDefaultThatNamesNoConnectionIsRefused(): void
    {
        $this->database('missing', ['main' => $this->sqlite('main')]);

        $this->expectException(DatabaseException::class);
        $this->expectExceptionMessage("'missing'");

        DatabaseDefinitions::definitions($this->config(), self::manifest());
    }

    #[Test]
    public function theApplicationOverridesANamedConnectionByBindingTheSameId(): void
    {
        $this->database('main', ['main' => $this->sqlite('main'), 'reports' => $this->sqlite('reports')]);
        $config = $this->config();
        $mine = $this->sqlite('mine');

        $builder = new ContainerBuilder();
        $builder->addDefinitions([Configuration::class => $config]);
        $builder->addDefinitions(DatabaseDefinitions::definitions($config, self::manifest()));
        $builder->addDefinitions(['db.reports' => DatabaseDefinitions::definitions($this->configWith('mine', ['mine' => $mine]), self::manifest())[DatabaseConnection::class]]);
        $container = $builder->build();

        $reports = $container->get('db.reports');
        self::assertInstanceOf(DatabaseConnection::class, $reports);
        $reports->statement('CREATE TABLE mine (id INTEGER)');

        self::assertFileExists($this->dir . '/mine.sqlite');
    }

    private function container(): ScopedContainer
    {
        $config = $this->config();
        $builder = new ContainerBuilder();
        $builder->addDefinitions([Configuration::class => $config]);
        $builder->addDefinitions(DatabaseDefinitions::definitions($config, self::manifest()));

        return $builder->build();
    }

    /**
     * The default connection of these connections, logging to the writer through the application's tracer.
     *
     * @param array<string, array<string, mixed>> $connections
     */
    private function logged(array $connections, RecordingWriter $writer): DatabaseConnection
    {
        $this->database('main', $connections);
        $config = $this->config();
        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            Configuration::class => $config,
            TracerInterface::class => new CoreTracer(new ScopeManager(new ArrayContextProvider()), $writer),
        ]);
        $builder->addDefinitions(DatabaseDefinitions::definitions($config, self::manifest()));
        $connection = $builder->build()->get(DatabaseConnection::class);
        self::assertInstanceOf(DatabaseConnection::class, $connection);

        return $connection;
    }

    private function config(): Configuration
    {
        return new Configuration($this->dir . '/config');
    }

    /**
     * @param array<string, array<string, mixed>> $connections
     */
    private function configWith(string $default, array $connections): Configuration
    {
        $dir = $this->dir . '/other-config';
        mkdir($dir, 0o755, true);
        file_put_contents($dir . '/database.php', '<?php return ' . var_export(['default' => $default, 'connections' => $connections], true) . ';');

        return new Configuration($dir);
    }

    /**
     * @param array<string, array<string, mixed>> $connections
     */
    private function database(string $default, array $connections, string $migrations = '', string $migrationsTable = 'migrations'): void
    {
        file_put_contents($this->dir . '/config/database.php', '<?php return ' . var_export(['default' => $default, 'connections' => $connections, 'migrations' => $migrations, 'migrationsTable' => $migrationsTable], true) . ';');
    }

    /**
     * @return array<string, mixed>
     */
    private function sqlite(string $name): array
    {
        return ['driver' => 'sqlite', 'database' => $this->dir . '/' . $name . '.sqlite'];
    }

    /**
     * A manifest with nothing in it: this folder holds no built project.
     */
    private static function manifest(): ManifestInterface
    {
        return new PackageManager(__DIR__)->loadedManifest();
    }
}
