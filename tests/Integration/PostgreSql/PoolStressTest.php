<?php

declare(strict_types=1);

/**
 * The pool's one rule under stress: a borrow never sees the borrower before it. Many people share three connections
 * while connections are killed, transactions rolled back, commits made to fail and settings changed for a while;
 * every query checks the person the database sees is its own.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\DatabaseConnector;
use PHPdot\Database\Exception\ConnectionException;
use PHPdot\Database\Exception\ForeignKeyViolationException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Pool\Pool;
use PHPdot\Pool\PoolConfig;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;
use Swoole\Coroutine;
use Swoole\Coroutine\WaitGroup;
use Swoole\Runtime;
use Throwable;

#[Group('pgsql')]
#[Group('integration')]
final class PoolStressTest extends PostgreSqlTestCase
{
    private const int PEOPLE = 60;

    private const int BORROWS = 25;

    /**
     * @var list<string>
     */
    private array $mismatches = [];

    /**
     * @var array<string, int>
     */
    private array $counts = ['queries' => 0, 'kills' => 0, 'rollbacks' => 0, 'failed_commits' => 0, 'with_settings' => 0, 'connection_lost' => 0];

    protected function setUp(): void
    {
        parent::setUp();

        $this->db->unprepared('DROP TABLE IF EXISTS stress_children, stress_parents');
        $this->db->unprepared('CREATE TABLE stress_parents (id int PRIMARY KEY)');
        $this->db->unprepared('CREATE TABLE stress_children (parent_id int REFERENCES stress_parents (id) DEFERRABLE INITIALLY DEFERRED)');
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->db->unprepared('DROP TABLE IF EXISTS stress_children, stress_parents');
        }

        parent::tearDown();
    }

    #[Test]
    public function aBorrowNeverSeesTheBorrowerBeforeIt(): void
    {
        $given = getenv('STRESS_SEED');
        $seed = is_string($given) && $given !== '' ? (int) $given : random_int(1, PHP_INT_MAX);
        mt_srand($seed);
        $unexpected = [];

        Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

        try {
            Coroutine\run(function () use (&$unexpected): void {
                $pool = new Pool(new DatabaseConnector($this->config()), new PoolConfig(
                    minConnections: 3,
                    maxConnections: 3,
                    borrowTimeout: 30.0,
                    heartbeatInterval: 0.0,
                    maxIdleTime: 0.0,
                    validateOnBorrowAfterIdle: 0.0,
                ));
                $group = new WaitGroup();

                for ($person = 1; $person <= self::PEOPLE; $person++) {
                    $group->add();
                    Coroutine::create(function () use ($pool, $person, $group, &$unexpected): void {
                        try {
                            for ($borrow = 0; $borrow < self::BORROWS; $borrow++) {
                                $failure = $this->borrowOnce($pool, 'p' . $person);

                                if ($failure !== null) {
                                    $unexpected[] = $failure;
                                }
                            }
                        } finally {
                            $group->done();
                        }
                    });
                }

                $group->wait();
                $pool->close();
            });
        } finally {
            Runtime::enableCoroutine(0);
        }

        $report = sprintf('seed %d, %s', $seed, json_encode($this->counts, JSON_THROW_ON_ERROR));

        self::assertSame([], $unexpected, $report);
        self::assertSame([], $this->mismatches, $report);
        self::assertGreaterThan(3000, $this->counts['queries'], $report);
        self::assertGreaterThan(0, min($this->counts['kills'], $this->counts['rollbacks'], $this->counts['failed_commits'], $this->counts['with_settings']), $report);
        self::assertLessThanOrEqual($this->counts['kills'], $this->counts['connection_lost'], $report);
    }

    /**
     * One borrow by one person: it must first see nobody, then only itself, whatever is done to the connection.
     *
     * @return string|null An exception nobody expected, described
     */
    private function borrowOnce(Pool $pool, string $person): string|null
    {
        $db = $pool->borrow();

        if (!$db instanceof DatabaseConnection) {
            return 'the pool lent ' . get_debug_type($db);
        }

        try {
            $this->see($db, null, $person . ' borrowing');
            $db->setting('app.user_id', $person);
            $this->yield();
            $this->see($db, $person, $person);

            match (mt_rand(1, 6)) {
                1 => $this->kill($db, $person),
                2 => $this->rollBack($db, $person),
                3 => $this->failCommit($db, $person),
                4 => $this->within($db, $person),
                5 => $this->commit($db, $person),
                default => $this->see($db, $person, $person),
            };

            $this->yield();
            $this->see($db, $person, $person . ' after');

            return null;
        } catch (ConnectionException) {
            $this->counts['connection_lost']++;

            return null;
        } catch (QueryException $failure) {
            if (!self::lost($failure)) {
                return get_class($failure) . ': ' . $failure->getMessage();
            }

            $this->counts['connection_lost']++;

            return null;
        } catch (Throwable $failure) {
            return get_class($failure) . ': ' . $failure->getMessage();
        } finally {
            $pool->release($db);
        }
    }

    private function kill(DatabaseConnection $db, string $person): void
    {
        $pid = $db->selectOne('SELECT pg_backend_pid() AS pid')['pid'] ?? null;

        if (mt_rand(0, 1) === 1) {
            $db->transaction(function (DatabaseConnection $db) use ($pid, $person): void {
                $this->see($db, $person, $person . ' before a kill inside a transaction');
                $this->terminate($pid);
                $this->yield();
                $this->see($db, $person, $person . ' after a kill inside a transaction');
            });

            return;
        }

        $this->terminate($pid);
        $this->yield();
        $this->see($db, $person, $person . ' after a kill');
    }

    /**
     * Ends a backend from a connection of its own, so no two coroutines ever share the socket that kills.
     */
    private function terminate(mixed $pid): void
    {
        $admin = new DatabaseConnection($this->config());

        try {
            if ($admin->selectOne('SELECT pg_terminate_backend(?) AS ended', [$pid]) === ['ended' => true]) {
                $this->counts['kills']++;
            }
        } finally {
            $admin->close();
        }
    }

    private function rollBack(DatabaseConnection $db, string $person): void
    {
        try {
            $db->transaction(function (DatabaseConnection $db) use ($person): never {
                $db->setting('app.user_id', $person . '-inside');
                $this->see($db, $person . '-inside', $person . ' inside a rolled back transaction');
                $this->yield();

                throw new RuntimeException('rolled back');
            });
        } catch (RuntimeException) {
        }

        $this->see($db, $person . '-inside', $person . ' after a rollback undid the value it holds');
        $db->setting('app.user_id', $person);
        $this->counts['rollbacks']++;
    }

    private function failCommit(DatabaseConnection $db, string $person): void
    {
        try {
            $db->transaction(function (DatabaseConnection $db) use ($person): void {
                $db->setting('app.user_id', $person . '-doomed');
                $this->see($db, $person . '-doomed', $person . ' before a failing commit');
                $db->statement('INSERT INTO stress_children VALUES (-1)');
            });
        } catch (ForeignKeyViolationException) {
            $this->counts['failed_commits']++;
        }

        $this->see($db, $person . '-doomed', $person . ' after a failed commit undid the value it holds');
        $db->setting('app.user_id', $person);
    }

    private function within(DatabaseConnection $db, string $person): void
    {
        $db->transaction(function (DatabaseConnection $db) use ($person): void {
            $db->withSettings(['app.user_id' => $person . '-for-a-while'], function (DatabaseConnection $db) use ($person): void {
                $this->see($db, $person . '-for-a-while', $person . ' within settings');
                $this->yield();
            });
            $this->see($db, $person, $person . ' after settings');
        });

        $this->counts['with_settings']++;
    }

    private function commit(DatabaseConnection $db, string $person): void
    {
        $db->transaction(function (DatabaseConnection $db) use ($person): void {
            $this->see($db, $person, $person . ' in a transaction');
            $this->yield();
            $this->see($db, $person, $person . ' still in a transaction');
        });
    }

    private function see(DatabaseConnection $db, string|null $expected, string $where): void
    {
        $seen = $db->selectOne("SELECT NULLIF(current_setting('app.user_id', true), '') AS who")['who'] ?? null;
        $this->counts['queries']++;

        if ($seen !== $expected) {
            $this->mismatches[] = sprintf('%s saw %s', $where, var_export($seen, true));
        }
    }

    /**
     * Whether a statement failed because its connection was ended: inside a transaction the package reports it as a
     * plain QueryException, the server's own words saying why.
     */
    private static function lost(QueryException $failure): bool
    {
        return preg_match('/terminating connection due to administrator command|server closed the connection|no connection to the server/', $failure->getMessage()) === 1;
    }

    private function yield(): void
    {
        if (mt_rand(0, 2) === 0) {
            usleep(mt_rand(0, 300));
        }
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
}
