<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Integration\Sqlite;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Tests\Integration\WindowPaginateTests;

final class WindowPaginateTest extends SqliteTestCase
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
        $this->db->unprepared('CREATE TABLE window_rows (id INTEGER PRIMARY KEY, `rank` INTEGER NULL, title TEXT NOT NULL, active INTEGER NOT NULL)');
    }
}
