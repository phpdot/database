<?php

declare(strict_types=1);

/**
 * A migration changes the rows of a table under FORCE row security through withoutForcedRowSecurity(): the rows
 * change, FORCE is back afterwards, and back too when the work fails.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Exception\SchemaException;
use PHPdot\Database\Exception\UniqueViolationException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;
use RuntimeException;

#[Group('pgsql')]
#[Group('integration')]
final class ForcedRowSecurityTest extends PostgreSqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->drop();
        $this->db->unprepared('CREATE ROLE forced_owner NOLOGIN');
        $this->db->unprepared('CREATE TABLE forced_notes (id int PRIMARY KEY, status text NOT NULL)');
        $this->db->unprepared("INSERT INTO forced_notes VALUES (1, 'old'), (2, 'old')");
        $this->db->unprepared('ALTER TABLE forced_notes OWNER TO forced_owner');
        $this->db->unprepared('ALTER TABLE forced_notes ENABLE ROW LEVEL SECURITY');
        $this->db->unprepared('ALTER TABLE forced_notes FORCE ROW LEVEL SECURITY');
        $this->db->unprepared("CREATE POLICY forced_notes_nobody ON forced_notes USING (current_setting('app.user_id', true) = 'someone')");
        $this->db->unprepared('SET ROLE forced_owner');
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->db->unprepared('RESET ROLE');
            $this->drop();
        }

        parent::tearDown();
    }

    #[Test]
    public function underForceAMigrationsUpdateSilentlyMatchesNothing(): void
    {
        self::assertSame(0, $this->archive());
    }

    #[Test]
    public function theRowsChangeAndForceIsBackAfterwards(): void
    {
        $changed = $this->db->schema()->withoutForcedRowSecurity('forced_notes', fn(): int => $this->archive());

        self::assertSame(2, $changed);
        self::assertTrue($this->forced());
        self::assertSame(0, $this->archive());

        $this->db->unprepared('RESET ROLE');
        self::assertSame(['archived'], array_column($this->db->select('SELECT DISTINCT status FROM forced_notes')->toArray(), 'status'));
    }

    #[Test]
    public function insideTheMigrationsOwnTransactionItIsPartOfIt(): void
    {
        $this->db->transaction(function (): void {
            $this->db->schema()->withoutForcedRowSecurity('forced_notes', fn(): int => $this->archive());

            self::assertTrue($this->forced());
        });

        $this->db->unprepared('RESET ROLE');
        self::assertSame(['status' => 'archived'], $this->db->selectOne('SELECT status FROM forced_notes WHERE id = 1'));
    }

    #[Test]
    public function aWorkThatThrowsLeavesForceAndTheRowsAsTheyWere(): void
    {
        $failed = null;

        try {
            $this->db->schema()->withoutForcedRowSecurity('forced_notes', function (): int {
                $this->archive();

                throw new RuntimeException('the work failed');
            });
        } catch (RuntimeException $thrown) {
            $failed = $thrown->getMessage();
        }

        self::assertSame('the work failed', $failed);

        self::assertTrue($this->forced());
        $this->db->unprepared('RESET ROLE');
        self::assertSame(['status' => 'old'], $this->db->selectOne('SELECT status FROM forced_notes WHERE id = 1'));
    }

    #[Test]
    public function aWorkThatThrowsInsideTheMigrationsTransactionIsUndoneAloneAndTheRestCommits(): void
    {
        $this->db->transaction(function (): void {
            $this->db->schema()->withoutForcedRowSecurity('forced_notes', fn(): int => $this->db->update("UPDATE forced_notes SET status = 'archived' WHERE id = 1"));

            try {
                $this->db->schema()->withoutForcedRowSecurity('forced_notes', function (): int {
                    $this->db->update("UPDATE forced_notes SET status = 'archived' WHERE id = 2");

                    throw new RuntimeException('the work failed');
                });
            } catch (RuntimeException) {
            }

            self::assertTrue($this->forced());
        });

        self::assertTrue($this->forced());
        $this->db->unprepared('RESET ROLE');
        self::assertSame([['id' => 1, 'status' => 'archived'], ['id' => 2, 'status' => 'old']], $this->db->select('SELECT id, status FROM forced_notes ORDER BY id')->toArray());
    }

    #[Test]
    public function aStatementTheDatabaseRefusesSurfacesAsItselfWithForceBack(): void
    {
        $this->expectException(UniqueViolationException::class);

        try {
            $this->db->schema()->withoutForcedRowSecurity('forced_notes', function (): void {
                $this->db->update('UPDATE forced_notes SET id = 1');
            });
        } finally {
            self::assertTrue($this->forced());
        }
    }

    #[Test]
    public function aTableWithoutForceRunsTheWorkAsItIs(): void
    {
        $this->db->unprepared('ALTER TABLE forced_notes NO FORCE ROW LEVEL SECURITY');

        $changed = $this->db->schema()->withoutForcedRowSecurity('forced_notes', fn(): int => $this->archive());

        self::assertSame(2, $changed);
        self::assertFalse($this->forced());
    }

    #[Test]
    public function aTableThatDoesNotExistIsRefused(): void
    {
        $this->expectException(SchemaException::class);

        $this->db->schema()->withoutForcedRowSecurity('forced_nothing', static fn(): null => null);
    }

    private function archive(): int
    {
        return $this->db->update("UPDATE forced_notes SET status = 'archived' WHERE status = 'old'");
    }

    private function forced(): bool
    {
        return $this->db->selectOne("SELECT relforcerowsecurity AS forced FROM pg_class WHERE relname = 'forced_notes'") === ['forced' => true];
    }

    private function drop(): void
    {
        $this->db->unprepared('RESET ROLE');
        $this->db->unprepared('DROP TABLE IF EXISTS forced_notes');
        $this->db->unprepared('DROP ROLE IF EXISTS forced_owner');
    }
}
