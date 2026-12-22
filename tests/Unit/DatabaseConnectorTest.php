<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Unit;

use PHPdot\Contracts\Pool\ConnectorInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\DatabaseConnector;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;

final class DatabaseConnectorTest extends TestCase
{
    private DatabaseConnector $connector;

    protected function setUp(): void
    {
        $this->connector = new DatabaseConnector(new SqliteConfig(database: ':memory:'));
    }

    #[Test]
    public function it_implements_the_pool_connector_contract(): void
    {
        self::assertInstanceOf(ConnectorInterface::class, $this->connector);
    }

    #[Test]
    public function connect_returns_an_initialised_connection(): void
    {
        $connection = $this->connector->connect();

        self::assertInstanceOf(DatabaseConnection::class, $connection);
        self::assertTrue($connection->isConnected());

        $this->connector->close($connection);
    }

    #[Test]
    public function is_alive_returns_true_for_a_live_connection(): void
    {
        $connection = $this->connector->connect();

        self::assertTrue($this->connector->isAlive($connection));

        $this->connector->close($connection);
    }

    #[Test]
    public function reset_rolls_back_a_leftover_open_transaction(): void
    {
        $connection = $this->connector->connect();
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        $connection->beginTransaction();

        self::assertSame(1, $connection->transactionLevel());

        self::assertTrue($this->connector->reset($connection));
        self::assertSame(0, $connection->transactionLevel());

        $this->connector->close($connection);
    }

    #[Test]
    public function is_alive_only_pings_and_leaves_the_cleaning_to_reset(): void
    {
        $connection = $this->connector->connect();
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        $connection->beginTransaction();

        self::assertTrue($this->connector->isAlive($connection));
        self::assertSame(1, $connection->transactionLevel());

        $this->connector->close($connection);
    }

    #[Test]
    public function reset_puts_back_the_foreign_keys_setting_connect_made(): void
    {
        $connection = $this->connector->connect();
        self::assertInstanceOf(DatabaseConnection::class, $connection);
        $connection->statement('PRAGMA foreign_keys = OFF');

        self::assertTrue($this->connector->reset($connection));
        self::assertSame(['foreign_keys' => 1], $connection->selectOne('PRAGMA foreign_keys'));

        $this->connector->close($connection);
    }

    #[Test]
    public function reset_refuses_a_closed_connection_and_a_foreign_object(): void
    {
        $connection = $this->connector->connect();
        $this->connector->close($connection);

        self::assertFalse($this->connector->reset($connection));
        self::assertFalse($this->connector->reset(new stdClass()));
    }

    #[Test]
    public function is_alive_returns_false_after_close(): void
    {
        $connection = $this->connector->connect();
        $this->connector->close($connection);

        self::assertFalse($this->connector->isAlive($connection));
    }

    #[Test]
    public function is_alive_returns_false_for_non_connection_objects(): void
    {
        self::assertFalse($this->connector->isAlive(new stdClass()));
    }

    #[Test]
    public function close_is_safe_on_non_connection_objects(): void
    {
        $this->connector->close(new stdClass());

        $this->expectNotToPerformAssertions();
    }

    #[Test]
    public function close_is_idempotent(): void
    {
        $connection = $this->connector->connect();
        $this->connector->close($connection);
        $this->connector->close($connection);

        $this->expectNotToPerformAssertions();
    }
}
