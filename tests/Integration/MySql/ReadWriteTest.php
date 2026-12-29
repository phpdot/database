<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Integration\MySql;

use PHPdot\Database\Connection\ConnectionOptions;
use PHPdot\Database\Connection\MySql\MySqlConfig;
use PHPdot\Database\DatabaseConnection;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

/**
 * Integration tests for read/write splitting with MySQL.
 *
 * Uses the same host configured as both primary and replica to verify
 * the routing logic works end-to-end without requiring a separate server.
 */
#[Group('mysql')]
#[Group('integration')]
final class ReadWriteTest extends MySqlTestCase
{
    private DatabaseConnection $rwDb;

    protected function setUp(): void
    {
        parent::setUp();

        $this->rwDb = new DatabaseConnection(new MySqlConfig(
            host: self::env('MYSQL_HOST', '127.0.0.1'),
            port: (int) self::env('MYSQL_PORT', '3306'),
            database: self::env('MYSQL_DB', 'phpdot_test'),
            username: self::env('MYSQL_USER', 'root'),
            password: self::env('MYSQL_PASS', 'root'),
            options: new ConnectionOptions(
                read: [
                    ['host' => self::env('MYSQL_HOST', '127.0.0.1'), 'port' => (int) self::env('MYSQL_PORT', '3306')],
                ],
                sticky: true,
            ),
        ));
    }

    protected function tearDown(): void
    {
        if (isset($this->rwDb)) {
            $this->rwDb->close();
        }

        parent::tearDown();
    }

    #[Test]
    public function selectWorksWithReadReplicaConfig(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        $result = $this->rwDb->select('SELECT * FROM users');

        self::assertSame(5, $result->count());
    }

    #[Test]
    public function insertWorksWithReadReplicaConfig(): void
    {
        $this->createUsersTable();

        $this->rwDb->insert(
            'INSERT INTO users (name, email) VALUES (?, ?)',
            ['Test', 'test@example.com'],
        );

        $result = $this->rwDb->select('SELECT * FROM users WHERE email = ?', ['test@example.com']);
        self::assertSame(1, $result->count());
    }

    #[Test]
    public function stickyReadsAfterWriteUseWriteConnection(): void
    {
        $this->createUsersTable();

        $this->rwDb->insert(
            'INSERT INTO users (name, email) VALUES (?, ?)',
            ['Sticky', 'sticky@example.com'],
        );

        self::assertTrue($this->rwDb->hasModifiedRecords());

        $result = $this->rwDb->select('SELECT * FROM users WHERE email = ?', ['sticky@example.com']);
        self::assertSame(1, $result->count());
    }

    #[Test]
    public function transactionReadsUseWriteConnection(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        $this->rwDb->transaction(function (DatabaseConnection $conn): void {
            $result = $conn->select('SELECT COUNT(*) as cnt FROM users');
            $value = $result->value('cnt');
            self::assertIsNumeric($value);
            self::assertSame(5, (int) $value);

            $conn->insert(
                'INSERT INTO users (name, email) VALUES (?, ?)',
                ['InTx', 'intx@example.com'],
            );

            $result = $conn->select('SELECT COUNT(*) as cnt FROM users');
            $value = $result->value('cnt');
            self::assertIsNumeric($value);
            self::assertSame(6, (int) $value);
        });
    }

    #[Test]
    public function forceWriteConnectionRoutesToPrimary(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        $this->rwDb->forceWriteConnection();
        $result = $this->rwDb->select('SELECT COUNT(*) as cnt FROM users');

        $value = $result->value('cnt');

        self::assertIsNumeric($value);

        self::assertSame(5, (int) $value);
    }

    #[Test]
    public function closeResetsAllFlags(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        $this->rwDb->insert(
            'INSERT INTO users (name, email) VALUES (?, ?)',
            ['Reset', 'reset@example.com'],
        );

        self::assertTrue($this->rwDb->hasModifiedRecords());

        $this->rwDb->close();

        self::assertFalse($this->rwDb->hasModifiedRecords());
        self::assertFalse($this->rwDb->isConnected());
    }

    #[Test]
    public function multipleOperationsWithReadWriteSplitting(): void
    {
        $this->createUsersTable();

        $this->rwDb->insert(
            'INSERT INTO users (name, email, age) VALUES (?, ?, ?)',
            ['Alice', 'alice@example.com', 30],
        );

        $result = $this->rwDb->select('SELECT * FROM users');
        self::assertSame(1, $result->count());

        $this->rwDb->update('UPDATE users SET age = ? WHERE name = ?', [31, 'Alice']);

        $result = $this->rwDb->select('SELECT age FROM users WHERE name = ?', ['Alice']);
        $row = $result->first();
        self::assertNotNull($row);
        self::assertIsNumeric($row['age']);
        self::assertSame(31, (int) $row['age']);

        $this->rwDb->delete('DELETE FROM users WHERE name = ?', ['Alice']);

        $result = $this->rwDb->select('SELECT COUNT(*) as cnt FROM users');
        $value = $result->value('cnt');
        self::assertIsNumeric($value);
        self::assertSame(0, (int) $value);
    }

    #[Test]
    public function builderUseWriteConnectionForcesWrite(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        $result = $this->rwDb->table('users')
            ->useWriteConnection()
            ->where('name', 'Alice')
            ->get();

        self::assertSame(1, $result->count());
    }

    #[Test]
    public function queryLogWorksWithReadWriteSplitting(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        $this->rwDb->enableQueryLog();

        $this->rwDb->select('SELECT * FROM users');
        $this->rwDb->insert('INSERT INTO users (name, email) VALUES (?, ?)', ['Log', 'log@example.com']);
        $this->rwDb->select('SELECT * FROM users WHERE name = ?', ['Log']);

        $log = $this->rwDb->getQueryLog();

        self::assertGreaterThanOrEqual(3, count($log));
        $this->rwDb->disableQueryLog();
    }
}
