<?php

declare(strict_types=1);

/**
 * database:migrate runs, lists or dry-runs the migrations under the mapped database path.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit\Cli;

use PHPdot\Database\Cli\MigrateCommand;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\MigrationException;
use PHPdot\Database\Migration\MigrationRepository;
use PHPdot\Database\Migration\Migrator;
use PHPdot\Database\Tests\Support\FixedPaths;
use PHPdot\Database\Tests\Support\MigrationTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;

final class MigrateCommandTest extends TestCase
{
    private const string NOVEMBER = '2026_11_12_000001_the_first_thing_happens';
    private const string DECEMBER = '2026_12_01_000001_the_second_thing_happens';

    private DatabaseConnection $connection;
    private MigrationTree $tree;
    private CommandTester $command;

    protected function setUp(): void
    {
        $this->connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        $this->tree = new MigrationTree();
        $this->command = new CommandTester(new MigrateCommand(
            new Migrator($this->connection, new MigrationRepository($this->connection)),
            new FixedPaths($this->tree->root),
        ));

        $this->tree->migration('database/migrations/2026/12/' . self::DECEMBER . '.php', 'december_things');
        $this->tree->migration('database/migrations/2026/11/' . self::NOVEMBER . '.php', 'november_things');
    }

    protected function tearDown(): void
    {
        $this->connection->close();
        $this->tree->remove();
    }

    #[Test]
    public function itMigratesWhatIsPendingOldestFirst(): void
    {
        self::assertSame(Command::SUCCESS, $this->command->execute([]));
        self::assertSame(
            'MIGRATED ' . self::NOVEMBER . "\nMIGRATED " . self::DECEMBER . "\n",
            $this->command->getDisplay(true),
        );
        self::assertTrue($this->connection->schema()->hasTable('november_things'));
        self::assertTrue($this->connection->schema()->hasTable('december_things'));
    }

    #[Test]
    public function itSaysSoWhenNothingIsPending(): void
    {
        $this->command->execute([]);

        self::assertSame(Command::SUCCESS, $this->command->execute([]));
        self::assertSame("Nothing to migrate.\n", $this->command->getDisplay(true));
    }

    #[Test]
    public function statusListsEveryMigrationWithItsBatchAndRunsNothing(): void
    {
        $this->command->execute([]);
        $this->tree->migration('database/migrations/2027/01/2027_01_03_000001_a_later_thing_happens.php', 'january_things');

        self::assertSame(Command::SUCCESS, $this->command->execute(['--status' => true]));
        self::assertSame(
            '✔  ' . self::NOVEMBER . " (batch 1)\n✔  " . self::DECEMBER . " (batch 1)\n…  2027_01_03_000001_a_later_thing_happens\n",
            $this->command->getDisplay(true),
        );
        self::assertFalse($this->connection->schema()->hasTable('january_things'));
    }

    #[Test]
    public function pretendPrintsTheSqlAndChangesNothing(): void
    {
        self::assertSame(Command::SUCCESS, $this->command->execute(['--pretend' => true]));

        $lines = explode("\n", trim($this->command->getDisplay(true)));

        self::assertSame(self::NOVEMBER, $lines[0]);
        self::assertSame('  BEGIN', $lines[1]);
        self::assertStringContainsString('november_things', $lines[2]);
        self::assertContains('  COMMIT', $lines);
        self::assertContains(self::DECEMBER, $lines);
        self::assertFalse($this->connection->schema()->hasTable('november_things'));
        self::assertFalse($this->connection->schema()->hasTable('migrations'));
    }

    #[Test]
    public function aBrokenLayoutStopsItBeforeAnythingMigrates(): void
    {
        $this->tree->put('database/migrations/payable/2026_09_02_000000_create_payable_countries_table.php');

        try {
            $this->command->execute([]);
            self::fail('A folder that is not a year must stop the command.');
        } catch (MigrationException $refusal) {
            self::assertSame("database/migrations holds 'payable'; only year folders belong there.", $refusal->getMessage());
        }

        self::assertFalse($this->connection->schema()->hasTable('november_things'));
    }
}
