<?php

declare(strict_types=1);

/**
 * A connection keeps the statements it prepared: what the server itself says it holds (`pg_prepared_statements`), what
 * goes and when, what a change of a table does to them, and that nothing of one borrower is in what the next one reads.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use Closure;
use Pdo\Pgsql;
use PHPdot\Database\Connection\ConnectionOptions;
use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\Connection\Postgres\Statements\KeptStatements;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Exception\UniqueViolationException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use Swoole\Coroutine;
use Swoole\Runtime;

#[Group('pgsql')]
#[Group('integration')]
final class KeptStatementsTest extends PostgreSqlTestCase
{
    private const string ROLE = 'phpdot_kept_probe';

    private const string MINE = 'SELECT owner FROM kept_notes WHERE id > ? ORDER BY id';

    protected function setUp(): void
    {
        parent::setUp();

        $this->dropAll();
        $this->db->unprepared('CREATE TABLE kept_notes (id int PRIMARY KEY, owner text NOT NULL)');
        $this->db->unprepared("INSERT INTO kept_notes SELECT n, CASE n % 2 WHEN 0 THEN 'ann' ELSE 'bob' END FROM generate_series(1, 40) n");
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->dropAll();
        }

        parent::tearDown();
    }

    #[Test]
    public function theSameQuestionIsPreparedOnce(): void
    {
        foreach ([1, 2, 3] as $id) {
            self::assertCount(40 - $id, $this->db->select(self::MINE, [$id])->all());
        }

        $held = $this->held($this->db);
        self::assertSame(1, count(array_keys(array_column($held, 'statement'), $this->numbered(self::MINE), true)));
        self::assertSame(3, $this->runs($held, $this->numbered(self::MINE)));
    }

    #[Test]
    public function aQuestionWithNoValueIsKeptToo(): void
    {
        $this->db->select('SELECT count(*) FROM kept_notes');
        $this->db->select('SELECT count(*) FROM kept_notes');

        self::assertSame(2, $this->runs($this->held($this->db), 'SELECT count(*) FROM kept_notes'));
    }

    #[Test]
    public function aWriteIsKeptAndSaysWhatItChanged(): void
    {
        $sql = 'UPDATE kept_notes SET owner = ? WHERE id = ?';

        self::assertSame(1, $this->db->update($sql, ['cat', 1]));
        self::assertSame(0, $this->db->update($sql, ['cat', 100]));
        self::assertSame(1, $this->db->update($sql, ['dan', 2]));
        self::assertSame(3, $this->runs($this->held($this->db), $this->numbered($sql)));
    }

    #[Test]
    public function whatIsNoQuestionIsNotKept(): void
    {
        $this->db->statement("SET statement_timeout = '7s'");
        $this->db->unprepared('SELECT 1; SELECT 2');
        $this->db->select('SHOW statement_timeout');

        self::assertSame([], $this->held($this->db));
    }

    #[Test]
    public function aQueryPlannedWithItsValuesIsNotKept(): void
    {
        $query = $this->db->table('kept_notes')->where('id', '>', 1)->orderBy('id')->plannedWithItsValues();

        self::assertCount(39, $query->get()->all());
        self::assertSame(39, $query->count());
        self::assertTrue($query->exists());
        self::assertSame(['id' => 2, 'owner' => 'ann'], $query->first());
        self::assertSame([], $this->held($this->db));
    }

    /**
     * EXPLAIN always looks at the values, so what a real run took is asked of `auto_explain`.
     */
    #[Test]
    public function aQueryPlannedWithItsValuesIsSoWhereTheServerPlansForAnyValue(): void
    {
        $native = $this->native();
        $native->exec("LOAD 'auto_explain'");
        $native->exec('SET auto_explain.log_min_duration = 0');
        $native->exec('SET auto_explain.log_level = notice');
        $native->exec('SET auto_explain.log_format = text');
        $native->exec('SET enable_seqscan = off');
        $native->exec('SET plan_cache_mode = force_generic_plan');
        $said = '';
        $native->setNoticeCallback(static function (string $notice) use (&$said): void {
            $said .= $notice;
        });

        self::assertSame(['id' => 7, 'owner' => 'bob'], $this->db->table('kept_notes')->where('id', 7)->first());
        self::assertStringContainsString('(id = $1)', $said);

        $said = '';
        self::assertSame(['id' => 7, 'owner' => 'bob'], $this->db->table('kept_notes')->where('id', 7)->plannedWithItsValues()->first());
        self::assertStringContainsString('(id = 7)', $said);

        $said = '';
        self::assertSame(['id' => 7, 'owner' => 'bob'], $this->db->table('kept_notes')->where('id', 7)->first());
        self::assertStringContainsString('(id = $1)', $said);
    }

    #[Test]
    public function aQueryPlannedWithItsValuesReadsEachValueAsAnyOther(): void
    {
        $values = [41, false, "o'ne\\ ? :x \$1 -- /*", null, '{01a2987e-c6a3-7f27-b543-50c67570b0a7}', -3, 'سر', 1.5];
        $sql = 'SELECT ?::int + 1 AS n, ?::bool AS f, ?::text AS a, ?::text AS z, ?::uuid[] AS u, 1 - ?::int AS less, ?::text AS uni, ?::numeric AS part';
        $asked = $this->db->selectOne($sql, $values);

        self::assertSame($values[2], $asked['a'] ?? null);
        self::assertSame($asked, $this->db->selectOne($sql . ' ' . KeptStatements::WITH_VALUES, $values));
    }

    /**
     * @return iterable<string, array{mixed}>
     */
    public static function first(): iterable
    {
        yield 'a negative number' => [-3];
        yield 'a number' => [3];
        yield 'the smallest there is' => [PHP_INT_MIN + 1];
        yield 'one with a part' => [-1.5];
        yield 'one as text' => ['-3'];
        yield 'nothing' => [null];
    }

    #[Test]
    #[DataProvider('first')]
    public function noValueOfAQueryPlannedWithThemIsReadAsSql(mixed $first): void
    {
        $sql = 'SELECT 10 -?::numeric AS n, ?::text AS a, ?::bool AS b, -?::numeric AS m';

        foreach (["\n , 'read as SQL' AS a, true AS b, 1 AS m -- ", '*/ /*', "'", '\\', '$1'] as $text) {
            $values = [$first, $text, true, $first];
            $asked = $this->db->selectOne($sql, $values);
            self::assertSame($text, $asked['a'] ?? null);
            self::assertSame($asked, $this->db->selectOne($sql . ' ' . KeptStatements::WITH_VALUES, $values));
        }
    }

    #[Test]
    public function aTextTheServerCannotReadIsRefusedByAQueryPlannedWithItsValuesToo(): void
    {
        foreach (["x\xffy", "a\xc3", "\xff' OR true -- "] as $text) {
            foreach (['', ' ' . KeptStatements::WITH_VALUES] as $marked) {
                try {
                    $this->db->select('SELECT id FROM kept_notes WHERE owner <> ?' . $marked, [$text]);
                    self::fail('it is no text' . $marked);
                } catch (QueryException) {
                }
            }
        }

        self::assertSame('ann', $this->db->selectOne(self::MINE . ' ' . KeptStatements::WITH_VALUES, [1])['owner'] ?? null, 'the next one is asked as ever');
    }

    #[Test]
    public function aWritePlannedWithItsValuesIsDoneOrRefused(): void
    {
        $sql = 'UPDATE kept_notes SET owner = ? WHERE id = ? ' . KeptStatements::WITH_VALUES;
        self::assertSame(1, $this->db->affectingStatement($sql, ["o'ne", 1]));

        foreach ([false, true] as $isInside) {
            if ($isInside) {
                $this->db->beginTransaction();
            }

            try {
                $this->db->affectingStatement($sql, ["x\xffy", 1]);
                self::fail('it is no text');
            } catch (QueryException) {
            }

            if ($isInside) {
                $this->db->rollBack();
            }
        }

        self::assertSame("o'ne", $this->db->selectOne('SELECT owner FROM kept_notes WHERE id = ?', [1])['owner'] ?? null);
    }

    #[Test]
    public function theyOutliveTheBorrower(): void
    {
        $this->db->select(self::MINE, [1]);
        self::assertTrue($this->db->reset());
        $this->db->select(self::MINE, [1]);

        self::assertSame(2, $this->runs($this->held($this->db), $this->numbered(self::MINE)));
    }

    /**
     * Asked as somebody the policies bind, with one plan made for anybody: whoever asks reads theirs alone.
     */
    #[Test]
    public function aBorrowerNeverReadsWhatTheOneBeforeCouldSee(): void
    {
        $db = $this->bound();

        try {
            foreach (['ann', 'bob', 'bob', 'ann', '', 'ann', 'bob', '', 'ann'] as $who) {
                if ($who !== '') {
                    $db->setting('app.user_id', $who);
                }

                $read = array_column($db->select(self::MINE, [0])->all(), 'owner');
                self::assertSame($who === '' ? [] : array_fill(0, 20, $who), $read);
                self::assertTrue($db->reset());
            }

            $held = $this->held($db);
            self::assertSame(9, $this->runs($held, $this->numbered(self::MINE)));
            self::assertSame([9], array_column(array_filter($held, fn(array $one): bool => $one['statement'] === $this->numbered(self::MINE)), 'generic_plans'), 'one plan, made for anybody');
        } finally {
            $db->close();
        }
    }

    #[Test]
    public function theOneUsedLongestAgoGoesFirst(): void
    {
        $db = $this->connection(new ConnectionOptions(keptStatements: 3));
        $sql = static fn(int $n): string => 'SELECT ' . $n . ' + ?::int AS n';

        foreach ([1, 2, 3, 1, 4] as $n) {
            self::assertSame(['n' => $n + 1], $db->selectOne($sql($n), [1]));
        }

        $held = array_column($db->select("SELECT statement FROM pg_prepared_statements WHERE statement LIKE 'SELECT _ + %' ORDER BY prepare_time")->all(), 'statement');
        sort($held);
        self::assertSame(['SELECT 1 + $1::int AS n', 'SELECT 3 + $1::int AS n', 'SELECT 4 + $1::int AS n'], $held);
        $db->close();
    }

    #[Test]
    public function noneIsKeptWhenToldSo(): void
    {
        $db = $this->connection(new ConnectionOptions(keptStatements: 0));
        $db->select(self::MINE, [1]);
        $db->select(self::MINE, [1]);

        self::assertSame([], $this->held($db));
        $db->close();
    }

    #[Test]
    public function aTableThatChangedIsAskedAnew(): void
    {
        $this->db->select('SELECT * FROM kept_notes WHERE id = ?', [1]);
        $this->elsewhere('ALTER TABLE kept_notes ADD COLUMN words text NOT NULL DEFAULT \'none\'');

        self::assertSame(['id' => 1, 'owner' => 'bob', 'words' => 'none'], $this->db->selectOne('SELECT * FROM kept_notes WHERE id = ?', [1]));
    }

    #[Test]
    public function aColumnOfAnotherTypeTakesItsValuesAtOnce(): void
    {
        $sql = 'UPDATE kept_notes SET id = ? WHERE id = ?';
        self::assertSame(1, $this->db->affectingStatement($sql, [101, 1]));
        $this->elsewhere('ALTER TABLE kept_notes ALTER COLUMN id TYPE bigint');

        self::assertSame(1, $this->db->affectingStatement($sql, [5_000_000_000, 101]));
        self::assertSame('bob', $this->db->selectOne('SELECT owner FROM kept_notes WHERE id = ?', [5_000_000_000])['owner'] ?? null);
    }

    #[Test]
    public function insideATransactionAValueRefusedByAnOldStatementIsTakenAfterIt(): void
    {
        $sql = 'UPDATE kept_notes SET id = ? WHERE id = ?';
        $this->db->affectingStatement($sql, [101, 1]);
        $this->elsewhere('ALTER TABLE kept_notes ALTER COLUMN id TYPE bigint');
        $this->db->beginTransaction();

        try {
            $this->db->affectingStatement($sql, [5_000_000_000, 101]);
            self::fail('the transaction ended by it');
        } catch (QueryException) {
        }

        $this->db->rollBack();
        self::assertSame(1, $this->db->affectingStatement($sql, [5_000_000_000, 101]));
    }

    #[Test]
    public function aValueThatIsWrongIsStillRefused(): void
    {
        $sql = 'SELECT owner FROM kept_notes WHERE id = ?::int';
        $this->db->select($sql, [1]);

        try {
            $this->db->select($sql, ['no number']);
            self::fail('it is no number');
        } catch (QueryException) {
        }

        self::assertSame('ann', $this->db->selectOne($sql, [2])['owner'] ?? null);
    }

    #[Test]
    public function insideATransactionTheRefusalIsTheCallersAndNoneIsKeptAfter(): void
    {
        $sql = 'SELECT * FROM kept_notes WHERE id = ?';
        $this->db->select($sql, [1]);
        $this->db->select(self::MINE, [1]);
        $this->elsewhere('ALTER TABLE kept_notes ADD COLUMN words text');
        $this->db->beginTransaction();

        try {
            $this->db->select($sql, [1]);
            self::fail('The refusal is not hidden.');
        } catch (QueryException $refused) {
            self::assertStringContainsString('SQLSTATE[0A000]', $refused->getMessage());
        }

        $this->db->rollBack();
        self::assertSame(['id' => 1, 'owner' => 'bob', 'words' => null], $this->db->selectOne($sql, [1]));
        self::assertSame([$this->numbered($sql)], array_column($this->held($this->db), 'statement'), 'the other one is gone on the server too');
    }

    #[Test]
    public function afterARefusalInASavepointTheTransactionGoesOn(): void
    {
        $sql = 'SELECT * FROM kept_notes WHERE id = ?';
        $this->db->select($sql, [1]);
        $this->elsewhere('ALTER TABLE kept_notes ADD COLUMN words text');

        $this->db->transaction(function () use ($sql): void {
            try {
                $this->db->transaction(fn(): mixed => $this->db->select($sql, [1]));
                self::fail('The refusal is not hidden.');
            } catch (QueryException) {
            }

            self::assertSame(['id' => 1, 'owner' => 'bob', 'words' => null], $this->db->selectOne($sql, [1]));
        });

        self::assertSame(['id' => 2, 'owner' => 'ann', 'words' => null], $this->db->selectOne($sql, [2]));
    }

    #[Test]
    public function whatElseDroppedThemIsNoFailure(): void
    {
        $this->db->select(self::MINE, [1]);
        $this->db->unprepared('DEALLOCATE ALL');

        self::assertCount(39, $this->db->select(self::MINE, [1])->all());
    }

    /**
     * The value of whoever ran it before is still bound to it.
     */
    #[Test]
    public function aValueThatIsNotGivenIsAnErrorAndNeverTheOneBefore(): void
    {
        $sql = 'SELECT owner FROM kept_notes WHERE id = ? AND owner = ?';
        self::assertSame(['owner' => 'bob'], $this->db->selectOne($sql, [1, 'bob']));

        $this->expectException(QueryException::class);
        $this->db->selectOne($sql, [1]);
    }

    #[Test]
    public function anAnswerStillBeingReadIsLeftAlone(): void
    {
        $dbal = $this->db->getDbal();
        $first = $dbal->executeQuery('SELECT id FROM kept_notes WHERE id <= ? ORDER BY id', [3]);
        self::assertSame(1, $first->fetchOne());
        $second = $dbal->executeQuery('SELECT id FROM kept_notes WHERE id <= ? ORDER BY id', [1]);

        self::assertSame([1], $second->fetchFirstColumn());
        self::assertSame([2, 3], $first->fetchFirstColumn());
    }

    #[Test]
    public function twoMadeOfTheSameSqlKeepTheirOwnValues(): void
    {
        $dbal = $this->db->getDbal();
        $one = $dbal->prepare('SELECT ?::text AS said');
        $two = $dbal->prepare('SELECT ?::text AS said');
        $one->bindValue(1, 'one');
        $two->bindValue(1, 'two');

        self::assertSame('one', $one->executeQuery()->fetchOne());
        self::assertSame('two', $two->executeQuery()->fetchOne());
    }

    #[Test]
    public function aValueMayBeOfAnotherKindEachTime(): void
    {
        $sql = 'SELECT ?::text AS said';

        self::assertSame(['said' => null], $this->db->selectOne($sql, [null]));
        self::assertSame(['said' => '7'], $this->db->selectOne($sql, [7]));
        self::assertSame(['said' => 'x'], $this->db->selectOne($sql, ['x']));
        self::assertSame(['said' => null], $this->db->selectOne($sql, [null]));
    }

    #[Test]
    public function aRefusedWriteIsAsItWasAndTheStatementStays(): void
    {
        $sql = 'INSERT INTO kept_notes (id, owner) VALUES (?, ?)';
        $this->db->insert($sql, [50, 'ann']);

        try {
            $this->db->insert($sql, [50, 'ann']);
            self::fail('The key is taken.');
        } catch (UniqueViolationException $refused) {
            self::assertSame('kept_notes_pkey', $refused->getConstraint());
        }

        self::assertTrue($this->db->insert($sql, [51, 'ann']));
    }

    /**
     * @return iterable<string, array{Closure(Closure(): void): void}>
     */
    public static function places(): iterable
    {
        yield 'outside a coroutine' => [static function (Closure $work): void {
            $work();
        }];
        yield 'inside one' => [static function (Closure $work): void {
            Runtime::enableCoroutine(SWOOLE_HOOK_ALL);

            try {
                $failed = null;
                Coroutine\run(static function () use ($work, &$failed): void {
                    try {
                        $work();
                    } catch (\Throwable $failure) {
                        $failed = $failure;
                    }
                });

                if ($failed !== null) {
                    throw $failed;
                }
            } finally {
                Runtime::enableCoroutine(0);
            }
        }];
    }

    /**
     * @param Closure(Closure(): void): void $in
     */
    #[Test]
    #[DataProvider('places')]
    public function aLostConnectionTakesItsStatementsWithIt(Closure $in): void
    {
        $in(function (): void {
            $db = $this->connection();

            foreach ([1, 2, 3] as $n) {
                $db->select(self::MINE, [$n]);
                $db->select('SELECT ' . $n . ' + ?::int', [$n]);
            }

            $pid = $db->selectOne('SELECT pg_backend_pid() AS pid')['pid'] ?? 0;
            $this->elsewhere('SELECT pg_terminate_backend(' . (is_int($pid) ? $pid : 0) . ')');
            usleep(100_000);

            self::assertCount(39, $db->select(self::MINE, [1])->all());
            self::assertSame(1, $this->runs($this->held($db), $this->numbered(self::MINE)));
            $db->close();
        });
    }

    /**
     * The server's own words for what it holds, less the question itself.
     *
     * @return list<array<string, mixed>>
     */
    private function held(DatabaseConnection $db): array
    {
        return array_values(array_filter(
            $db->select('SELECT statement, generic_plans, custom_plans FROM pg_prepared_statements ORDER BY prepare_time')->all(),
            static fn(array $one): bool => !str_contains(is_string($one['statement']) ? $one['statement'] : '', 'pg_prepared_statements') && !in_array($one['statement'], ['SELECT 1'], true),
        ));
    }

    /**
     * @param list<array<string, mixed>> $held
     */
    private function runs(array $held, string $sql): int
    {
        $runs = 0;

        foreach ($held as $one) {
            if ($one['statement'] === $sql) {
                $runs += (is_int($one['generic_plans']) ? $one['generic_plans'] : 0) + (is_int($one['custom_plans']) ? $one['custom_plans'] : 0);
            }
        }

        return $runs;
    }

    private function native(): Pgsql
    {
        $native = $this->db->getPdo();
        self::assertInstanceOf(Pgsql::class, $native);

        return $native;
    }

    private function numbered(string $sql): string
    {
        $n = 0;

        return (string) preg_replace_callback('/\?/', static function () use (&$n): string {
            return '$' . ++$n;
        }, $sql);
    }

    /**
     * A migration, by somebody else's connection.
     */
    private function elsewhere(string $sql): void
    {
        $other = $this->connection();
        $other->unprepared($sql);
        $other->close();
    }

    private function connection(ConnectionOptions $options = new ConnectionOptions(), string|null $as = null): DatabaseConnection
    {
        return new DatabaseConnection(new PostgresConfig(
            host: self::env('PG_HOST', '127.0.0.1'),
            port: (int) self::env('PG_PORT', '5432'),
            database: self::env('PG_DB', 'phpdot_test'),
            username: $as ?? self::env('PG_USER', 'postgres'),
            password: $as ?? self::env('PG_PASS', 'postgres'),
            options: $options,
        ));
    }

    /**
     * Somebody who owns nothing, so the policies hold for them; every statement of theirs has one plan for anybody.
     */
    private function bound(): DatabaseConnection
    {
        $this->db->unprepared('CREATE ROLE ' . self::ROLE . " LOGIN NOBYPASSRLS PASSWORD '" . self::ROLE . "'");
        $this->db->unprepared('ALTER ROLE ' . self::ROLE . ' SET plan_cache_mode = force_generic_plan');
        $this->db->unprepared('GRANT SELECT ON kept_notes TO ' . self::ROLE);
        $this->db->unprepared('ALTER TABLE kept_notes ENABLE ROW LEVEL SECURITY');
        $this->db->unprepared('ALTER TABLE kept_notes FORCE ROW LEVEL SECURITY');
        $this->db->unprepared("CREATE POLICY kept_notes_mine ON kept_notes USING (owner = current_setting('app.user_id', true))");

        return $this->connection(as: self::ROLE);
    }

    private function dropAll(): void
    {
        $this->db->unprepared('DROP TABLE IF EXISTS kept_notes');
        $this->db->unprepared('DROP ROLE IF EXISTS ' . self::ROLE);
    }
}
