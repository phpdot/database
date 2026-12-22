<?php

declare(strict_types=1);

/**
 * Each migration runs inside one transaction with the row that records it: a migration that fails half-way leaves
 * nothing and is not recorded, so it is fixed and run again. One that says it cannot run inside one runs outside.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Exception\MigrationException;
use PHPdot\Database\Migration\MigrationRepository;
use PHPdot\Database\Migration\Migrator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('pgsql')]
#[Group('integration')]
final class MigrationTransactionTest extends PostgreSqlTestCase
{
    private string $folder;

    protected function setUp(): void
    {
        parent::setUp();

        $this->folder = sys_get_temp_dir() . '/phpdot-migrations-' . getmypid() . '-' . bin2hex(random_bytes(4));
        mkdir($this->folder);
        $this->drop();
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->drop();
        }

        $files = glob($this->folder . '/*.php');

        foreach ($files === false ? [] : $files as $file) {
            unlink($file);
        }

        rmdir($this->folder);
        parent::tearDown();
    }

    #[Test]
    public function aMigrationThatFailsHalfWayLeavesNothingAndIsNotRecorded(): void
    {
        $this->write('2026_12_17_000001_shelves_are_kept', <<<'PHP'
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int PRIMARY KEY)');
            $schema->getConnection()->statement('INSERT INTO migrated_shelves VALUES (1)');
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int)');
            PHP);

        try {
            $this->migrator()->run($this->folder);
            self::fail('A migration that failed was taken for run.');
        } catch (MigrationException) {
        }

        self::assertFalse($this->db->schema()->hasTable('migrated_shelves'));
        self::assertSame([], $this->repository()->getRan());

        $this->write('2026_12_17_000001_shelves_are_kept', <<<'PHP'
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int PRIMARY KEY)');
            $schema->getConnection()->statement('INSERT INTO migrated_shelves VALUES (1)');
            PHP);

        self::assertSame(['2026_12_17_000001_shelves_are_kept'], $this->migrator()->run($this->folder));
        self::assertSame(['id' => 1], $this->db->selectOne('SELECT id FROM migrated_shelves'));
        self::assertSame(['2026_12_17_000001_shelves_are_kept'], $this->repository()->getRan());
    }

    #[Test]
    public function aRecordThatCannotBeWrittenUndoesTheMigrationItRecords(): void
    {
        $this->repository()->createRepository();
        $this->write('2026_12_17_000001_shelves_are_kept', <<<'PHP'
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int PRIMARY KEY)');
            $schema->getConnection()->statement('ALTER TABLE migrated_log ADD CONSTRAINT migrated_log_refuses CHECK (batch < 0)');
            PHP);

        try {
            $this->migrator()->run($this->folder);
            self::fail('A migration whose record failed was taken for run.');
        } catch (MigrationException) {
        }

        self::assertFalse($this->db->schema()->hasTable('migrated_shelves'));
        self::assertSame([], $this->repository()->getRan());
        self::assertNull($this->db->selectOne("SELECT 1 FROM pg_constraint WHERE conname = 'migrated_log_refuses'"));
    }

    #[Test]
    public function aMigrationThatSaysItCannotRunInsideOneRunsOutside(): void
    {
        $this->write('2026_12_17_000001_shelves_are_kept', <<<'PHP'
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int PRIMARY KEY, name text)');
            PHP);
        $this->write('2026_12_17_000002_shelves_are_found_by_name', <<<'PHP'
            $schema->getConnection()->statement('CREATE INDEX CONCURRENTLY migrated_shelves_name ON migrated_shelves (name)');
            PHP, outside: true);

        $this->migrator()->run($this->folder);

        self::assertNotNull($this->db->selectOne("SELECT 1 FROM pg_indexes WHERE indexname = 'migrated_shelves_name'"));
    }

    #[Test]
    public function withoutTheOptOutTheSameMigrationIsRefusedInsideItsTransaction(): void
    {
        $this->write('2026_12_17_000001_shelves_are_kept', <<<'PHP'
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int PRIMARY KEY, name text)');
            $schema->getConnection()->statement('CREATE INDEX CONCURRENTLY migrated_shelves_name ON migrated_shelves (name)');
            PHP);

        try {
            $this->migrator()->run($this->folder);
            self::fail('CREATE INDEX CONCURRENTLY ran inside a transaction.');
        } catch (MigrationException $refused) {
            self::assertStringContainsString('cannot run inside a transaction block', $refused->getMessage());
        }

        self::assertFalse($this->db->schema()->hasTable('migrated_shelves'));
    }

    #[Test]
    public function goingBackThatFailsHalfWayLeavesTheTableAndItsRecord(): void
    {
        $this->write('2026_12_17_000001_shelves_are_kept', <<<'PHP'
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int PRIMARY KEY)');
            PHP, down: <<<'PHP'
            $schema->getConnection()->statement('DROP TABLE migrated_shelves');
            $schema->getConnection()->statement('DROP TABLE migrated_nothing');
            PHP);
        $this->migrator()->run($this->folder);

        try {
            $this->migrator()->rollback($this->folder);
            self::fail('A down() that failed was taken for done.');
        } catch (MigrationException) {
        }

        self::assertTrue($this->db->schema()->hasTable('migrated_shelves'));
        self::assertSame(['2026_12_17_000001_shelves_are_kept'], $this->repository()->getRan());
    }

    #[Test]
    public function pretendShowsTheTransactionAroundWhatWouldRun(): void
    {
        $this->write('2026_12_17_000001_shelves_are_kept', <<<'PHP'
            $schema->getConnection()->statement('CREATE TABLE migrated_shelves (id int PRIMARY KEY, name text)');
            PHP);
        $this->write('2026_12_17_000002_shelves_are_found_by_name', <<<'PHP'
            $schema->getConnection()->statement('CREATE INDEX CONCURRENTLY migrated_shelves_name ON migrated_shelves (name)');
            PHP, outside: true);

        self::assertSame([
            ['migration' => '2026_12_17_000001_shelves_are_kept', 'queries' => ['BEGIN', 'CREATE TABLE migrated_shelves (id int PRIMARY KEY, name text)', 'COMMIT']],
            ['migration' => '2026_12_17_000002_shelves_are_found_by_name', 'queries' => ['CREATE INDEX CONCURRENTLY migrated_shelves_name ON migrated_shelves (name)']],
        ], $this->migrator()->pretend($this->folder));
        self::assertFalse($this->db->schema()->hasTable('migrated_shelves'));
    }

    private function write(string $name, string $up, string $down = '', bool $outside = false): void
    {
        $property = $outside ? "    public bool \$withinTransaction = false;\n\n" : '';

        file_put_contents($this->folder . '/' . $name . '.php', "<?php\n\nuse PHPdot\\Database\\Migration\\Migration;\nuse PHPdot\\Database\\Schema\\SchemaBuilder;\n\n"
            . "return new class extends Migration {\n" . $property
            . "    public function up(SchemaBuilder \$schema): void\n    {\n" . $up . "\n    }\n\n"
            . "    public function down(SchemaBuilder \$schema): void\n    {\n" . $down . "\n    }\n};\n");
    }

    private function migrator(): Migrator
    {
        return new Migrator($this->db, $this->repository());
    }

    private function repository(): MigrationRepository
    {
        return new MigrationRepository($this->db, 'migrated_log');
    }

    private function drop(): void
    {
        $this->db->unprepared('DROP TABLE IF EXISTS migrated_shelves, migrated_log CASCADE');
    }
}
