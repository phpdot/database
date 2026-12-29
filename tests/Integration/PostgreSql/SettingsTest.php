<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Connection\ConnectionOptions;
use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\DatabaseConnector;
use PHPdot\Database\Exception\DatabaseException;
use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

/**
 * setting() tells the session who is asking, on every socket, again after a reconnect and forgotten by reset();
 * withSettings() sets values for one transaction only.
 */
final class SettingsTest extends PostgreSqlTestCase
{
    #[Test]
    public function a_setting_is_seen_on_the_write_and_the_read_connection(): void
    {
        $db = new DatabaseConnection($this->config(withReplica: true));

        $db->setting('app.user_id', 'u-1');

        $write = $db->getDbal()->fetchAssociative("SELECT pg_backend_pid() AS pid, current_setting('app.user_id', true) AS v");
        $read = $db->selectOne("SELECT pg_backend_pid() AS pid, current_setting('app.user_id', true) AS v");

        self::assertIsArray($write);
        self::assertNotNull($read);
        self::assertNotSame($write['pid'], $read['pid'], 'two sockets');
        self::assertSame('u-1', $write['v']);
        self::assertSame('u-1', $read['v']);

        $db->close();
    }

    #[Test]
    public function a_read_connection_opened_later_gets_the_settings_already_made(): void
    {
        $db = new DatabaseConnection($this->config(withReplica: true));

        $db->setting('app.language', 'ar');
        $db->setting('app.user_id', 'u-2');
        $db->setting('app.user_id', 'u-3');

        self::assertSame(
            ['language' => 'ar', 'user_id' => 'u-3'],
            $db->selectOne("SELECT current_setting('app.language', true) AS language, current_setting('app.user_id', true) AS user_id"),
        );

        $db->close();
    }

    #[Test]
    public function a_reconnect_applies_the_settings_before_the_statement_is_retried(): void
    {
        $this->db->setting('app.user_id', 'u-4');
        $pid = $this->db->selectOne('SELECT pg_backend_pid() AS pid');
        self::assertNotNull($pid);

        $killer = new DatabaseConnection($this->config());
        $killer->selectOne('SELECT pg_terminate_backend(?)', [$pid['pid']]);
        $killer->close();

        $after = $this->db->selectOne("SELECT pg_backend_pid() AS pid, current_setting('app.user_id', true) AS v");

        self::assertNotNull($after);
        self::assertNotSame($pid['pid'], $after['pid'], 'a new socket');
        self::assertSame('u-4', $after['v']);
    }

    #[Test]
    public function reset_forgets_the_settings_and_a_later_socket_does_not_get_them(): void
    {
        $this->db->setting('app.user_id', 'u-5');
        self::assertSame(['v' => 'u-5'], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));

        self::assertTrue($this->db->reset());
        self::assertSame(['v' => ''], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));

        $this->db->reconnect();

        self::assertSame(['v' => null], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));
    }

    #[Test]
    public function a_pooled_connection_borrowed_again_has_no_settings(): void
    {
        $seen = [];

        \Co\run(function () use (&$seen): void {
            $pool = new Pool(new DatabaseConnector($this->config()), new PoolConfig(
                minConnections: 1,
                maxConnections: 1,
                heartbeatInterval: 0.0,
                maxIdleTime: 0.0,
                validateOnBorrowAfterIdle: -1.0,
                validateOnReturn: false,
            ));

            $first = $pool->borrow();
            self::assertInstanceOf(DatabaseConnection::class, $first);
            $first->setting('app.user_id', 'u-6');
            $first->selectOne('SELECT 1');
            $pool->release($first);

            $second = $pool->borrow();
            self::assertInstanceOf(DatabaseConnection::class, $second);
            $seen = ['same' => $first === $second, 'v' => $second->selectOne("SELECT current_setting('app.user_id', true) AS v")];

            $pool->release($second);
            $pool->close();
        });

        self::assertSame(['same' => true, 'v' => ['v' => '']], $seen);
    }

    #[Test]
    public function a_setting_survives_a_rolled_back_transaction(): void
    {
        $this->db->setting('app.user_id', 'u-7');

        $this->db->beginTransaction();
        $this->db->setting('app.user_id', 'u-8');
        $this->db->rollBack();

        self::assertSame(['v' => 'u-8'], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));
    }

    #[Test]
    public function a_question_that_sets_the_settings_takes_one_statement(): void
    {
        $this->db->setting('app.user_id', 'u-9');
        $this->db->enableQueryLog();
        $row = $this->entered('u-9', 'home');

        self::assertSame(['place' => 'home-id'], $row);
        self::assertSame(['u' => 'u-9', 'p' => 'home-id'], $this->told());
        self::assertCount(2, $this->db->getQueryLog(), 'nothing was sent before it or after');
    }

    #[Test]
    public function what_a_question_set_is_forgotten_by_reset_and_sent_again_after_a_reconnect(): void
    {
        $this->entered('u-10', 'home');
        $this->db->reconnect();
        self::assertSame(['u' => 'u-10', 'p' => 'home-id'], $this->told());

        self::assertTrue($this->db->reset());
        self::assertSame(['u' => '', 'p' => ''], $this->told());
    }

    #[Test]
    public function what_a_question_set_in_a_transaction_survives_its_rollback(): void
    {
        $this->db->beginTransaction();
        $this->entered('u-11', 'home');
        $this->db->rollBack();

        self::assertSame(['u' => 'u-11', 'p' => 'home-id'], $this->told());
    }

    #[Test]
    public function a_connection_lost_before_the_question_is_made_anew_and_it_is_asked_again(): void
    {
        $pid = $this->db->selectOne('SELECT pg_backend_pid() AS pid');
        self::assertNotNull($pid);
        $killer = new DatabaseConnection($this->config());
        $killer->selectOne('SELECT pg_terminate_backend(?)', [$pid['pid']]);
        $killer->close();

        self::assertSame(['place' => 'home-id'], $this->entered('u-12', 'home'));
        self::assertSame(['u' => 'u-12', 'p' => 'home-id'], $this->told());
    }

    #[Test]
    public function a_question_that_sets_the_settings_is_refused_inside_with_settings(): void
    {
        $this->expectException(DatabaseException::class);

        $this->db->withSettings(['app.user_id' => 'local'], fn(): array|null => $this->entered('u-13', 'home'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function entered(string $user, string $place): array|null
    {
        return $this->db->selectOneSetting(
            "SELECT place FROM (SELECT ? || '-id' AS place, ?::text AS who) a, LATERAL (SELECT set_config('app.user_id', a.who, false), set_config('app.place', a.place, false)) s",
            [$place, $user],
            static fn(array|null $row): array => ['app.user_id' => $user, 'app.place' => is_string($row['place'] ?? null) ? $row['place'] : ''],
        );
    }

    /**
     * @return array<string, mixed>|null
     */
    private function told(): array|null
    {
        return $this->db->selectOne("SELECT current_setting('app.user_id', true) AS u, current_setting('app.place', true) AS p");
    }

    #[Test]
    public function with_settings_sets_values_inside_and_takes_them_away_after(): void
    {
        $this->db->setting('app.user_id', 'session');

        $inside = $this->db->withSettings(
            ['app.user_id' => 'worker', 'app.language' => 'ar'],
            fn(DatabaseConnection $db): array|null => $db->selectOne("SELECT current_setting('app.user_id', true) AS u, current_setting('app.language', true) AS l, now() = statement_timestamp() AS tx"),
        );

        self::assertSame(['u' => 'worker', 'l' => 'ar', 'tx' => false], $inside, 'inside one transaction');
        self::assertSame(
            ['u' => 'session', 'l' => ''],
            $this->db->selectOne("SELECT current_setting('app.user_id', true) AS u, current_setting('app.language', true) AS l"),
        );
        self::assertSame(0, $this->db->transactionLevel());
    }

    #[Test]
    public function with_settings_rolls_back_and_takes_the_values_away_on_a_throw(): void
    {
        $this->createUsersTable();

        try {
            $this->db->withSettings(['app.user_id' => 'worker'], function (DatabaseConnection $db): never {
                $db->statement("INSERT INTO users (name, email) VALUES ('a', 'a@example.com')");

                throw new RuntimeException('stop');
            });
        } catch (RuntimeException) {
        }

        self::assertSame(['n' => 0], $this->db->selectOne('SELECT count(*)::int AS n FROM users'));
        self::assertSame(['v' => ''], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));
        self::assertSame(0, $this->db->transactionLevel());
    }

    #[Test]
    public function nested_with_settings_sets_the_values_for_the_open_transaction_and_restores_them(): void
    {
        $seen = $this->db->transaction(function (DatabaseConnection $db): array {
            $db->withSettings(['app.user_id' => 'outer'], fn(): null => null);
            $before = $db->selectOne("SELECT current_setting('app.user_id', true) AS v");

            $inner = $db->withSettings(['app.user_id' => 'inner'], fn(DatabaseConnection $db): array => [
                'level' => $db->transactionLevel(),
                'v' => $db->selectOne("SELECT current_setting('app.user_id', true) AS v"),
            ]);

            return ['before' => $before, 'inner' => $inner, 'after' => $db->selectOne("SELECT current_setting('app.user_id', true) AS v")];
        });

        self::assertSame([
            'before' => ['v' => ''],
            'inner' => ['level' => 1, 'v' => ['v' => 'inner']],
            'after' => ['v' => ''],
        ], $seen);
    }

    #[Test]
    public function a_rolled_back_savepoint_inside_with_settings_keeps_its_values(): void
    {
        $this->db->setting('app.user_id', 'request');

        $seen = $this->db->withSettings(['app.user_id' => 'worker'], function (DatabaseConnection $db): array|null {
            try {
                $db->transaction(static function (): never {
                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
            }

            return $db->selectOne("SELECT current_setting('app.user_id', true) AS v");
        });

        self::assertSame(['v' => 'worker'], $seen);
        self::assertSame(['v' => 'request'], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));
    }

    #[Test]
    public function nested_with_settings_gives_back_an_earlier_value(): void
    {
        $seen = $this->db->withSettings(['app.user_id' => 'outer'], function (DatabaseConnection $db): array|null {
            $db->withSettings(['app.user_id' => 'inner'], static fn(): null => null);

            return $db->selectOne("SELECT current_setting('app.user_id', true) AS v");
        });

        self::assertSame(['v' => 'outer'], $seen);
    }

    #[Test]
    public function a_failed_statement_in_nested_with_settings_is_the_error_that_goes_up(): void
    {
        $this->createUsersTable();
        $caught = null;

        try {
            $this->db->transaction(function (DatabaseConnection $db): void {
                $db->withSettings(['app.user_id' => 'inner'], static function (DatabaseConnection $db): void {
                    $db->statement('SELECT * FROM a_table_that_is_not_there');
                });
            });
        } catch (\Throwable $e) {
            $caught = $e;
        }

        self::assertNotNull($caught);
        self::assertStringContainsString('a_table_that_is_not_there', $caught->getMessage());
        self::assertSame(0, $this->db->transactionLevel());
    }

    #[Test]
    public function a_setting_sends_nothing_until_a_statement_then_every_pending_value_in_one_round_trip(): void
    {
        $this->db->selectOne('SELECT 1');
        $this->db->enableQueryLog();

        $this->db->setting('app.user_id', 'u-9');
        $this->db->setting('app.language', 'ar');
        $this->db->setting('app.user_id', 'u-10');

        self::assertSame([], $this->db->getQueryLog(), 'nothing sent yet');

        $seen = $this->db->selectOne("SELECT current_setting('app.user_id', true) AS u, current_setting('app.language', true) AS l");
        $sent = array_column($this->db->flushQueryLog(), 'query');

        self::assertSame(['u' => 'u-10', 'l' => 'ar'], $seen);
        self::assertCount(2, $sent);
        self::assertSame('SELECT set_config(?, ?, false), set_config(?, ?, false)', $sent[0]);

        $this->db->selectOne('SELECT 1');
        self::assertSame(['SELECT 1'], array_column($this->db->flushQueryLog(), 'query'), 'nothing sent twice');
    }

    #[Test]
    public function after_a_reconnect_every_value_is_sent_again_before_the_retried_statement(): void
    {
        $this->db->setting('app.user_id', 'u-11');
        $this->db->setting('app.language', 'ar');
        $pid = $this->db->selectOne('SELECT pg_backend_pid() AS pid');
        self::assertNotNull($pid);

        $killer = new DatabaseConnection($this->config());
        $killer->selectOne('SELECT pg_terminate_backend(?)', [$pid['pid']]);
        $killer->close();

        $this->db->enableQueryLog();
        $seen = $this->db->selectOne("SELECT current_setting('app.user_id', true) AS u, current_setting('app.language', true) AS l");

        self::assertSame(['u' => 'u-11', 'l' => 'ar'], $seen);
        self::assertSame('SELECT set_config(?, ?, false), set_config(?, ?, false)', $this->db->getQueryLog()[0]['query'] ?? null);
    }

    #[Test]
    public function reset_sends_nothing_on_a_connection_nothing_was_sent_on(): void
    {
        $db = new DatabaseConnection($this->config());
        $pid = $db->getDbal()->fetchOne('SELECT pg_backend_pid()');
        self::assertTrue($db->reset());
        $cleaned = $this->lastQueryOf($pid);

        $db->setting('app.user_id', 'never-sent');

        self::assertTrue($db->reset());
        self::assertStringContainsString('RESET ALL', $cleaned);
        self::assertSame($cleaned, $this->lastQueryOf($pid), 'no round trip');

        $db->setting('app.user_id', 'sent');
        $db->selectOne('SELECT 1');
        self::assertSame('SELECT 1', $this->lastQueryOf($pid));

        self::assertTrue($db->reset());
        self::assertStringContainsString('RESET ALL', $this->lastQueryOf($pid));
        self::assertSame(['v' => ''], $db->selectOne("SELECT current_setting('app.user_id', true) AS v"));

        $db->close();
    }

    #[Test]
    public function a_setting_sent_inside_a_rolled_back_transaction_is_sent_again(): void
    {
        $this->db->setting('app.user_id', 'before');
        $this->db->selectOne('SELECT 1');

        $this->db->beginTransaction();
        $this->db->setting('app.user_id', 'inside');
        $this->db->selectOne('SELECT 1');
        $this->db->rollBack();

        self::assertSame(['v' => 'inside'], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));
    }

    #[Test]
    public function a_setting_sent_inside_a_rolled_back_savepoint_is_sent_again(): void
    {
        $seen = $this->db->transaction(function (DatabaseConnection $db): array|null {
            $db->setting('app.user_id', 'outer');
            $db->selectOne('SELECT 1');

            try {
                $db->transaction(static function (DatabaseConnection $db): never {
                    $db->setting('app.user_id', 'inner');
                    $db->selectOne('SELECT 1');

                    throw new RuntimeException('inner');
                });
            } catch (RuntimeException) {
            }

            return $db->selectOne("SELECT current_setting('app.user_id', true) AS v");
        });

        self::assertSame(['v' => 'inner'], $seen);
    }

    #[Test]
    public function a_failed_commit_leaves_no_setting_taken_for_sent(): void
    {
        $this->db->statement('CREATE TEMPORARY TABLE parents (id int PRIMARY KEY)');
        $this->db->statement('CREATE TEMPORARY TABLE children (parent_id int REFERENCES parents (id) DEFERRABLE INITIALLY DEFERRED)');
        $this->db->setting('app.user_id', 'before');
        $this->db->selectOne('SELECT 1');

        try {
            $this->db->transaction(static function (DatabaseConnection $db): void {
                $db->setting('app.user_id', 'inside');
                $db->statement('INSERT INTO children VALUES (42)');
            });
        } catch (\Throwable) {
        }

        self::assertSame(['v' => 'inside'], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));
    }

    #[Test]
    public function the_raw_socket_is_handed_out_with_the_pending_settings_sent(): void
    {
        $this->db->setting('app.user_id', 'raw');

        $statement = $this->db->getPdo()->query("SELECT current_setting('app.user_id', true)");

        self::assertNotFalse($statement);
        self::assertSame('raw', $statement->fetchColumn());
    }

    #[Test]
    public function a_name_that_is_not_two_plain_words_is_refused(): void
    {
        $this->expectException(DatabaseException::class);

        $this->db->setting("app.user_id'; DROP TABLE users; --", 'x');
    }

    #[Test]
    public function a_value_is_bound_never_written_into_the_query(): void
    {
        $this->db->setting('app.user_id', "x'); SELECT 1; --");

        self::assertSame(['v' => "x'); SELECT 1; --"], $this->db->selectOne("SELECT current_setting('app.user_id', true) AS v"));
    }

    #[Test]
    public function another_driver_is_refused(): void
    {
        $db = new DatabaseConnection(new SqliteConfig(database: ':memory:'));

        $this->expectException(DatabaseException::class);

        $db->setting('app.user_id', 'x');
    }

    /**
     * What the server last received on that backend, read from another connection.
     */
    private function lastQueryOf(mixed $pid): string
    {
        $watcher = new DatabaseConnection($this->config());
        $row = $watcher->selectOne('SELECT query FROM pg_stat_activity WHERE pid = ?', [$pid]);
        $watcher->close();

        return is_array($row) && is_string($row['query'] ?? null) ? $row['query'] : '';
    }

    private function config(bool $withReplica = false): PostgresConfig
    {
        $host = self::env('PG_HOST', '127.0.0.1');

        return new PostgresConfig(
            host: $host,
            port: (int) self::env('PG_PORT', '5432'),
            database: self::env('PG_DB', 'phpdot_test'),
            username: self::env('PG_USER', 'postgres'),
            password: self::env('PG_PASS', 'postgres'),
            options: new ConnectionOptions(read: $withReplica ? [['host' => $host]] : [], sticky: false),
        );
    }
}
