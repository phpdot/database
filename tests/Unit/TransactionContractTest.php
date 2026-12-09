<?php

declare(strict_types=1);

/**
 * The connection is the transaction other packages ask the contracts for: the one the stores
 * write through, so what they wrote goes back with it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit;

use PHPdot\Contracts\Database\TransactionInterface;
use PHPdot\Database\Connection\Sqlite\SqliteConfig;
use PHPdot\Database\DatabaseConnection;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class TransactionContractTest extends TestCase
{
    #[Test]
    public function whatWasWrittenThroughTheConnectionIsKeptWhenTheWorkReturnsAndGoneWhenItThrows(): void
    {
        $connection = new DatabaseConnection(new SqliteConfig(database: ':memory:'));
        $connection->unprepared('CREATE TABLE notes (title TEXT)');
        $unit = static fn(TransactionInterface $unit): TransactionInterface => $unit;

        $kept = $unit($connection)->transaction(static function () use ($connection): string {
            $connection->insert('INSERT INTO notes (title) VALUES (?)', ['kept']);

            return 'done';
        });

        try {
            $unit($connection)->transaction(static function () use ($connection): never {
                $connection->insert('INSERT INTO notes (title) VALUES (?)', ['lost']);

                throw new RuntimeException('the event could not be recorded');
            });
            self::fail('the failure was swallowed');
        } catch (RuntimeException $failure) {
            self::assertSame('the event could not be recorded', $failure->getMessage());
        }

        self::assertSame('done', $kept);
        self::assertSame(['kept'], $connection->select('SELECT title FROM notes')->column('title'));
    }
}
