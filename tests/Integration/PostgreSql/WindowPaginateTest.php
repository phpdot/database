<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Integration\PostgreSql;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Tests\Integration\WindowPaginateTests;
use PHPUnit\Framework\Attributes\Group;

#[Group('pgsql')]
#[Group('integration')]
final class WindowPaginateTest extends PostgreSqlTestCase
{
    use WindowPaginateTests;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seedWindowRows();
    }

    protected function tearDown(): void
    {
        $this->db->unprepared('DROP TABLE IF EXISTS window_rows');
        parent::tearDown();
    }

    protected function windowDb(): DatabaseConnection
    {
        return $this->db;
    }

    protected function createWindowTable(): void
    {
        $this->db->unprepared('DROP TABLE IF EXISTS window_rows');
        $this->db->unprepared('CREATE TABLE window_rows (id BIGINT PRIMARY KEY, rank INTEGER NULL, title VARCHAR(50) NOT NULL, active SMALLINT NOT NULL)');
    }
}
