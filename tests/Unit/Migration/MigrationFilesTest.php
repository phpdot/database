<?php

declare(strict_types=1);

/**
 * Migration layout: files are read flat or from year and month folders, oldest name first, and a misplaced one stops.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit\Migration;

use PHPdot\Database\Exception\MigrationException;
use PHPdot\Database\Migration\MigrationCreator;
use PHPdot\Database\Migration\MigrationFiles;
use PHPdot\Database\Tests\Support\MigrationTree;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class MigrationFilesTest extends TestCase
{
    private MigrationTree $tree;

    protected function setUp(): void
    {
        $this->tree = new MigrationTree();
    }

    protected function tearDown(): void
    {
        $this->tree->remove();
    }

    #[Test]
    public function monthFoldersAreReadOldestNameFirst(): void
    {
        $this->tree->put('2027/01/2027_01_03_000001_a_later_thing_happens.php');
        $this->tree->put('2026/11/2026_11_12_000001_the_first_thing_happens.php');
        $this->tree->put('2026/12/2026_12_01_000001_the_second_thing_happens.php');

        self::assertSame(
            [
                '2026_11_12_000001_the_first_thing_happens' => "{$this->tree->root}/2026/11/2026_11_12_000001_the_first_thing_happens.php",
                '2026_12_01_000001_the_second_thing_happens' => "{$this->tree->root}/2026/12/2026_12_01_000001_the_second_thing_happens.php",
                '2027_01_03_000001_a_later_thing_happens' => "{$this->tree->root}/2027/01/2027_01_03_000001_a_later_thing_happens.php",
            ],
            $this->files(),
        );
    }

    #[Test]
    public function emptyMonthFoldersHoldNoMigrations(): void
    {
        $this->tree->folder('2027/01');
        $this->tree->folder('2026/12');

        self::assertSame([], $this->files());
    }

    #[Test]
    public function aFlatFolderIsReadOldestNameFirst(): void
    {
        $this->tree->put('2026_10_31_000002_a_signed_in_person_holds_a_session.php');
        $this->tree->put('2026_10_31_000001_a_person_signs_in_by_username.php');

        self::assertSame(
            ['2026_10_31_000001_a_person_signs_in_by_username', '2026_10_31_000002_a_signed_in_person_holds_a_session'],
            array_keys($this->files()),
        );
    }

    #[Test]
    public function flatFilesAndMonthFoldersAreOrderedTogetherByName(): void
    {
        $this->tree->put('2026/12/2026_12_01_000001_the_last_thing.php');
        $this->tree->put('2026_11_20_000001_a_flat_thing_between.php');
        $this->tree->put('2026/11/2026_11_12_000001_the_first_thing.php');

        self::assertSame(
            ['2026_11_12_000001_the_first_thing', '2026_11_20_000001_a_flat_thing_between', '2026_12_01_000001_the_last_thing'],
            array_keys($this->files()),
        );
    }

    #[Test]
    public function aMissingRootHoldsNoMigrations(): void
    {
        self::assertSame([], new MigrationFiles()->under("{$this->tree->root}/nowhere"));
    }

    #[Test]
    public function aMonthThatIsNotTwoDigitsIsRefused(): void
    {
        $this->tree->put('2026/7/2026_07_01_000001_a_month_named_short.php');

        $this->refuses("database/migrations/2026 holds '7'; only month folders belong there.");
    }

    #[Test]
    public function aMonthPastDecemberIsRefused(): void
    {
        $this->tree->put('2026/13/2026_13_01_000001_a_month_that_does_not_exist.php');

        $this->refuses("database/migrations/2026 holds '13'; only month folders belong there.");
    }

    #[Test]
    public function aFileDatedOutsideItsFolderIsRefused(): void
    {
        $this->tree->put('2026/11/2026_10_24_000001_a_file_in_the_wrong_month.php');

        $this->refuses("Migration '2026_10_24_000001_a_file_in_the_wrong_month.php' does not belong in 2026/11, or is misnamed.");
    }

    #[Test]
    public function aFileInAMonthFolderThatIsNotAMigrationIsRefused(): void
    {
        $this->tree->put('2026/11/notes.txt');

        $this->refuses("Migration 'notes.txt' does not belong in 2026/11, or is misnamed.");
    }

    #[Test]
    public function aFolderThatIsNotAYearIsRefused(): void
    {
        $this->tree->put('payable/2026_09_02_000000_create_payable_countries_table.php');

        $this->refuses("database/migrations holds 'payable'; only year folders belong there.");
    }

    #[Test]
    public function aFileSittingInAYearFolderIsRefused(): void
    {
        $this->tree->put('2026/2026_11_12_000001_a_file_with_no_month.php');

        $this->refuses("database/migrations/2026 holds '2026_11_12_000001_a_file_with_no_month.php'; only month folders belong there.");
    }

    #[Test]
    public function aFlatFileWithoutADateIsRefused(): void
    {
        $this->tree->put('create_users_table.php');

        $this->refuses("Migration 'create_users_table.php' is misnamed: its name must start with a date.");
    }

    #[Test]
    public function oneNameInTwoPlacesIsRefused(): void
    {
        $this->tree->put('2026_11_12_000001_the_same_thing.php');
        $this->tree->put('2026/11/2026_11_12_000001_the_same_thing.php');

        $this->refuses("Migration '2026_11_12_000001_the_same_thing' exists in more than one folder.");
    }

    #[Test]
    public function aFlatFileThatIsNotPhpIsLeftAlone(): void
    {
        $this->tree->put('README.md');
        $this->tree->put('2026_10_31_000001_a_person_signs_in_by_username.php');

        self::assertSame(['2026_10_31_000001_a_person_signs_in_by_username'], array_keys($this->files()));
    }

    #[Test]
    public function finderMetadataIsLeftAloneAtEveryLevel(): void
    {
        $this->tree->put('.DS_Store');
        $this->tree->put('2026/.DS_Store');
        $this->tree->put('2026/11/.DS_Store');
        $this->tree->put('2026/11/2026_11_12_000001_the_first_thing_happens.php');

        self::assertSame(['2026_11_12_000001_the_first_thing_happens'], array_keys($this->files()));
    }

    #[Test]
    public function aFileTheCreatorWritesFromASnakeCaseNameIsAccepted(): void
    {
        $path = new MigrationCreator()->create('a_person_signs_in', $this->tree->root, 'people', true);

        self::assertSame([basename($path, '.php') => $path], $this->files());
    }

    /**
     * @return array<string, string>
     */
    private function files(): array
    {
        return new MigrationFiles()->under($this->tree->root);
    }

    private function refuses(string $message): void
    {
        $this->expectException(MigrationException::class);
        $this->expectExceptionMessage($message);

        $this->files();
    }
}
