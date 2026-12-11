<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Integration\Sqlite;

use PHPdot\Contracts\Pagination\CursorPaginator;
use PHPdot\Contracts\Pagination\Paginator;
use PHPdot\Database\Exception\InvalidCursorException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Query\Builder;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Result\ResultSet;
use PHPUnit\Framework\Attributes\Test;

final class QueryBuilderTest extends SqliteTestCase
{
    #[Test]
    public function getReturnsCorrectData(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->get();

        self::assertInstanceOf(ResultSet::class, $result);
        self::assertSame(5, $result->count());
        self::assertSame('Alice', $result->first()['name'] ?? null);
    }

    #[Test]
    public function firstReturnsSingleRow(): void
    {
        $this->seedUsers();

        $row = $this->db->table('users')->where('name', 'Bob')->first();

        self::assertIsArray($row);
        self::assertSame('Bob', $row['name']);
        self::assertSame('bob@example.com', $row['email']);
    }

    #[Test]
    public function firstReturnsNullWhenEmpty(): void
    {
        $row = $this->db->table('users')->where('name', 'Nobody')->first();

        self::assertNull($row);
    }

    #[Test]
    public function findById(): void
    {
        $this->seedUsers();

        $row = $this->db->table('users')->find(1);

        self::assertIsArray($row);
        self::assertSame('Alice', $row['name']);
    }

    #[Test]
    public function valueReturnsSingleValue(): void
    {
        $this->seedUsers();

        $email = $this->db->table('users')->where('name', 'Alice')->value('email');

        self::assertSame('alice@example.com', $email);
    }

    #[Test]
    public function emptyWhereInExecutesAndMatchesNothing(): void
    {
        $this->seedUsers();

        self::assertSame(0, $this->db->table('users')->whereIn('id', [])->count());

        self::assertSame(5, $this->db->table('users')->whereNotIn('id', [])->count());
    }

    #[Test]
    public function pluckWithoutKey(): void
    {
        $this->seedUsers();

        $names = $this->db->table('users')->orderBy('id')->pluck('name');

        self::assertSame(['Alice', 'Bob', 'Charlie', 'Diana', 'Eve'], $names);
    }

    #[Test]
    public function pluckWithKey(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->orderBy('id')->pluck('name', 'email');

        self::assertSame('Alice', $result['alice@example.com']);
        self::assertSame('Bob', $result['bob@example.com']);
    }

    #[Test]
    public function existsReturnsTrue(): void
    {
        $this->seedUsers();

        self::assertTrue($this->db->table('users')->where('name', 'Alice')->exists());
    }

    #[Test]
    public function doesntExistReturnsTrue(): void
    {
        self::assertTrue($this->db->table('users')->doesntExist());
    }

    #[Test]
    public function whereEquals(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->where('name', 'Alice')->get();

        self::assertSame(1, $result->count());
    }

    #[Test]
    public function whereGreaterThan(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->where('age', '>', 30)->get();

        self::assertSame(1, $result->count());
        self::assertSame('Charlie', $result->first()['name'] ?? null);
    }

    #[Test]
    public function whereLessThan(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->where('age', '<', 25)->get();

        self::assertSame(1, $result->count());
        self::assertSame('Eve', $result->first()['name'] ?? null);
    }

    #[Test]
    public function whereLike(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->where('name', 'LIKE', 'A%')->get();

        self::assertSame(1, $result->count());
        self::assertSame('Alice', $result->first()['name'] ?? null);
    }

    #[Test]
    public function orWhere(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')
            ->where('name', 'Alice')
            ->orWhere('name', 'Bob')
            ->get();

        self::assertSame(2, $result->count());
    }

    #[Test]
    public function whereIn(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->whereIn('name', ['Alice', 'Bob', 'Eve'])->get();

        self::assertSame(3, $result->count());
    }

    #[Test]
    public function whereNotIn(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->whereNotIn('name', ['Alice', 'Bob'])->get();

        self::assertSame(3, $result->count());
    }

    #[Test]
    public function whereBetween(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->whereBetween('age', 25, 30)->get();

        self::assertSame(3, $result->count());
    }

    #[Test]
    public function whereNull(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->whereNull('created_at')->get();

        self::assertSame(5, $result->count());
    }

    #[Test]
    public function whereNotNull(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->whereNotNull('age')->get();

        self::assertSame(5, $result->count());
    }

    #[Test]
    public function whereColumn(): void
    {
        $this->db->unprepared('CREATE TABLE pairs (id INTEGER PRIMARY KEY, a INTEGER, b INTEGER)');
        $this->db->table('pairs')->insertBatch([
            ['a' => 1, 'b' => 1],
            ['a' => 2, 'b' => 3],
            ['a' => 5, 'b' => 5],
        ]);

        $result = $this->db->table('pairs')->whereColumn('a', '=', 'b')->get();

        self::assertSame(2, $result->count());
    }

    #[Test]
    public function nestedWhereWithClosure(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')
            ->where('active', 1)
            ->where(function (Builder $query): void {
                $query->where('age', '>', 28)
                    ->orWhere('name', 'Eve');
            })
            ->get();

        self::assertSame(2, $result->count());
    }

    #[Test]
    public function orderBy(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->orderBy('age', 'asc')->get();

        self::assertSame('Eve', $result->first()['name'] ?? null);
    }

    #[Test]
    public function orderByDesc(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->orderByDesc('age')->get();

        self::assertSame('Charlie', $result->first()['name'] ?? null);
    }

    #[Test]
    public function limitAndOffset(): void
    {
        $this->seedUsers();

        $result = $this->db->table('users')->orderBy('id')->limit(2)->offset(1)->get();

        self::assertSame(2, $result->count());
        self::assertSame('Bob', $result->first()['name'] ?? null);
    }

    #[Test]
    public function groupByWithCount(): void
    {
        $this->seedUsers();
        $this->seedPosts();

        $result = $this->db->table('posts')
            ->select([new Expression('"user_id", COUNT(*) AS "post_count"')])
            ->groupBy('user_id')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        self::assertSame(1, $result->count());
    }

    #[Test]
    public function countsMatchingRows(): void
    {
        $this->seedUsers();

        self::assertSame(5, $this->db->table('users')->count());
    }

    #[Test]
    public function countOnGroupedQueryReturnsNumberOfGroups(): void
    {
        $this->seedUsers();

        $count = $this->db->table('users')
            ->select(['active'])
            ->groupBy('active')
            ->count();

        self::assertSame(2, $count);
    }

    #[Test]
    public function sum(): void
    {
        $this->seedUsers();

        self::assertSame(850.5, $this->db->table('users')->sum('balance'));
    }

    #[Test]
    public function avg(): void
    {
        $this->seedUsers();

        $avg = $this->db->table('users')->avg('age');

        self::assertEqualsWithDelta(28.0, $avg, 0.01);
    }

    #[Test]
    public function min(): void
    {
        $this->seedUsers();

        self::assertEquals(22, $this->db->table('users')->min('age'));
    }

    #[Test]
    public function max(): void
    {
        $this->seedUsers();

        self::assertEquals(35, $this->db->table('users')->max('age'));
    }

    #[Test]
    public function innerJoinWithResults(): void
    {
        $this->seedUsers();
        $this->seedPosts();

        $result = $this->db->table('users')
            ->join('posts', 'users.id', '=', 'posts.user_id')
            ->select(['users.name', 'posts.title'])
            ->get();

        self::assertSame(3, $result->count());
    }

    #[Test]
    public function leftJoinIncludesNulls(): void
    {
        $this->seedUsers();
        $this->seedPosts();

        $result = $this->db->table('users')
            ->leftJoin('posts', 'users.id', '=', 'posts.user_id')
            ->select(['users.name', 'posts.title'])
            ->get();

        self::assertSame(6, $result->count());
    }

    #[Test]
    public function insertAndVerify(): void
    {
        $this->db->table('users')->insert([
            'name' => 'Test',
            'email' => 'test@example.com',
            'age' => 40,
        ]);

        $row = $this->db->table('users')->where('email', 'test@example.com')->first();

        self::assertIsArray($row);
        self::assertSame('Test', $row['name']);
    }

    #[Test]
    public function insertGetIdReturnsId(): void
    {
        $id = $this->db->table('users')->insertGetId([
            'name' => 'Test',
            'email' => 'test@example.com',
        ]);

        self::assertSame(1, $id);

        $id2 = $this->db->table('users')->insertGetId([
            'name' => 'Test2',
            'email' => 'test2@example.com',
        ]);

        self::assertSame(2, $id2);
    }

    #[Test]
    public function insertGetIdRunsThroughLoggedWritePath(): void
    {
        $this->db->flushQueryLog();
        $this->db->enableQueryLog();

        $id = $this->db->table('users')->insertGetId([
            'name' => 'Logged',
            'email' => 'logged@example.com',
        ]);

        $log = $this->db->flushQueryLog();
        $this->db->disableQueryLog();

        self::assertSame(1, $id);
        self::assertNotEmpty($log);
        self::assertStringContainsStringIgnoringCase('INSERT INTO', $log[0]['query']);
    }

    #[Test]
    public function insertBatch(): void
    {
        $this->db->table('users')->insertBatch([
            ['name' => 'A', 'email' => 'a@test.com'],
            ['name' => 'B', 'email' => 'b@test.com'],
            ['name' => 'C', 'email' => 'c@test.com'],
        ]);

        self::assertSame(3, $this->db->table('users')->count());
    }

    #[Test]
    public function insertOrIgnoreSkipsDuplicates(): void
    {
        $this->db->table('users')->insert([
            'name' => 'Test',
            'email' => 'dup@example.com',
        ]);

        $this->db->table('users')->insertOrIgnore([
            'name' => 'Test2',
            'email' => 'dup@example.com',
        ]);

        self::assertSame(1, $this->db->table('users')->count());
    }

    #[Test]
    public function updateAndVerify(): void
    {
        $this->seedUsers();

        $affected = $this->db->table('users')->where('name', 'Alice')->update(['age' => 31]);

        self::assertSame(1, $affected);

        $row = $this->db->table('users')->where('name', 'Alice')->first();
        self::assertEquals(31, $row['age'] ?? null);
    }

    #[Test]
    public function increment(): void
    {
        $this->seedUsers();

        $this->db->table('users')->where('name', 'Alice')->increment('age', 5);

        $row = $this->db->table('users')->where('name', 'Alice')->first();
        self::assertEquals(35, $row['age'] ?? null);
    }

    #[Test]
    public function decrement(): void
    {
        $this->seedUsers();

        $this->db->table('users')->where('name', 'Alice')->decrement('age', 3);

        $row = $this->db->table('users')->where('name', 'Alice')->first();
        self::assertEquals(27, $row['age'] ?? null);
    }

    #[Test]
    public function upsertInsertNew(): void
    {
        $this->db->table('users')->upsert(
            ['name' => 'New', 'email' => 'new@example.com', 'age' => 20],
            ['email'],
            ['name', 'age'],
        );

        self::assertSame(1, $this->db->table('users')->count());
        self::assertSame('New', $this->db->table('users')->where('email', 'new@example.com')->value('name'));
    }

    #[Test]
    public function upsertUpdateExisting(): void
    {
        $this->db->table('users')->insert(['name' => 'Old', 'email' => 'upsert@example.com', 'age' => 20]);

        $this->db->table('users')->upsert(
            ['name' => 'Updated', 'email' => 'upsert@example.com', 'age' => 99],
            ['email'],
            ['name', 'age'],
        );

        self::assertSame(1, $this->db->table('users')->count());
        self::assertSame('Updated', $this->db->table('users')->where('email', 'upsert@example.com')->value('name'));
    }

    #[Test]
    public function deleteWithWhere(): void
    {
        $this->seedUsers();

        $deleted = $this->db->table('users')->where('name', 'Alice')->delete();

        self::assertSame(1, $deleted);
        self::assertSame(4, $this->db->table('users')->count());
    }

    #[Test]
    public function truncate(): void
    {
        $this->seedUsers();

        $this->db->table('users')->truncate();

        self::assertSame(0, $this->db->table('users')->count());
    }

    #[Test]
    public function truncateResetsAutoIncrementOnSqlite(): void
    {
        $this->seedUsers();

        $this->db->table('users')->truncate();

        $id = $this->db->table('users')->insertGetId([
            'name' => 'Fresh',
            'email' => 'fresh@example.com',
        ]);

        self::assertSame(1, $id);
    }

    #[Test]
    public function chunkProcessesAll(): void
    {
        $this->seedUsers();

        $allNames = [];
        $this->db->table('users')->orderBy('id')->chunk(2, function (ResultSet $results) use (&$allNames): void {
            foreach ($results->all() as $row) {
                $allNames[] = $row['name'];
            }
        });

        self::assertCount(5, $allNames);
    }

    #[Test]
    public function lazyYieldsAll(): void
    {
        $this->seedUsers();

        $count = 0;
        foreach ($this->db->table('users')->orderBy('id')->lazy(2) as $row) {
            $count++;
        }

        self::assertSame(5, $count);
    }

    #[Test]
    public function paginateReturnsCorrectTotals(): void
    {
        $this->seedUsers();

        $page = $this->db->table('users')->orderBy('id')->paginate(1, 2);

        self::assertInstanceOf(Paginator::class, $page);
        self::assertSame(5, $page->total);
        self::assertSame(2, count($page->items));
        self::assertSame(1, $page->current_page);
        self::assertTrue($page->has_more);
    }

    #[Test]
    public function simplePaginate(): void
    {
        $this->seedUsers();

        $page = $this->db->table('users')->orderBy('id')->simplePaginate(1, 2);

        self::assertInstanceOf(Paginator::class, $page);
        self::assertSame(2, count($page->items));
        self::assertTrue($page->has_more);
    }

    #[Test]
    public function simplePaginateWalksEveryRowWithoutGaps(): void
    {
        $this->seedUsers();

        $seen = [];
        for ($p = 1; $p <= 10; $p++) {
            $page = $this->db->table('users')->orderBy('id')->simplePaginate($p, 2);
            foreach ($page->items as $row) {
                self::assertIsNumeric($row['id']);
                $seen[] = (int) $row['id'];
            }
            if (!$page->has_more) {
                break;
            }
        }

        self::assertSame([1, 2, 3, 4, 5], $seen);
    }

    #[Test]
    public function cursorPaginate(): void
    {
        $this->seedUsers();

        $page = $this->db->table('users')->cursorPaginate(2, null, 'id');

        self::assertInstanceOf(CursorPaginator::class, $page);
        self::assertSame(2, count($page->items));
        self::assertTrue($page->has_more);
        self::assertNotNull($page->next_cursor);
    }

    #[Test]
    public function cursorPaginateRejectsAnUndecodableCursor(): void
    {
        $this->seedUsers();

        $this->expectException(InvalidCursorException::class);

        $this->db->table('users')->cursorPaginate(2, '!!not-base64!!', 'id');
    }

    #[Test]
    public function cloneProducesIndependentQueries(): void
    {
        $this->seedUsers();

        $base = $this->db->table('users')->where('active', 1);
        $clone = clone $base;
        $clone->where('age', '>', 28);

        self::assertSame(4, $base->count());
        self::assertSame(1, $clone->count());
    }

    #[Test]
    public function aggregateDropsBindingsOfTheSelectColumnsItReplaces(): void
    {
        $this->seedUsers();
        $this->seedPosts();

        $query = $this->db->table('users')
            ->select(['users.id'])
            ->selectSub(
                $this->db->table('posts')
                    ->selectRaw('COUNT(*)')
                    ->where('published', 1)
                    ->whereColumn('user_id', '=', 'users.id'),
                'published_posts',
            )
            ->where('active', 1);

        self::assertSame([1, 1], $query->getBindings());
        self::assertSame(4, $query->count());
        self::assertSame(4, $query->paginate(1, 2)->total);
    }

    #[Test]
    public function insertGetKeyReturnsAnIntegerKeyAsString(): void
    {
        $key = $this->db->table('users')->insertGetKey(['name' => 'Keyed', 'email' => 'keyed@example.com']);

        self::assertSame('1', $key);
    }

    #[Test]
    public function insertGetKeyReturnsATextKeyMadeByTheDatabase(): void
    {
        $this->db->unprepared("CREATE TABLE notes (id TEXT PRIMARY KEY DEFAULT (lower(hex(randomblob(16)))), body TEXT NOT NULL)");

        $key = $this->db->table('notes')->insertGetKey(['body' => 'hello']);

        self::assertMatchesRegularExpression('/^[0-9a-f]{32}$/', $key);
        self::assertSame('hello', $this->db->table('notes')->where('id', $key)->value('body'));
    }

    #[Test]
    public function insertGetKeyIsAWrite(): void
    {
        $this->db->reset();
        self::assertFalse($this->db->hasModifiedRecords());

        $this->db->table('users')->insertGetKey(['name' => 'Written', 'email' => 'written@example.com']);

        self::assertTrue($this->db->hasModifiedRecords());
    }

    #[Test]
    public function insertGetKeyIsOnlyRecordedWhilePretending(): void
    {
        $queries = $this->db->pretend(function (): void {
            self::assertSame('', $this->db->table('users')->insertGetKey(['name' => 'Ghost', 'email' => 'ghost@example.com']));
        });

        self::assertCount(1, $queries);
        self::assertStringContainsString('RETURNING "id"', $queries[0]);
        self::assertSame(0, $this->db->table('users')->count());
    }

    #[Test]
    public function whereLikeIsCaseInsensitive(): void
    {
        $this->seedUsers();

        self::assertSame(['Alice'], $this->db->table('users')->whereLike('name', '%ALI%')->pluck('name'));
    }


    #[Test]
    public function whereLikeRefusesACaseSensitiveMatch(): void
    {
        $this->seedUsers();

        $this->expectException(QueryException::class);
        $this->expectExceptionMessage('Case-sensitive LIKE is not supported by the sqlite driver.');

        $this->db->table('users')->whereLike('name', '%Ali%', caseSensitive: true)->get();
    }
}
