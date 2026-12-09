<?php

declare(strict_types=1);

/**
 * The manager is the transaction other packages ask the contracts for.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit;

use PHPdot\Container\Attribute\Binds;
use PHPdot\Contracts\Database\TransactionInterface;
use PHPdot\Database\Config\DatabaseConfig;
use PHPdot\Database\DatabaseManager;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use ReflectionAttribute;
use ReflectionClass;
use RuntimeException;

final class TransactionContractTest extends TestCase
{
    #[Test]
    public function whatTheWorkWroteIsKeptWhenItReturnsAndGoneWhenItThrows(): void
    {
        $manager = new DatabaseManager(self::config());
        $manager->connection()->getPdo()->exec('CREATE TABLE notes (title TEXT)');
        $unit = static fn(TransactionInterface $unit): TransactionInterface => $unit;

        $kept = $unit($manager)->transaction(static function () use ($manager): string {
            $manager->insert('INSERT INTO notes (title) VALUES (?)', ['kept']);

            return 'done';
        });

        try {
            $unit($manager)->transaction(static function () use ($manager): never {
                $manager->insert('INSERT INTO notes (title) VALUES (?)', ['lost']);

                throw new RuntimeException('the event could not be recorded');
            });
            self::fail('the failure was swallowed');
        } catch (RuntimeException $failure) {
            self::assertSame('the event could not be recorded', $failure->getMessage());
        }

        self::assertSame('done', $kept);
        self::assertSame(['kept'], $manager->select('SELECT title FROM notes')->column('title'));
    }

    #[Test]
    public function theManagerDeclaresItselfAsTheTransactionOfTheContracts(): void
    {
        $bound = array_map(
            static fn(ReflectionAttribute $attribute): string => $attribute->newInstance()->interface,
            new ReflectionClass(DatabaseManager::class)->getAttributes(Binds::class),
        );

        self::assertContains(TransactionInterface::class, $bound);
    }

    private static function config(): DatabaseConfig
    {
        return new DatabaseConfig(default: 'default', connections: ['default' => ['driver' => 'sqlite', 'database' => ':memory:']]);
    }
}
