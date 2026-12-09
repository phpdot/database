<?php

declare(strict_types=1);

/**
 * What a migration needs beyond columns, built by the schema builder and read back from the
 * database's own catalog: a compiled string proves nothing about what the database keeps.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Exception\CheckViolationException;
use PHPdot\Database\Exception\UniqueViolationException;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('pgsql')]
#[Group('integration')]
final class SchemaFeaturesTest extends PostgreSqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->unprepared('DROP SCHEMA IF EXISTS shelf CASCADE');
        $this->db->schema()->createSchema('shelf');
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->db->unprepared('DROP SCHEMA IF EXISTS shelf CASCADE');
        }

        parent::tearDown();
    }

    #[Test]
    public function aUniqueIndexOnLiveRowsLetsADeletedRowKeepItsValue(): void
    {
        $this->db->schema()->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamp('deleted_at')->nullable();
            $table->unique('title', 'books_title_live')->where('deleted_at IS NULL')->comment('one live book per title');
        });

        $this->db->table('shelf.books')->insert(['title' => 'first', 'deleted_at' => '2026-01-01 00:00:00']);
        $this->db->table('shelf.books')->insert(['title' => 'first']);

        try {
            $this->db->table('shelf.books')->insert(['title' => 'first']);
            self::fail('two live rows share a title');
        } catch (UniqueViolationException $refused) {
            self::assertSame('books_title_live', $refused->getConstraint());
        }

        self::assertStringEndsWith('WHERE (deleted_at IS NULL)', $this->indexDefinition('books_title_live'));
        self::assertSame('one live book per title', $this->indexComment('books_title_live'));
    }

    #[Test]
    public function anIndexAddedLaterIsPartialAndCommentedTooAndCanBeDropped(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->timestamp('deleted_at')->nullable();
        });

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->index(['title', 'id'], 'books_by_title')->where('deleted_at IS NULL')->comment('the list page, newest title first');
        });

        self::assertStringEndsWith('(title, id) WHERE (deleted_at IS NULL)', $this->indexDefinition('books_by_title'));
        self::assertSame('the list page, newest title first', $this->indexComment('books_by_title'));

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->dropIndex('books_by_title');
        });

        self::assertSame('', $this->indexDefinition('books_by_title'));
    }

    #[Test]
    public function aNamedCheckRefusesTheRowAndTheRefusalCarriesItsName(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('status');
            $table->check('books_title_length', 'char_length(title) BETWEEN 1 AND 5');
        });
        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->check('books_status_known', "status IN ('DRAFT', 'PUBLISHED')");
        });

        $this->db->table('shelf.books')->insert(['title' => 'first', 'status' => 'DRAFT']);

        foreach ([['books_title_length', ['title' => 'too long', 'status' => 'DRAFT']], ['books_status_known', ['title' => 'next', 'status' => 'LOST']]] as [$check, $row]) {
            try {
                $this->db->table('shelf.books')->insert($row);
                self::fail($check . ' let the row in');
            } catch (CheckViolationException $refused) {
                self::assertSame([$check, 'books'], [$refused->getConstraint(), $refused->getTable()]);
            }
        }

        self::assertSame(['books_status_known', 'books_title_length'], $this->checks());

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->dropCheck('books_status_known');
        });

        self::assertSame(['books_title_length'], $this->checks());
        $this->db->table('shelf.books')->insert(['title' => 'next', 'status' => 'LOST']);
    }

    #[Test]
    public function aDefaultCanBeAnExpressionTheDatabaseComputesForEachRow(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->uuid('id')->default(new Expression('uuidv7()'))->primary();
            $table->string('title')->default('untitled');
            $table->timestamp('modified_at', 6)->default(new Expression('clock_timestamp()'));
        });
        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->uuid('batch')->default(new Expression('uuidv7()'));
        });

        $this->db->table('shelf.books')->insert(['title' => 'first']);
        $this->db->unprepared('INSERT INTO shelf.books DEFAULT VALUES');

        $rows = $this->db->select('SELECT id, title, batch, modified_at FROM shelf.books ORDER BY id')->all();

        self::assertSame(['first', 'untitled'], array_column($rows, 'title'));
        self::assertCount(2, array_unique(array_column($rows, 'id')), 'each row got its own id');

        foreach ($rows as $row) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7[0-9a-f]{3}-/', is_string($row['id']) ? $row['id'] : '');
            self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-7/', is_string($row['batch']) ? $row['batch'] : '');
            self::assertNotNull($row['modified_at']);
        }

        self::assertSame(
            ['batch' => 'uuidv7()', 'id' => 'uuidv7()', 'modified_at' => 'clock_timestamp()', 'title' => "'untitled'::character varying"],
            array_column($this->db->select("SELECT column_name, column_default FROM information_schema.columns WHERE table_schema = 'shelf' AND table_name = 'books' ORDER BY column_name")->all(), 'column_default', 'column_name'),
        );
    }

    /**
     * @return list<string>
     */
    private function checks(): array
    {
        return array_values(array_map(
            static fn(array $row): string => is_string($row['conname'] ?? null) ? $row['conname'] : '',
            $this->db->select("SELECT conname FROM pg_constraint WHERE contype = 'c' AND conrelid = 'shelf.books'::regclass ORDER BY conname")->all(),
        ));
    }

    private function indexDefinition(string $index): string
    {
        $row = $this->db->selectOne("SELECT indexdef FROM pg_indexes WHERE schemaname = 'shelf' AND indexname = ?", [$index]);

        return is_string($row['indexdef'] ?? null) ? $row['indexdef'] : '';
    }

    private function indexComment(string $index): string|null
    {
        $row = $this->db->selectOne("SELECT obj_description(('shelf.' || ?)::regclass, 'pg_class') AS said", [$index]);

        return is_string($row['said'] ?? null) ? $row['said'] : null;
    }
}
