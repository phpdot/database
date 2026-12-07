<?php

declare(strict_types=1);

/**
 * Migrator over year and month folders: one batch per run, and every operation reaches the files in the folders.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit\Migration;

use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\MigrationException;
use PHPdot\Database\Migration\MigrationRepository;
use PHPdot\Database\Migration\Migrator;
use PHPdot\Database\Tests\Support\MigrationTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MigratorFoldersTest extends TestCase
{
    private const string NOVEMBER = '2026_11_12_000001_the_first_thing_happens';
    private const string DECEMBER = '2026_12_01_000001_the_second_thing_happens';
    private const string JANUARY = '2027_01_03_000001_a_later_thing_happens';

    private DatabaseConnection $connection;
    private MigrationRepository $repository;
    private Migrator $migrator;
    private MigrationTree $tree;

    protected function setUp(): void
    {
        $this->connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        $this->repository = new MigrationRepository($this->connection);
        $this->migrator = new Migrator($this->connection, $this->repository);
        $this->tree = new MigrationTree();

        $this->tree->migration('2027/01/' . self::JANUARY . '.php', 'january_things');
        $this->tree->migration('2026/11/' . self::NOVEMBER . '.php', 'november_things');
        $this->tree->migration('2026/12/' . self::DECEMBER . '.php', 'december_things');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $this->tree->remove();
    }

    #[Test]
    public function oneRunAcrossThreeMonthsMigratesOldestFirst(): void
    {
        self::assertSame([self::NOVEMBER, self::DECEMBER, self::JANUARY], $this->migrator->run($this->tree->root));
        self::assertTrue($this->connection->schema()->hasTable('november_things'));
        self::assertTrue($this->connection->schema()->hasTable('december_things'));
        self::assertTrue($this->connection->schema()->hasTable('january_things'));
    }

    #[Test]
    public function oneRunAcrossThreeMonthsIsOneBatch(): void
    {
        $this->migrator->run($this->tree->root);

        self::assertSame(1, $this->repository->getBatch(self::NOVEMBER));
        self::assertSame(1, $this->repository->getBatch(self::DECEMBER));
        self::assertSame(1, $this->repository->getBatch(self::JANUARY));
    }

    #[Test]
    public function aSecondRunMigratesOnlyWhatIsNewAsTheNextBatch(): void
    {
        $this->migrator->run($this->tree->root);
        $this->tree->migration('2027/02/2027_02_01_000001_one_more_thing.php', 'february_things');

        self::assertSame(['2027_02_01_000001_one_more_thing'], $this->migrator->run($this->tree->root));
        self::assertSame(2, $this->repository->getBatch('2027_02_01_000001_one_more_thing'));
    }

    #[Test]
    public function rollbackUndoesTheWholeLastRunNewestFirst(): void
    {
        $this->migrator->run($this->tree->root);

        self::assertSame([self::JANUARY, self::DECEMBER, self::NOVEMBER], $this->migrator->rollback($this->tree->root));
        self::assertFalse($this->connection->schema()->hasTable('november_things'));
        self::assertFalse($this->connection->schema()->hasTable('january_things'));
        self::assertSame([], $this->repository->getRan());
    }

    #[Test]
    public function batchesRecordedOneMonthAtATimeStillRollBackOneAtATime(): void
    {
        $this->migrator->run($this->tree->root);
        $this->connection->statement('UPDATE migrations SET batch = 2 WHERE migration = ?', [self::DECEMBER]);
        $this->connection->statement('UPDATE migrations SET batch = 3 WHERE migration = ?', [self::JANUARY]);

        self::assertSame([self::JANUARY], $this->migrator->rollback($this->tree->root));
        self::assertTrue($this->connection->schema()->hasTable('december_things'));
        self::assertFalse($this->connection->schema()->hasTable('january_things'));
    }

    #[Test]
    public function resetUndoesEveryMigrationInTheFolders(): void
    {
        $this->migrator->run($this->tree->root);

        self::assertCount(3, $this->migrator->reset($this->tree->root));
        self::assertFalse($this->connection->schema()->hasTable('december_things'));
    }

    #[Test]
    public function refreshRunsEveryMigrationInTheFoldersAgain(): void
    {
        $this->migrator->run($this->tree->root);

        self::assertSame([self::NOVEMBER, self::DECEMBER, self::JANUARY], $this->migrator->refresh($this->tree->root));
        self::assertTrue($this->connection->schema()->hasTable('january_things'));
    }

    #[Test]
    public function statusListsTheFoldersOldestFirstWithTheirBatch(): void
    {
        $this->migrator->run($this->tree->root);
        $this->tree->migration('2027/02/2027_02_01_000001_one_more_thing.php', 'february_things');

        self::assertSame(
            [
                ['migration' => self::NOVEMBER, 'status' => 'ran', 'batch' => 1],
                ['migration' => self::DECEMBER, 'status' => 'ran', 'batch' => 1],
                ['migration' => self::JANUARY, 'status' => 'ran', 'batch' => 1],
                ['migration' => '2027_02_01_000001_one_more_thing', 'status' => 'pending', 'batch' => null],
            ],
            $this->migrator->status($this->tree->root),
        );
    }

    #[Test]
    public function pendingListsTheFoldersOldestFirst(): void
    {
        self::assertSame([self::NOVEMBER, self::DECEMBER, self::JANUARY], $this->migrator->getPending($this->tree->root));
    }

    #[Test]
    public function pretendShowsTheSqlOfTheFoldersAndChangesNothing(): void
    {
        $dry = $this->migrator->pretend($this->tree->root);

        self::assertSame([self::NOVEMBER, self::DECEMBER, self::JANUARY], array_column($dry, 'migration'));
        self::assertStringContainsString('november_things', implode(' ', $dry[0]['queries']));
        self::assertFalse($this->connection->schema()->hasTable('november_things'));
        self::assertFalse($this->connection->schema()->hasTable('migrations'));
    }

    #[Test]
    public function aBrokenLayoutStopsTheRunBeforeAnythingMigrates(): void
    {
        $this->tree->put('2026/11/2026_10_24_000001_a_file_in_the_wrong_month.php');

        try {
            $this->migrator->run($this->tree->root);
            self::fail('A misplaced migration must stop the run.');
        } catch (MigrationException $refusal) {
            self::assertStringContainsString('does not belong in 2026/11', $refusal->getMessage());
        }

        self::assertFalse($this->connection->schema()->hasTable('november_things'));
    }

    #[Test]
    public function rollingBackAMigrationWhoseFileIsGoneFails(): void
    {
        $this->migrator->run($this->tree->root);
        unlink("{$this->tree->root}/2027/01/" . self::JANUARY . '.php');

        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage('Migration file not found');

        $this->migrator->rollback($this->tree->root);
    }
}
