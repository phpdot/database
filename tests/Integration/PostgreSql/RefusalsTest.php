<?php

declare(strict_types=1);

/**
 * What the database refuses arrives typed, with the SQLSTATE and the names it gave, so nothing
 * has to read a message. Proven against real refusals.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Connection\Postgres\PostgresConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\CheckViolationException;
use PHPdot\Database\Exception\ForeignKeyViolationException;
use PHPdot\Database\Exception\InsufficientPrivilegeException;
use PHPdot\Database\Exception\LockNotAvailableException;
use PHPdot\Database\Exception\NoDataFoundException;
use PHPdot\Database\Exception\NotNullViolationException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Exception\RefusalException;
use PHPdot\Database\Exception\SerializationFailureException;
use PHPdot\Database\Exception\UniqueViolationException;
use PHPdot\Database\RefusalMap;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('pgsql')]
#[Group('integration')]
final class RefusalsTest extends PostgreSqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->unprepared('DROP TABLE IF EXISTS refusal_notes, refusal_folders CASCADE');
        $this->db->unprepared('DROP ROLE IF EXISTS refusal_reader');
        $this->db->unprepared('CREATE TABLE refusal_folders (id INT PRIMARY KEY)');
        $this->db->unprepared('CREATE TABLE refusal_notes (
            id INT PRIMARY KEY,
            folder_id INT NOT NULL CONSTRAINT refusal_notes_folder_fk REFERENCES refusal_folders (id),
            title TEXT NOT NULL CONSTRAINT refusal_notes_title_length CHECK (char_length(title) <= 5),
            CONSTRAINT refusal_notes_title_unique UNIQUE (title)
        )');
        $this->db->insert('INSERT INTO refusal_folders VALUES (1)');
        $this->db->insert('INSERT INTO refusal_notes VALUES (1, 1, ?)', ['first']);
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->db->unprepared('DROP TABLE IF EXISTS refusal_notes, refusal_folders CASCADE');
            $this->db->unprepared('DROP ROLE IF EXISTS refusal_reader');
            $this->db->unprepared('DROP FUNCTION IF EXISTS refusal_note_title(int)');
        }

        parent::tearDown();
    }

    #[Test]
    public function aRepeatedValueNamesItsUniqueConstraint(): void
    {
        $refusal = $this->refused(UniqueViolationException::class, fn(): bool => $this->db->insert('INSERT INTO refusal_notes VALUES (2, 1, ?)', ['first']));

        self::assertSame(['23505', 'refusal_notes_title_unique'], [$refusal->getSqlState(), $refusal->getConstraint()]);
        self::assertSame('INSERT INTO refusal_notes VALUES (2, 1, ?)', $refusal->getSql());
    }

    #[Test]
    public function aRowPointingAtNothingNamesItsForeignKeyAndTable(): void
    {
        $refusal = $this->refused(ForeignKeyViolationException::class, fn(): bool => $this->db->insert('INSERT INTO refusal_notes VALUES (2, 9, ?)', ['next']));

        self::assertSame(['23503', 'refusal_notes_folder_fk', 'refusal_notes'], [$refusal->getSqlState(), $refusal->getConstraint(), $refusal->getTable()]);
    }

    #[Test]
    public function aRowSomethingStillPointsAtNamesTheForeignKey(): void
    {
        $refusal = $this->refused(ForeignKeyViolationException::class, fn(): int => $this->db->delete('DELETE FROM refusal_folders WHERE id = 1'));

        self::assertSame(['refusal_notes_folder_fk', 'refusal_folders'], [$refusal->getConstraint(), $refusal->getTable()]);
    }

    #[Test]
    public function aRowACheckRefusesNamesTheCheckAndTable(): void
    {
        $refusal = $this->refused(CheckViolationException::class, fn(): bool => $this->db->insert('INSERT INTO refusal_notes VALUES (2, 1, ?)', ['too long']));

        self::assertSame(['23514', 'refusal_notes_title_length', 'refusal_notes'], [$refusal->getSqlState(), $refusal->getConstraint(), $refusal->getTable()]);
    }

    #[Test]
    public function aNullWhereNoneIsTakenNamesTheColumnAndTable(): void
    {
        $refusal = $this->refused(NotNullViolationException::class, fn(): bool => $this->db->insert('INSERT INTO refusal_notes VALUES (2, 1, ?)', [null]));

        self::assertSame(['23502', 'title', 'refusal_notes', null], [$refusal->getSqlState(), $refusal->getColumn(), $refusal->getTable(), $refusal->getConstraint()]);
    }

    #[Test]
    public function aRoleWithoutThePrivilegeIsRefusedByName(): void
    {
        $this->db->unprepared('CREATE ROLE refusal_reader');
        $this->db->unprepared('SET ROLE refusal_reader');

        try {
            $refusal = $this->refused(InsufficientPrivilegeException::class, fn(): int => $this->db->delete('DELETE FROM refusal_notes'));
        } finally {
            $this->db->unprepared('RESET ROLE');
        }

        self::assertSame(['42501', 'refusal_notes'], [$refusal->getSqlState(), $refusal->getTable()]);
    }

    #[Test]
    public function aLockHeldElsewhereIsRefusedWhenAskedWithoutWaiting(): void
    {
        $other = $this->another();
        $other->beginTransaction();
        $other->select('SELECT id FROM refusal_notes WHERE id = 1 FOR UPDATE');

        try {
            $refusal = $this->refused(LockNotAvailableException::class, fn(): mixed => $this->db->select('SELECT id FROM refusal_notes WHERE id = 1 FOR UPDATE NOWAIT'));
        } finally {
            $other->rollBack();
        }

        self::assertSame(['55P03', 'refusal_notes'], [$refusal->getSqlState(), $refusal->getTable()]);
    }

    #[Test]
    public function aTransactionThatCannotBeSerializedIsRefusedAsOne(): void
    {
        $other = $this->another();
        $this->db->beginTransaction();
        $this->db->unprepared('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ');
        $this->db->select('SELECT title FROM refusal_notes WHERE id = 1');
        $other->update('UPDATE refusal_notes SET title = ? WHERE id = 1', ['other']);

        try {
            $refusal = $this->refused(SerializationFailureException::class, fn(): int => $this->db->update('UPDATE refusal_notes SET title = ? WHERE id = 1', ['mine']));
        } finally {
            $this->db->rollBack();
        }

        self::assertSame('40001', $refusal->getSqlState());
    }

    #[Test]
    public function everyRefusalIsStillAQueryExceptionAndAnythingElseStaysPlain(): void
    {
        try {
            $this->db->select('SELECT * FROM a_table_that_is_not_there');
            self::fail('a missing table was not refused');
        } catch (QueryException $plain) {
            self::assertSame(QueryException::class, $plain::class);
        }
    }

    #[Test]
    public function aFunctionsMissingOrNotYoursIsRefusedAsNoDataFound(): void
    {
        $this->noteFunction();

        $refusal = $this->refused(NoDataFoundException::class, fn(): mixed => $this->db->selectOne('SELECT refusal_note_title(?) AS title', [99]));

        self::assertSame('P0002', $refusal->getSqlState());
        self::assertSame(['title' => 'first'], $this->db->selectOne('SELECT refusal_note_title(?) AS title', [1]));
    }

    /**
     * @return iterable<string, array{string, string, string|null}>
     */
    public static function mapped(): iterable
    {
        yield 'a unique violation, by its index' => ['unique', 'title_taken', 'title'];
        yield 'a foreign key, by its name' => ['foreignKey', 'folder_unknown', 'folder_id'];
        yield 'a check, by its name' => ['check', 'title_invalid', 'title'];
        yield 'an insufficient privilege' => ['privilege', 'forbidden', null];
        yield 'a function\'s no_data_found' => ['noData', 'not_found', null];
    }

    #[Test]
    #[DataProvider('mapped')]
    public function aRefusalBecomesTheModulesErrorOnTheFieldItsConstraintNames(string $refused, string $error, string|null $field): void
    {
        self::assertSame([$error, $field], $this->map()->read($this->provoke($refused)));
    }

    #[Test]
    public function aRefusalAtCommitIsTheSameTypedRefusalAndTheMapReadsIt(): void
    {
        $this->db->unprepared('ALTER TABLE refusal_notes ALTER CONSTRAINT refusal_notes_folder_fk DEFERRABLE INITIALLY DEFERRED');

        $refusal = $this->refused(ForeignKeyViolationException::class, fn(): bool => $this->db->transaction(static fn(DatabaseConnection $db): bool => $db->insert('INSERT INTO refusal_notes VALUES (2, 9, ?)', ['late'])));

        self::assertSame(['23503', 'COMMIT'], [$refusal->getSqlState(), $refusal->getSql()]);
        self::assertSame(['folder_unknown', 'folder_id'], $this->map()->read($refusal));
        self::assertSame(0, $this->db->transactionLevel());
        self::assertSame(['n' => 1], $this->db->selectOne('SELECT count(*) AS n FROM refusal_notes'));
    }

    #[Test]
    public function theMapTellsWhichConstraintsItNamesByKind(): void
    {
        self::assertSame([
            'unique' => ['refusal_notes_title_unique'],
            'foreignKey' => ['refusal_notes_folder_fk'],
            'check' => ['refusal_notes_title_length'],
        ], $this->map()->constraints());
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function unmapped(): iterable
    {
        yield 'a refusal of a kind the map has no list for' => ['notNull'];
        yield 'a constraint the map does not name' => ['unlisted'];
    }

    #[Test]
    #[DataProvider('unmapped')]
    public function aRefusalTheMapDoesNotNameIsThrownAgain(string $refused): void
    {
        $refusal = $this->provoke($refused);

        try {
            $this->map()->read($refusal);
            self::fail('A refusal the map does not name was read.');
        } catch (RefusalException $thrown) {
            self::assertSame($refusal, $thrown);
        }
    }

    /**
     * @template T of RefusalException
     *
     * @param class-string<T> $as
     * @param callable(): mixed $statement
     *
     * @return T
     */
    private function refused(string $as, callable $statement): RefusalException
    {
        try {
            $statement();
        } catch (QueryException $refusal) {
            self::assertInstanceOf($as, $refusal);

            return $refusal;
        }

        self::fail('the database refused nothing');
    }

    /**
     * @return RefusalMap<string>
     */
    private function map(): RefusalMap
    {
        return new RefusalMap(
            forbidden: 'forbidden',
            notFound: 'not_found',
            unique: ['refusal_notes_title_unique' => ['title_taken', 'title']],
            foreignKey: ['refusal_notes_folder_fk' => ['folder_unknown', 'folder_id']],
            check: ['refusal_notes_title_length' => ['title_invalid', 'title']],
        );
    }

    private function provoke(string $refused): RefusalException
    {
        if ($refused === 'privilege') {
            $this->db->unprepared('CREATE ROLE refusal_reader');
            $this->db->unprepared('SET ROLE refusal_reader');

            try {
                return $this->refused(InsufficientPrivilegeException::class, fn(): int => $this->db->delete('DELETE FROM refusal_notes'));
            } finally {
                $this->db->unprepared('RESET ROLE');
            }
        }

        if ($refused === 'noData') {
            $this->noteFunction();

            return $this->refused(NoDataFoundException::class, fn(): mixed => $this->db->selectOne('SELECT refusal_note_title(?)', [99]));
        }

        if ($refused === 'unlisted') {
            $this->db->unprepared('ALTER TABLE refusal_notes ADD CONSTRAINT refusal_notes_id_small CHECK (id < 100)');

            return $this->refused(CheckViolationException::class, fn(): bool => $this->db->insert('INSERT INTO refusal_notes VALUES (100, 1, ?)', ['x']));
        }

        [$class, $row] = match ($refused) {
            'unique' => [UniqueViolationException::class, [2, 1, 'first']],
            'foreignKey' => [ForeignKeyViolationException::class, [2, 9, 'x']],
            'check' => [CheckViolationException::class, [2, 1, 'too long']],
            default => [NotNullViolationException::class, [2, 1, null]],
        };

        return $this->refused($class, fn(): bool => $this->db->insert('INSERT INTO refusal_notes VALUES (?, ?, ?)', $row));
    }

    private function noteFunction(): void
    {
        $this->db->unprepared("CREATE OR REPLACE FUNCTION refusal_note_title(wanted int) RETURNS text LANGUAGE plpgsql AS \$\$
            DECLARE found text;
            BEGIN
                SELECT title INTO found FROM refusal_notes WHERE id = wanted;
                IF found IS NULL THEN
                    RAISE no_data_found USING MESSAGE = 'The note is not there or not yours.', DETAIL = coalesce(wanted::text, '');
                END IF;
                RETURN found;
            END
        \$\$");
    }

    private function another(): DatabaseConnection
    {
        return new DatabaseConnection(new PostgresConfig(
            host: self::env('PG_HOST', '127.0.0.1'),
            port: (int) self::env('PG_PORT', '5432'),
            database: self::env('PG_DB', 'phpdot_test'),
            username: self::env('PG_USER', 'postgres'),
            password: self::env('PG_PASS', 'postgres'),
        ));
    }
}
