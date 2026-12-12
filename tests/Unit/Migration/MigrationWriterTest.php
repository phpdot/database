<?php

declare(strict_types=1);

/**
 * MigrationWriter writes a handed-over migration into the project's dated folders once, and never a second copy.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit\Migration;

use PHPdot\Database\Exception\MigrationException;
use PHPdot\Database\Migration\MigrationFiles;
use PHPdot\Database\Migration\MigrationWriter;
use PHPdot\Database\Tests\Support\FixedPaths;
use PHPdot\Database\Tests\Support\MigrationTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MigrationWriterTest extends TestCase
{
    private const string SOURCE = "<?php\n\nreturn 'a package hands this over';\n";

    private MigrationTree $tree;

    private MigrationWriter $writer;

    protected function setUp(): void
    {
        $this->tree = new MigrationTree();
        $this->writer = new MigrationWriter(new FixedPaths($this->tree->root));
    }

    protected function tearDown(): void
    {
        $this->tree->remove();
    }

    #[Test]
    public function itWritesTheSourceAsItIsIntoThisMonthsFolderUnderTheDatabasePath(): void
    {
        $before = date('Y_m_d_His');
        $written = $this->writer->write('a_package_keeps_its_records', self::SOURCE);
        $after = date('Y_m_d_His');

        self::assertTrue($written->fresh);
        self::assertSame(self::SOURCE, file_get_contents($written->file));
        self::assertSame($this->tree->root . '/database/migrations/' . date('Y/m'), dirname($written->file), 'the folder is made when the project has none');
        self::assertMatchesRegularExpression('/^\d{4}_\d{2}_\d{2}_\d{6}_a_package_keeps_its_records\.php$/D', basename($written->file));
        self::assertGreaterThanOrEqual($before, substr(basename($written->file), 0, 17));
        self::assertLessThanOrEqual($after, substr(basename($written->file), 0, 17));
        self::assertSame([basename($written->file, '.php') => $written->file], new MigrationFiles()->under($this->tree->root . '/database/migrations'), 'the migrator finds it where it reads');
    }

    #[Test]
    public function aSecondRunFindsTheFirstAndWritesNothing(): void
    {
        $first = $this->writer->write('a_package_keeps_its_records', self::SOURCE);
        file_put_contents($first->file, "<?php\n\nreturn 'the project edited it';\n");

        $second = $this->writer->write('a_package_keeps_its_records', self::SOURCE);

        self::assertFalse($second->fresh);
        self::assertSame($first->file, $second->file);
        self::assertSame("<?php\n\nreturn 'the project edited it';\n", file_get_contents($first->file), 'the project\'s edits are never overwritten');
        self::assertCount(1, new MigrationFiles()->under($this->tree->root . '/database/migrations'));
    }

    #[Test]
    public function theSameNameWrittenInAnotherMonthStillCounts(): void
    {
        $this->tree->put('database/migrations/2025/03/2025_03_01_120000_a_package_keeps_its_records.php');
        $this->tree->put('database/migrations/2025/03/2025_03_01_120001_a_package_keeps_its_records_too.php');

        $written = $this->writer->write('a_package_keeps_its_records', self::SOURCE);

        self::assertFalse($written->fresh);
        self::assertSame($this->tree->root . '/database/migrations/2025/03/2025_03_01_120000_a_package_keeps_its_records.php', $written->file);
        self::assertTrue($this->writer->write('a_package_keeps', self::SOURCE)->fresh, 'a name is matched whole, never by its start');
    }

    #[Test]
    public function aNameThatCannotBeAMigrationNameIsRefused(): void
    {
        $this->expectException(MigrationException::class);

        $this->writer->write('A Package', self::SOURCE);
    }
}
