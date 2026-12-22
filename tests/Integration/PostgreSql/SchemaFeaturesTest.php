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
use PHPdot\Database\Exception\InsufficientPrivilegeException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Exception\SchemaException;
use PHPdot\Database\Exception\UniqueViolationException;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\Database\Schema\TriggerDefinition;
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
        $this->dropRoles();
        $this->db->unprepared('CREATE ROLE shelf_reader');
        $this->db->unprepared('CREATE ROLE shelf_writer');
        $this->db->schema()->createSchema('shelf');
    }

    protected function tearDown(): void
    {
        if ($this->db->isConnected()) {
            $this->db->unprepared('DROP SCHEMA IF EXISTS shelf CASCADE');
            $this->dropRoles();
        }

        parent::tearDown();
    }

    #[Test]
    public function aBooleanColumnTakesItsDefault(): void
    {
        $this->db->schema()->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->boolean('lent')->default(false);
            $table->boolean('listed')->default(true);
            $table->integer('copies')->default(1);
        });
        $this->db->table('shelf.books')->insert(['title' => 'first']);

        $row = $this->db->table('shelf.books')->first();
        self::assertNotNull($row);
        self::assertFalse($row['lent']);
        self::assertTrue($row['listed']);
        self::assertSame(1, $row['copies']);

        $this->db->schema()->table('shelf.books', static function (Blueprint $table): void {
            $table->boolean('signed')->default(false);
            $table->boolean('lent')->default(true)->change();
        });
        $this->db->table('shelf.books')->insert(['title' => 'second']);

        $row = $this->db->table('shelf.books')->where('title', 'second')->first();
        self::assertNotNull($row);
        self::assertFalse($row['signed']);
        self::assertTrue($row['lent']);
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
    public function anIndexOnAnExpressionTakesTheSameTitleOnceWhateverItsLetters(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('shelf');
            $table->timestamp('deleted_at')->nullable();
            $table->unique(['shelf', new Expression('lower(title)')], 'books_title_once')->where('deleted_at IS NULL')->comment('one live title on a shelf');
        });
        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->index(new Expression('lower(title)'), 'books_by_lower_title');
        });

        $this->db->table('shelf.books')->insert(['shelf' => 'a', 'title' => 'First']);
        $this->db->table('shelf.books')->insert(['shelf' => 'b', 'title' => 'FIRST']);

        try {
            $this->db->table('shelf.books')->insert(['shelf' => 'a', 'title' => 'FIRST']);
            self::fail('the same title twice on one shelf');
        } catch (UniqueViolationException $refused) {
            self::assertSame('books_title_once', $refused->getConstraint());
        }

        self::assertStringContainsString('lower((title)::text)', $this->indexDefinition('books_by_lower_title'));
        self::assertSame('one live title on a shelf', $this->indexComment('books_title_once'));

        $this->expectExceptionObject(SchemaException::incomplete('An index on an expression of shelf.books', 'it needs a name'));

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->index(new Expression('upper(title)'));
        });
    }

    #[Test]
    public function aTimeWithItsZoneIsTheSameInstantWhateverZoneItWasWrittenIn(): void
    {
        $this->db->schema()->create('shelf.loans', static function (Blueprint $table): void {
            $table->id();
            $table->timestampTz('lent_at')->default(new Expression('clock_timestamp()'));
            $table->timestampTz('due_at', 3)->nullable();
        });

        self::assertSame(
            ['due_at' => 'timestamp(3) with time zone', 'lent_at' => 'timestamp with time zone'],
            $this->db->select("SELECT attname, format_type(atttypid, atttypmod) AS type FROM pg_attribute WHERE attrelid = 'shelf.loans'::regclass AND attname LIKE '%_at' ORDER BY attname")->pluck('type', 'attname'),
        );

        $this->db->table('shelf.loans')->insert(['lent_at' => '2026-01-01 12:00:00+03']);

        self::assertTrue($this->db->selectOne("SELECT lent_at = '2026-01-01 09:00:00+00'::timestamptz AS same FROM shelf.loans")['same'] ?? null);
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
        $ids = array_column($rows, 'id');
        self::assertContainsOnlyString($ids);
        self::assertCount(2, array_unique($ids), 'each row got its own id');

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

    #[Test]
    public function oneSharedFunctionTouchesTheRowsOfEveryTableThatTriggersIt(): void
    {
        $schema = $this->db->schema();
        $schema->createFunction('shelf.touch', <<<'PLPGSQL'
            BEGIN
                NEW.modified_at := clock_timestamp();
                RETURN NEW;
            END;
            PLPGSQL);

        foreach (['shelf.books', 'shelf.authors'] as $name) {
            $schema->create($name, static function (Blueprint $table): void {
                $table->id();
                $table->string('title');
                $table->timestamp('modified_at', 6)->default(new Expression('clock_timestamp()'));
                $table->trigger('touch')->before('update')->execute('shelf.touch');
            });
        }

        $this->db->table('shelf.books')->insert(['title' => 'first']);
        $this->db->table('shelf.authors')->insert(['title' => 'ada']);
        $stamp = fn(string $table): mixed => $this->db->selectOne("SELECT modified_at FROM shelf.{$table}")['modified_at'] ?? null;
        $born = ['books' => $stamp('books'), 'authors' => $stamp('authors')];

        $this->db->table('shelf.books')->where('id', 1)->update(['title' => 'second']);
        $second = $stamp('books');
        $this->db->table('shelf.books')->where('id', 1)->update(['title' => 'third']);
        $third = $stamp('books');
        $this->db->table('shelf.authors')->where('id', 1)->update(['title' => 'grace']);

        self::assertGreaterThan($born['books'], $second);
        self::assertGreaterThan($second, $third, 'every update stamps the row again');
        self::assertGreaterThan($born['authors'], $stamp('authors'), 'the same function serves the other table');
        self::assertSame(
            [['authors', 'touch'], ['books', 'touch']],
            array_map(static fn(array $row): array => [$row['event_object_table'], $row['trigger_name']], $this->db->select("SELECT event_object_table, trigger_name FROM information_schema.triggers WHERE trigger_schema = 'shelf' ORDER BY event_object_table")->all()),
        );

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->dropTrigger('touch');
        });
        $this->db->table('shelf.books')->where('id', 1)->update(['title' => 'fourth']);

        self::assertSame($third, $stamp('books'), 'no trigger, no stamp');

        $schema->table('shelf.authors', static function (Blueprint $table): void {
            $table->dropTrigger('touch');
        });
        $schema->dropFunction('shelf.touch');
        $schema->dropFunctionIfExists('shelf.touch');

        self::assertNull($this->db->selectOne("SELECT proname FROM pg_proc WHERE proname = 'touch' AND pronamespace = 'shelf'::regnamespace"));
    }

    #[Test]
    public function aFunctionCanRunAsItsOwnerWithItsOwnSearchPath(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        $this->db->table('shelf.books')->insert(['title' => 'first']);
        $schema->createFunction(
            'shelf.titles',
            'SELECT count(*)::integer FROM shelf.books',
            returns: 'integer',
            language: 'sql',
            securityDefiner: true,
            searchPath: 'pg_catalog, shelf',
            volatility: 'stable',
        );
        $schema->createFunction('shelf.plain', 'SELECT 1', returns: 'integer', language: 'sql');

        $described = [];

        foreach ($this->db->select("SELECT proname, prosecdef, provolatile::text AS volatility, array_to_string(proconfig, ';') AS config FROM pg_proc WHERE pronamespace = 'shelf'::regnamespace ORDER BY proname")->all() as $row) {
            $described[is_string($row['proname']) ? $row['proname'] : ''] = [$row['prosecdef'], $row['volatility'], $row['config']];
        }

        self::assertSame(['plain' => [false, 'v', null], 'titles' => [true, 's', 'search_path=pg_catalog, shelf']], $described);

        $schema->grantSchema('shelf', 'shelf_reader');
        $this->as('shelf_reader', function (): void {
            self::assertSame(1, $this->db->selectOne('SELECT shelf.titles() AS n')['n'] ?? null, 'it reads a table its caller may not');

            $this->expectException(InsufficientPrivilegeException::class);
            $this->db->select('SELECT title FROM shelf.books');
        });
    }

    #[Test]
    public function aFunctionOptionTheDatabaseDoesNotKnowIsRefused(): void
    {
        foreach (['volatile, stable or immutable' => ['volatility' => 'sometimes'], 'a list of schema names' => ['searchPath' => 'shelf; DROP']] as $says => $option) {
            try {
                $this->db->schema()->createFunction('shelf.bad', 'SELECT 1', 'integer', 'sql', '', false, $option['searchPath'] ?? '', $option['volatility'] ?? '');
                self::fail('the option was accepted');
            } catch (SchemaException $refused) {
                self::assertStringContainsString($says, $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aStatementTriggerReadsTheRowsTheWholeStatementTouched(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.counts', static function (Blueprint $table): void {
            $table->integer('arrived')->default(0);
            $table->integer('gone')->default(0);
        });
        $this->db->unprepared('INSERT INTO shelf.counts DEFAULT VALUES');
        $schema->createFunction('shelf.count_arrived', 'BEGIN UPDATE shelf.counts SET arrived = arrived + (SELECT count(*) FROM arrived); RETURN NULL; END;');
        $schema->createFunction('shelf.count_changed', 'BEGIN UPDATE shelf.counts SET gone = gone + (SELECT count(*) FROM was), arrived = arrived + (SELECT count(*) FROM now_is); RETURN NULL; END;');
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->trigger('books_arrived')->after('insert')->referencing(newTable: 'arrived')->forEachStatement()->execute('shelf.count_arrived');
        });
        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->trigger('books_changed')->after('update')->referencing(newTable: 'now_is', oldTable: 'was')->forEachStatement()->execute('shelf.count_changed');
        });

        $this->db->insert('INSERT INTO shelf.books (title) VALUES (?), (?), (?)', ['a', 'b', 'c']);
        self::assertSame(['arrived' => 3, 'gone' => 0], $this->db->selectOne('SELECT arrived, gone FROM shelf.counts'));

        $this->db->table('shelf.books')->where('id', '>', 1)->update(['title' => 'z']);
        self::assertSame(['arrived' => 5, 'gone' => 2], $this->db->selectOne('SELECT arrived, gone FROM shelf.counts'));

        self::assertSame(
            [['books_arrived', null, 'arrived'], ['books_changed', 'was', 'now_is']],
            array_map(static fn(array $row): array => [$row['tgname'], $row['tgoldtable'], $row['tgnewtable']], $this->db->select("SELECT tgname, tgoldtable, tgnewtable FROM pg_trigger WHERE tgrelid = 'shelf.books'::regclass AND NOT tgisinternal ORDER BY tgname")->all()),
        );
    }

    #[Test]
    public function aTableSpreadByHashHoldsEveryRowInOneOfItsPartitions(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.notes', static function (Blueprint $table): void {
            $table->uuid('workspace_id');
            $table->uuid('id')->default(new Expression('uuidv7()'));
            $table->string('title');
            $table->primary(['workspace_id', 'id']);
            $table->partitionByHash('workspace_id');
        });

        $names = $schema->createHashPartitions('shelf.notes', 8);

        self::assertSame(['shelf.notes_p000', 'shelf.notes_p007'], [$names[0], $names[7]]);
        self::assertSame('h', $this->db->selectOne("SELECT partstrat::text AS how FROM pg_partitioned_table WHERE partrelid = 'shelf.notes'::regclass")['how'] ?? null);
        self::assertSame(
            ['notes_p000', 'notes_p001', 'notes_p002', 'notes_p003', 'notes_p004', 'notes_p005', 'notes_p006', 'notes_p007'],
            array_column($this->db->select("SELECT c.relname FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = 'shelf.notes'::regclass ORDER BY c.relname")->all(), 'relname'),
        );

        $this->db->unprepared("INSERT INTO shelf.notes (workspace_id, title) SELECT uuidv7(), 'note ' || n FROM generate_series(1, 200) AS n");

        $spread = $this->db->select('SELECT tableoid::regclass::text AS partition, count(*) AS rows FROM shelf.notes GROUP BY 1')->all();

        self::assertSame(200, array_sum(array_column($spread, 'rows')));
        self::assertGreaterThan(1, count($spread), 'the rows are spread, not piled in one partition');

        $schema->create('shelf.pairs', static function (Blueprint $table): void {
            $table->integer('n');
            $table->partitionByHash(['n']);
        });
        $schema->createHashPartition('shelf.pairs_even', 'shelf.pairs', 2, 0);
        $schema->createHashPartition('shelf.pairs_odd', 'shelf.pairs', 2, 1);
        $this->db->table('shelf.pairs')->insert(['n' => 7]);
        self::assertSame(1, $this->db->table('shelf.pairs')->count());

        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('its remainder is from 0');
        $schema->createHashPartition('shelf.pairs_third', 'shelf.pairs', 2, 2);
    }

    #[Test]
    public function aStreamedTableGivesTheFeedTheWholeOldRow(): void
    {
        $schema = $this->db->schema();
        $identity = fn(): mixed => $this->db->selectOne("SELECT relreplident::text AS identity FROM pg_class WHERE oid = 'shelf.books'::regclass")['identity'] ?? null;
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->replicaIdentity();
        });

        self::assertSame('f', $identity());

        foreach (['nothing' => 'n', 'default' => 'd', 'full' => 'f'] as $asked => $held) {
            $schema->table('shelf.books', static function (Blueprint $table) use ($asked): void {
                $table->replicaIdentity($asked);
            });

            self::assertSame($held, $identity());
        }

        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('full, default or nothing');
        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->replicaIdentity('some');
        });
    }

    #[Test]
    public function aTriggerFiresOnlyWhenAndWhereItWasTold(): void
    {
        $schema = $this->db->schema();
        $schema->createFunction('shelf.count_it', "BEGIN UPDATE shelf.counts SET n = n + 1; RETURN NULL; END;");
        $schema->create('shelf.counts', static function (Blueprint $table): void {
            $table->integer('n');
        });
        $this->db->table('shelf.counts')->insert(['n' => 0]);
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->trigger('books_counted')->after('insert', 'delete')->forEachStatement()->execute('shelf.count_it');
            $table->trigger('books_retitled')->after('update')->when('OLD.title IS DISTINCT FROM NEW.title')->execute('shelf.count_it');
        });

        $this->db->insert('INSERT INTO shelf.books (title) VALUES (?), (?), (?)', ['a', 'b', 'c']);
        $counts = $this->db->selectOne('SELECT n FROM shelf.counts');
        self::assertSame(1, $counts['n'] ?? null, 'three rows, one statement');

        $this->db->table('shelf.books')->where('id', 1)->update(['title' => 'a']);
        $counts = $this->db->selectOne('SELECT n FROM shelf.counts');
        self::assertSame(1, $counts['n'] ?? null, 'the title did not change');

        $this->db->table('shelf.books')->where('id', 1)->update(['title' => 'z']);
        $counts = $this->db->selectOne('SELECT n FROM shelf.counts');
        self::assertSame(2, $counts['n'] ?? null);
    }

    #[Test]
    public function anUnfinishedTriggerIsRefusedBeforeAnythingIsCreated(): void
    {
        foreach ([
            'say before() or after()' => static fn(Blueprint $table): TriggerDefinition => $table->trigger('books_touch')->execute('shelf.touch'),
            'say which function' => static fn(Blueprint $table): TriggerDefinition => $table->trigger('books_touch')->before('update'),
            'insert, update or delete' => static fn(Blueprint $table): TriggerDefinition => $table->trigger('books_touch')->before('truncate')->execute('shelf.touch'),
        ] as $says => $unfinished) {
            try {
                $this->db->schema()->table('shelf.books', static function (Blueprint $table) use ($unfinished): void {
                    $unfinished($table);
                });
                self::fail('an unfinished trigger was accepted');
            } catch (SchemaException $refused) {
                self::assertStringContainsString($says, $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aTablePartitionedByMonthKeepsEachRowInItsMonthAndDropsAMonthWhole(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.audit', static function (Blueprint $table): void {
            $table->uuid('id')->default(new Expression('uuidv7()'));
            $table->timestamp('created_at', 6);
            $table->string('action');
            $table->primary(['id', 'created_at']);
            $table->partitionByRange('created_at');
        });
        $schema->createPartition('shelf.audit_2026_11', 'shelf.audit', '2026-11-01', '2026-12-01');
        $schema->createPartition('shelf.audit_2026_12', 'shelf.audit', '2026-12-01', '2027-01-01');

        $this->db->table('shelf.audit')->insert(['created_at' => '2026-11-30 23:59:59', 'action' => 'november']);
        $this->db->table('shelf.audit')->insert(['created_at' => '2026-12-01 00:00:00', 'action' => 'december']);

        self::assertSame(['november'], $this->db->table('shelf.audit_2026_11')->pluck('action'));
        self::assertSame(['december'], $this->db->table('shelf.audit_2026_12')->pluck('action'));
        self::assertSame(
            ['audit_2026_11', 'audit_2026_12'],
            array_column($this->db->select("SELECT c.relname FROM pg_inherits i JOIN pg_class c ON c.oid = i.inhrelid WHERE i.inhparent = 'shelf.audit'::regclass ORDER BY c.relname")->all(), 'relname'),
        );

        try {
            $this->db->table('shelf.audit')->insert(['created_at' => '2027-02-01 00:00:00', 'action' => 'no month for it']);
            self::fail('a row with no partition was taken');
        } catch (QueryException $refused) {
            self::assertStringContainsString('no partition', $refused->getMessage());
        }

        $schema->drop('shelf.audit_2026_11');

        self::assertSame(['december'], $this->db->table('shelf.audit')->pluck('action'));
    }

    #[Test]
    public function anExistingTableCannotBePartitionedAfterwards(): void
    {
        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('a table is partitioned when it is created');

        $this->db->schema()->table('shelf.books', static function (Blueprint $table): void {
            $table->partitionByRange('created_at');
        });
    }

    #[Test]
    public function aRoleSeesAndWritesOnlyTheRowsItsPoliciesAllow(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('owner');
            $table->string('title');
            $table->enableRowSecurity();
            $table->policy('books_read_own')->for('select')->to('shelf_reader')->using('owner = current_user');
            $table->policy('books_add_own')->for('insert')->to('shelf_reader')->withCheck('owner = current_user');
        });
        $schema->grantSchema('shelf', 'shelf_reader');
        $schema->grant(['select', 'insert'], 'shelf.books', 'shelf_reader');
        $schema->grantSequence('usage', 'shelf.books_id_seq', 'shelf_reader');
        $this->db->table('shelf.books')->insert(['owner' => 'someone_else', 'title' => 'theirs']);
        $this->db->table('shelf.books')->insert(['owner' => 'shelf_reader', 'title' => 'mine']);

        $this->as('shelf_reader', function (): void {
            self::assertSame(['mine'], $this->db->table('shelf.books')->pluck('title'));

            $this->db->table('shelf.books')->insert(['owner' => 'shelf_reader', 'title' => 'mine too']);

            try {
                $this->db->table('shelf.books')->insert(['owner' => 'someone_else', 'title' => 'forged']);
                self::fail('a row for someone else was written');
            } catch (InsufficientPrivilegeException $refused) {
                self::assertSame('books', $refused->getTable());
            }

            try {
                $this->db->table('shelf.books')->where('title', 'mine')->delete();
                self::fail('a delete nobody granted went through');
            } catch (InsufficientPrivilegeException $refused) {
                self::assertSame('42501', $refused->getSqlState());
            }
        });

        self::assertSame(
            [['books_add_own', 'INSERT', '{shelf_reader}'], ['books_read_own', 'SELECT', '{shelf_reader}']],
            array_map(static fn(array $row): array => [$row['policyname'], $row['cmd'], $row['roles']], $this->db->select("SELECT policyname, cmd, roles::text AS roles FROM pg_policies WHERE schemaname = 'shelf' ORDER BY policyname")->all()),
        );
        self::assertSame([true, false], array_values($this->db->selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'shelf.books'::regclass") ?? []));

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->dropPolicy('books_read_own');
            $table->forceRowSecurity();
        });

        $this->as('shelf_reader', function (): void {
            self::assertSame([], $this->db->table('shelf.books')->pluck('title'), 'no policy lets a row be seen');
        });
        self::assertSame([true, true], array_values($this->db->selectOne("SELECT relrowsecurity, relforcerowsecurity FROM pg_class WHERE oid = 'shelf.books'::regclass") ?? []));

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->forceRowSecurity(false);
            $table->disableRowSecurity();
        });

        $this->as('shelf_reader', function (): void {
            self::assertCount(3, $this->db->table('shelf.books')->pluck('title'));
        });
    }

    #[Test]
    public function aGrantIsGivenTakenBackAndCountsOnlyWithTheSchema(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
        });
        $this->db->table('shelf.books')->insert(['title' => 'first']);
        $schema->grant('select', 'shelf.books', 'shelf_reader');

        $this->as('shelf_reader', function (): void {
            try {
                $this->db->table('shelf.books')->pluck('title');
                self::fail('the table was read without the use of its schema');
            } catch (InsufficientPrivilegeException $refused) {
                self::assertSame('42501', $refused->getSqlState());
            }
        });

        $schema->grantSchema('shelf', 'shelf_reader');

        $this->as('shelf_reader', function (): void {
            self::assertSame(['first'], $this->db->table('shelf.books')->pluck('title'));
        });
        self::assertSame(['SELECT'], $this->privileges());

        $schema->grant(['update', 'delete'], 'shelf.books', 'shelf_reader');
        $schema->revoke('select', 'shelf.books', 'shelf_reader');
        self::assertSame(['DELETE', 'UPDATE'], $this->privileges());

        $schema->revoke('all', 'shelf.books', 'shelf_reader');
        $schema->revokeSchema('shelf', 'shelf_reader');
        self::assertSame([], $this->privileges());

        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('its privileges are');

        $schema->grant('everything', 'shelf.books', 'shelf_reader');
    }

    #[Test]
    public function aGrantCanReachOnlySomeColumns(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title');
            $table->string('color')->default('none');
            $table->string('secret')->default('kept');
        });
        $this->db->table('shelf.books')->insert(['title' => 'first']);
        $schema->grantSchema('shelf', 'shelf_reader');
        $schema->grant('select', 'shelf.books', 'shelf_reader', columns: ['id', 'title', 'color']);
        $schema->grant('update', 'shelf.books', 'shelf_reader', columns: ['title', 'color']);
        $schema->grant('insert', 'shelf.books', 'shelf_reader', columns: ['title']);
        $schema->grantSequence('usage', 'shelf.books_id_seq', 'shelf_reader');

        self::assertSame(
            ['INSERT title', 'SELECT color', 'SELECT id', 'SELECT title', 'UPDATE color', 'UPDATE title'],
            $this->columnPrivileges(),
        );

        $this->as('shelf_reader', function (): void {
            $this->db->table('shelf.books')->where('id', 1)->update(['title' => 'second', 'color' => 'red']);
            $this->db->table('shelf.books')->insert(['title' => 'third']);
            self::assertSame(['second', 'third'], array_column($this->db->select('SELECT title FROM shelf.books ORDER BY id')->all(), 'title'));

            foreach ([
                fn(): mixed => $this->db->table('shelf.books')->where('id', 1)->update(['secret' => 'told']),
                fn(): mixed => $this->db->select('SELECT secret FROM shelf.books')->all(),
                fn(): mixed => $this->db->table('shelf.books')->insert(['title' => 'x', 'secret' => 'mine']),
            ] as $beyond) {
                try {
                    $beyond();
                    self::fail('a column nobody granted was reached');
                } catch (InsufficientPrivilegeException $refused) {
                    self::assertSame('books', $refused->getTable());
                }
            }
        });

        $schema->revoke('update', 'shelf.books', 'shelf_reader', columns: ['color']);
        self::assertSame(['INSERT title', 'SELECT color', 'SELECT id', 'SELECT title', 'UPDATE title'], $this->columnPrivileges());

        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('only select, insert, update and references');
        $schema->grant('delete', 'shelf.books', 'shelf_reader', columns: ['title']);
    }

    #[Test]
    public function aSequenceIsUsedOnlyByWhoWasGrantedIt(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
        });
        $can = fn(): mixed => $this->db->selectOne("SELECT has_sequence_privilege('shelf_reader', 'shelf.books_id_seq', 'USAGE') AS can")['can'] ?? null;

        self::assertFalse($can());
        $schema->grantSequence('usage', 'shelf.books_id_seq', 'shelf_reader');
        self::assertTrue($can());
        $schema->revokeSequence('all', 'shelf.books_id_seq', 'shelf_reader');
        self::assertFalse($can());
    }

    #[Test]
    public function aFunctionIsExecutedOnlyByWhoWasGrantedIt(): void
    {
        $schema = $this->db->schema();
        $schema->createFunction('shelf.twice', 'SELECT n * 2', returns: 'integer', language: 'sql', arguments: 'n integer');
        $can = fn(): mixed => $this->db->selectOne("SELECT has_function_privilege('shelf_reader', 'shelf.twice(integer)', 'EXECUTE') AS can")['can'] ?? null;

        self::assertTrue($can(), 'a new function is everybody\'s until that is taken from public');
        $schema->revokeFunction('shelf.twice', 'integer', 'public');
        self::assertFalse($can());
        $schema->grantFunction('shelf.twice', 'integer', ['shelf_reader', 'shelf_writer']);
        self::assertTrue($can());
        self::assertTrue($this->db->selectOne("SELECT has_function_privilege('shelf_writer', 'shelf.twice(integer)', 'EXECUTE') AS can")['can'] ?? null);

        $schema->grantSchema('shelf', 'shelf_reader');
        $this->as('shelf_reader', function (): void {
            self::assertSame(42, $this->db->selectOne('SELECT shelf.twice(21) AS n')['n'] ?? null);
        });

        $schema->revokeFunction('shelf.twice', 'integer', 'shelf_reader');
        self::assertFalse($can());
    }

    #[Test]
    public function aFunctionIsHandedToTheRoleWhoseRightsItRunsWith(): void
    {
        $schema = $this->db->schema();
        $schema->createFunction('shelf.mine', 'SELECT current_user::text', returns: 'text', language: 'sql', securityDefiner: true, searchPath: 'pg_catalog');
        $schema->grantSchema('shelf', 'shelf_reader', ['usage', 'create']);

        $schema->functionOwner('shelf.mine', '', 'shelf_reader');

        self::assertSame('shelf_reader', $this->db->selectOne("SELECT proowner::regrole::text AS owner FROM pg_proc WHERE oid = 'shelf.mine()'::regprocedure")['owner'] ?? null);
        self::assertSame('shelf_reader', $this->db->selectOne('SELECT shelf.mine() AS who')['who'] ?? null, 'it runs as its new owner');
    }

    #[Test]
    public function defaultPrivilegesReachWhatIsCreatedLaterNeverWhatExists(): void
    {
        $schema = $this->db->schema();
        $make = static function (Blueprint $table): void {
            $table->id();
        };
        $schema->create('shelf.before', $make);
        $schema->grantByDefault('select', 'tables', 'shelf', 'shelf_reader');
        $schema->grantByDefault('usage', 'sequences', 'shelf', 'shelf_reader');
        $schema->create('shelf.after', $make);

        self::assertSame(['after SELECT'], $this->tablePrivileges());
        self::assertTrue($this->db->selectOne("SELECT has_sequence_privilege('shelf_reader', 'shelf.after_id_seq', 'USAGE') AS can")['can'] ?? null);
        self::assertSame(
            ['r', 'S'],
            array_column($this->db->select("SELECT defaclobjtype::text AS kind FROM pg_default_acl WHERE defaclnamespace = 'shelf'::regnamespace ORDER BY 1")->all(), 'kind'),
        );

        $schema->revokeByDefault('select', 'tables', 'shelf', 'shelf_reader');
        $schema->revokeByDefault('usage', 'sequences', 'shelf', 'shelf_reader');
        $schema->create('shelf.later', $make);

        self::assertSame(['after SELECT'], $this->tablePrivileges());
        self::assertSame([], $this->db->select("SELECT 1 FROM pg_default_acl WHERE defaclnamespace = 'shelf'::regnamespace")->all());

        $this->expectException(SchemaException::class);
        $this->expectExceptionMessage('tables, sequences or functions');
        $schema->grantByDefault('select', 'views', 'shelf', 'shelf_reader');
    }

    #[Test]
    public function aSchemaCanBeClosedToCreationAndGrantsNameSeveralRoles(): void
    {
        $schema = $this->db->schema();
        $can = fn(string $role, string $what): mixed => $this->db->selectOne("SELECT has_schema_privilege('{$role}', 'shelf', '{$what}') AS can")['can'] ?? null;

        $schema->grantSchema('shelf', ['shelf_reader', 'shelf_writer'], ['usage', 'create']);
        self::assertSame([true, true, true], [$can('shelf_reader', 'USAGE'), $can('shelf_reader', 'CREATE'), $can('shelf_writer', 'CREATE')]);

        $schema->revokeSchema('shelf', 'shelf_reader', 'create');
        self::assertSame([true, false, true], [$can('shelf_reader', 'USAGE'), $can('shelf_reader', 'CREATE'), $can('shelf_writer', 'CREATE')]);
    }

    #[Test]
    public function aGrantOnEveryTableOfASchemaReachesTheTablesItHoldsNow(): void
    {
        $schema = $this->db->schema();
        $make = static function (Blueprint $table): void {
            $table->id();
        };
        $schema->create('shelf.books', $make);
        $schema->create('shelf.authors', $make);
        $schema->grantOnAllTables(['select', 'update'], 'shelf', 'shelf_reader');
        $schema->create('shelf.later', $make);

        self::assertSame(['authors SELECT', 'authors UPDATE', 'books SELECT', 'books UPDATE'], $this->tablePrivileges());

        $schema->revokeOnAllTables('update', 'shelf', 'shelf_reader');
        self::assertSame(['authors SELECT', 'books SELECT'], $this->tablePrivileges());

        $schema->revokeOnAllTables('all', 'shelf', 'shelf_reader');
        self::assertSame([], $this->tablePrivileges());
    }

    #[Test]
    public function aTableAndItsColumnsKeepTheirComments(): void
    {
        $schema = $this->db->schema();
        $schema->create('shelf.books', static function (Blueprint $table): void {
            $table->id();
            $table->string('title')->comment("the book's title");
            $table->comment('what the shelf holds');
        });
        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->string('color')->nullable()->comment('its spine');
        });
        $comment = fn(int $column): mixed => $this->db->selectOne("SELECT col_description('shelf.books'::regclass, ?) AS said", [$column])['said'] ?? null;

        self::assertSame('what the shelf holds', $this->db->selectOne("SELECT obj_description('shelf.books'::regclass, 'pg_class') AS said")['said'] ?? null);
        self::assertSame([null, "the book's title", 'its spine'], [$comment(1), $comment(2), $comment(3)]);

        $schema->table('shelf.books', static function (Blueprint $table): void {
            $table->comment('what the shelf holds today');
        });

        self::assertSame('what the shelf holds today', $this->db->selectOne("SELECT obj_description('shelf.books'::regclass, 'pg_class') AS said")['said'] ?? null);
    }

    /**
     * @return list<string>
     */
    private function columnPrivileges(): array
    {
        return array_map(
            static fn(array $row): string => (is_string($row['privilege_type'] ?? null) ? $row['privilege_type'] : '') . ' ' . (is_string($row['column_name'] ?? null) ? $row['column_name'] : ''),
            $this->db->select("SELECT privilege_type, column_name FROM information_schema.column_privileges WHERE table_schema = 'shelf' AND grantee = 'shelf_reader' ORDER BY 1, 2")->all(),
        );
    }

    /**
     * @return list<string>
     */
    private function tablePrivileges(): array
    {
        return array_map(
            static fn(array $row): string => (is_string($row['table_name'] ?? null) ? $row['table_name'] : '') . ' ' . (is_string($row['privilege_type'] ?? null) ? $row['privilege_type'] : ''),
            $this->db->select("SELECT table_name, privilege_type FROM information_schema.role_table_grants WHERE table_schema = 'shelf' AND grantee = 'shelf_reader' ORDER BY 1, 2")->all(),
        );
    }

    /**
     * @return list<string>
     */
    private function privileges(): array
    {
        return array_values(array_filter(
            array_column($this->db->select("SELECT privilege_type FROM information_schema.role_table_grants WHERE table_schema = 'shelf' AND grantee = 'shelf_reader' ORDER BY privilege_type")->all(), 'privilege_type'),
            is_string(...),
        ));
    }

    private function dropRoles(): void
    {
        foreach (['shelf_reader', 'shelf_writer'] as $role) {
            if ($this->db->selectOne('SELECT 1 FROM pg_roles WHERE rolname = ?', [$role]) !== null) {
                $this->db->unprepared('DROP OWNED BY ' . $role);
                $this->db->unprepared('DROP ROLE ' . $role);
            }
        }
    }

    private function as(string $role, callable $work): void
    {
        $this->db->unprepared('SET ROLE ' . $role);

        try {
            $work();
        } finally {
            $this->db->unprepared('RESET ROLE');
        }
    }

    /**
     * @return list<string>
     */
    private function checks(): array
    {
        return array_map(
            static fn(array $row): string => is_string($row['conname'] ?? null) ? $row['conname'] : '',
            $this->db->select("SELECT conname FROM pg_constraint WHERE contype = 'c' AND conrelid = 'shelf.books'::regclass ORDER BY conname")->all(),
        );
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
