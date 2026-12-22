<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PDO;
use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\DatabaseConnector;
use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;

/**
 * A connection returned to a pool loses everything its borrower set on the session, whatever the setting's name, and
 * keeps what it was opened with.
 */
final class ResetTest extends PostgreSqlTestCase
{
    /**
     * @return iterable<string, array{bool}>
     */
    public static function validation(): iterable
    {
        yield 'validateOnReturn on' => [true];
        yield 'validateOnReturn off' => [false];
    }

    #[Test]
    public function reset_clears_every_setting_the_borrower_made(): void
    {
        $this->db->selectOne("SELECT set_config('app.user_id', 'x', false), set_config('app.language', 'ar', false)");
        $this->db->statement("SET statement_timeout = '7s'");

        self::assertTrue($this->db->reset());

        self::assertSame(
            ['user_id' => '', 'language' => '', 'timeout' => '0'],
            $this->db->selectOne("SELECT current_setting('app.user_id', true) AS user_id, current_setting('app.language', true) AS language, current_setting('statement_timeout') AS timeout"),
        );
    }

    #[Test]
    public function reset_rolls_back_a_transaction_this_class_never_saw(): void
    {
        $this->db->statement('BEGIN');
        $this->db->selectOne("SELECT set_config('app.user_id', 'inside', false)");

        self::assertTrue($this->db->reset());

        self::assertFalse($this->native($this->db)->inTransaction());
        self::assertSame(['user_id' => ''], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS user_id"));
    }

    #[Test]
    public function reset_drops_a_role_the_borrower_took(): void
    {
        $superuser = $this->db->selectOne('SELECT rolsuper FROM pg_roles WHERE rolname = current_user');
        if (($superuser['rolsuper'] ?? false) !== true) {
            self::markTestSkipped('Creating a role to take needs a superuser test user.');
        }

        $this->db->unprepared('DROP ROLE IF EXISTS phpdot_reset_probe; CREATE ROLE phpdot_reset_probe NOLOGIN');

        try {
            $this->db->statement('SET ROLE phpdot_reset_probe');

            self::assertTrue($this->db->reset());
            self::assertSame(['same' => true], $this->db->selectOne('SELECT current_user = session_user AS same'));
        } finally {
            $this->db->statement('RESET ROLE');
            $this->db->unprepared('DROP ROLE IF EXISTS phpdot_reset_probe');
        }
    }

    #[Test]
    public function reset_keeps_the_client_encoding_the_connection_was_opened_with(): void
    {
        $db = new DatabaseConnection(new PostgresConfig(
            host: self::env('PG_HOST', '127.0.0.1'),
            port: (int) self::env('PG_PORT', '5432'),
            database: self::env('PG_DB', 'phpdot_test'),
            username: self::env('PG_USER', 'postgres'),
            password: self::env('PG_PASS', 'postgres'),
            charset: 'LATIN1',
        ));
        $db->ensureConnected();
        $db->statement("SET client_encoding = 'SQL_ASCII'");

        self::assertTrue($db->reset());
        self::assertSame(['client_encoding' => 'LATIN1'], $db->selectOne('SHOW client_encoding'));

        $db->close();
    }

    #[Test]
    public function reset_refuses_a_closed_connection(): void
    {
        $this->db->close();

        self::assertFalse($this->db->reset());
    }

    #[Test]
    #[DataProvider('validation')]
    public function a_pooled_connection_comes_back_without_the_last_borrowers_settings_or_transaction(bool $validateOnReturn): void
    {
        $seen = [];

        \Co\run(function () use ($validateOnReturn, &$seen): void {
            $pool = new Pool(new DatabaseConnector($this->config()), new PoolConfig(
                minConnections: 1,
                maxConnections: 1,
                heartbeatInterval: 0.0,
                maxIdleTime: 0.0,
                validateOnReturn: $validateOnReturn,
            ));

            $first = $pool->borrow();
            self::assertInstanceOf(DatabaseConnection::class, $first);
            $first->selectOne("SELECT set_config('app.user_id', 'x', false)");
            $first->beginTransaction();
            $pool->release($first);

            $second = $pool->borrow();
            self::assertInstanceOf(DatabaseConnection::class, $second);
            $seen = [
                'same' => $second === $first,
                'level' => $second->transactionLevel(),
                'inTransaction' => $this->native($second)->inTransaction(),
                'setting' => $second->selectOne("SELECT current_setting('app.user_id', true) AS user_id"),
            ];

            $pool->release($second);
            $pool->close();
        });

        self::assertSame(['same' => true, 'level' => 0, 'inTransaction' => false, 'setting' => ['user_id' => '']], $seen);
    }

    private function config(): PostgresConfig
    {
        return new PostgresConfig(
            host: self::env('PG_HOST', '127.0.0.1'),
            port: (int) self::env('PG_PORT', '5432'),
            database: self::env('PG_DB', 'phpdot_test'),
            username: self::env('PG_USER', 'postgres'),
            password: self::env('PG_PASS', 'postgres'),
        );
    }

    private function native(DatabaseConnection $db): PDO
    {
        $native = $db->getDbal()->getNativeConnection();
        self::assertInstanceOf(PDO::class, $native);

        return $native;
    }
}
