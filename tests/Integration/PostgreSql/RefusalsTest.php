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
use PHPdot\Database\Exception\DeadlockException;
use PHPdot\Database\Exception\ForeignKeyViolationException;
use PHPdot\Database\Exception\InsufficientPrivilegeException;
use PHPdot\Database\Exception\LockNotAvailableException;
use PHPdot\Database\Exception\NotNullViolationException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Exception\RefusalException;
use PHPdot\Database\Exception\SerializationFailureException;
use PHPdot\Database\Exception\UniqueViolationException;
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
        self::assertTrue(is_subclass_of(RefusalException::class, QueryException::class));
        self::assertTrue(is_subclass_of(DeadlockException::class, RefusalException::class));

        try {
            $this->db->select('SELECT * FROM a_table_that_is_not_there');
            self::fail('a missing table was not refused');
        } catch (QueryException $plain) {
            self::assertSame(QueryException::class, $plain::class);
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

    private function another(): DatabaseConnection
    {
        return new DatabaseConnection(new PostgresConfig(
            host: getenv('PG_HOST') ?: '127.0.0.1',
            port: (int) (getenv('PG_PORT') ?: 5432),
            database: getenv('PG_DB') ?: 'phpdot_test',
            username: getenv('PG_USER') ?: 'postgres',
            password: getenv('PG_PASS') ?: 'postgres',
        ));
    }
}
