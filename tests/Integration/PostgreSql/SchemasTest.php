<?php

declare(strict_types=1);

/**
 * One schema per application: created and dropped by the builder, and a table named with its
 * schema in front ("shelf.books") is built, altered, queried and dropped there, not in public.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Exception\ForeignKeyViolationException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Schema\Blueprint;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('pgsql')]
#[Group('integration')]
final class SchemasTest extends PostgreSqlTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->db->unprepared('DROP SCHEMA IF EXISTS shelf CASCADE');
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->db->unprepared('DROP SCHEMA IF EXISTS shelf CASCADE');
        }

        parent::tearDown();
    }

    #[Test]
    public function aSchemaIsCreatedSeenAndDropped(): void
    {
        $schema = $this->db->schema();

        self::assertFalse($schema->hasSchema('shelf'));

        $schema->createSchema('shelf');
        self::assertTrue($schema->hasSchema('shelf'));

        $schema->dropSchema('shelf');
        self::assertFalse($schema->hasSchema('shelf'));

        $schema->dropSchemaIfExists('shelf');
    }

    #[Test]
    public function aSchemaThatHoldsTablesIsOnlyDroppedWhenToldToTakeThemWithIt(): void
    {
        $schema = $this->db->schema();
        $schema->createSchema('shelf');
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
        });

        try {
            $schema->dropSchema('shelf');
            self::fail('a schema holding a table was dropped without a word');
        } catch (QueryException) {
            self::assertTrue($schema->hasTable('shelf.books'));
        }

        $schema->dropSchema('shelf', cascade: true);

        self::assertFalse($schema->hasSchema('shelf'));
    }

    #[Test]
    public function aQualifiedTableLivesInItsSchemaNotInPublic(): void
    {
        $schema = $this->db->schema();
        $schema->createSchema('shelf');
        $schema->create('shelf.authors', static function (Blueprint $table): void {
            $table->id();
            $table->string('name');
        });
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title')->unique();
            $table->unsignedBigInteger('author_id');
            $table->index('author_id');
            $table->foreign('author_id')->references('id')->on('shelf.authors')->restrictOnDelete();
        });

        self::assertTrue($schema->hasTable('shelf.books'));
        self::assertFalse($schema->hasTable('books'), 'nothing was made in public');
        self::assertSame(['authors', 'books'], $schema->getTables('shelf'));
        self::assertSame(['id', 'title', 'author_id'], $schema->getColumnListing('shelf.books'));
        self::assertSame(
            [['shelf', 'books_author_id_index'], ['shelf', 'books_pkey'], ['shelf', 'books_title_unique']],
            array_map(static fn(array $row): array => [$row['schemaname'], $row['indexname']], $this->db->select("SELECT schemaname, indexname FROM pg_indexes WHERE tablename = 'books' ORDER BY indexname")->all()),
        );
        self::assertSame('books_author_id_foreign', $this->db->selectOne("SELECT conname FROM pg_constraint WHERE contype = 'f' AND conrelid = 'shelf.books'::regclass")['conname'] ?? null);
    }

    #[Test]
    public function aCompositeKeyRefusesARowPointingAtAnotherWorkspacesRow(): void
    {
        $schema = $this->db->schema();
        $schema->createSchema('shelf');
        $schema->create('shelf.folders', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->unique(['workspace_id', 'id'], 'folders_workspace_id_id_unique');
        });
        $schema->create('shelf.files', static function (Blueprint $table): void {
            $table->id();
            $table->unsignedBigInteger('workspace_id');
            $table->unsignedBigInteger('folder_id');
            $table->foreign(['workspace_id', 'folder_id'])->references(['workspace_id', 'id'])->on('shelf.folders')->restrictOnDelete();
        });

        $folder = $this->db->table('shelf.folders')->insertGetId(['workspace_id' => 1]);
        $this->db->table('shelf.files')->insert(['workspace_id' => 1, 'folder_id' => $folder]);

        try {
            $this->db->table('shelf.files')->insert(['workspace_id' => 2, 'folder_id' => $folder]);
            self::fail('A file of workspace 2 was put in a folder of workspace 1.');
        } catch (ForeignKeyViolationException $refused) {
            self::assertSame('files_workspace_id_folder_id_foreign', $refused->getConstraint());
        }

        self::assertSame(
            'FOREIGN KEY (workspace_id, folder_id) REFERENCES shelf.folders(workspace_id, id) ON DELETE RESTRICT',
            $this->db->selectOne("SELECT pg_get_constraintdef(oid) AS def FROM pg_constraint WHERE conname = 'files_workspace_id_folder_id_foreign'")['def'] ?? null,
        );
    }

    #[Test]
    public function aQualifiedTableIsQueriedAlteredRenamedAndDroppedInItsSchema(): void
    {
        $schema = $this->db->schema();
        $schema->createSchema('shelf');
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title')->unique();
        });

        $this->db->table('shelf.books')->insert(['title' => 'first']);
        self::assertSame(['first'], $this->db->table('shelf.books')->pluck('title'));

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->string('subtitle')->nullable();
            $table->dropUnique('books_title_unique');
        });

        self::assertTrue($schema->hasColumn('shelf.books', 'subtitle'));
        self::assertNull($this->db->selectOne("SELECT indexname FROM pg_indexes WHERE schemaname = 'shelf' AND indexname = 'books_title_unique'"));

        $schema->rename('shelf.books', 'shelf.volumes');
        self::assertSame(['volumes'], $schema->getTables('shelf'));

        $schema->drop('shelf.volumes');
        self::assertSame([], $schema->getTables('shelf'));
    }
}
