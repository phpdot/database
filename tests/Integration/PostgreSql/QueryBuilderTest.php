<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\Exception\QueryException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[Group('pgsql')]
#[Group('integration')]
final class QueryBuilderTest extends PostgreSqlTestCase
{
    #[Test]
    public function connectsWithDefaultCharset(): void
    {
        self::assertTrue($this->db->isConnected());
        self::assertSame('pgsql', $this->db->getDriverName());
    }

    #[Test]
    public function insertGetIdUsesReturning(): void
    {
        $this->createUsersTable();

        $id = $this->db->table('users')->insertGetId(['name' => 'Ann', 'email' => 'ann@example.com', 'age' => 40]);

        self::assertSame(1, $id);
    }

    #[Test]
    public function selectAndAggregates(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        self::assertSame(5, $this->db->table('users')->count());
        self::assertSame(4, $this->db->table('users')->where('active', 1)->count());
        self::assertSame(3, $this->db->table('users')->where('age', '>', 27)->count());
        $max = $this->db->table('users')->max('age');
        self::assertIsNumeric($max);
        self::assertSame(35, (int) $max);
    }

    #[Test]
    public function uniqueConstraintEnforced(): void
    {
        $this->createUsersTable();
        $this->db->table('users')->insert(['name' => 'A', 'email' => 'dup@example.com']);

        $this->expectException(QueryException::class);
        $this->db->table('users')->insert(['name' => 'B', 'email' => 'dup@example.com']);
    }

    #[Test]
    public function whereJsonContainsAndLength(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        self::assertSame(1, $this->db->table('users')->whereJsonContains('tags', ['vip'])->count());
        self::assertSame(5, $this->db->table('users')->whereJsonLength('tags', '>=', 1)->count());
    }

    #[Test]
    public function transactionRollback(): void
    {
        $this->createUsersTable();

        try {
            $this->db->transaction(function (): void {
                $this->db->table('users')->insert(['name' => 'Temp', 'email' => 'temp@example.com']);
                throw new \RuntimeException('rollback');
            });
        } catch (\RuntimeException) {
        }

        self::assertSame(0, $this->db->table('users')->count());
    }

    #[Test]
    public function insertGetKeyReturnsAUuidMadeByTheDatabase(): void
    {
        $this->db->unprepared('CREATE TABLE posts (id UUID PRIMARY KEY DEFAULT gen_random_uuid(), title TEXT NOT NULL)');

        $key = $this->db->table('posts')->insertGetKey(['title' => 'First']);

        self::assertMatchesRegularExpression('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $key);
        self::assertSame('First', $this->db->table('posts')->where('id', $key)->value('title'));
        self::assertSame(0, $this->db->table('posts')->insertGetId(['title' => 'Second']));
        self::assertTrue($this->db->hasModifiedRecords());
    }

    #[Test]
    public function whereLikeIsCaseInsensitiveUnlessAsked(): void
    {
        $this->createUsersTable();
        $this->seedUsers();

        self::assertSame(['Alice'], $this->db->table('users')->whereLike('name', '%ali%')->pluck('name'));
        self::assertSame([], $this->db->table('users')->whereLike('name', '%ali%', caseSensitive: true)->pluck('name'));
        self::assertSame(['Alice'], $this->db->table('users')->whereLike('name', '%Ali%', caseSensitive: true)->pluck('name'));
    }
}
