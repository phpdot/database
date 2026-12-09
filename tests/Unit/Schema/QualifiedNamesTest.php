<?php

declare(strict_types=1);

/**
 * A table name may carry its schema in front; the prefix belongs to the table, never the schema.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit\Schema;

use PHPdot\Database\Exception\SchemaException;
use PHPdot\Database\Query\Grammar\PostgresGrammar;
use PHPdot\Database\Schema\Grammar\MySqlSchemaGrammar;
use PHPdot\Database\Schema\Grammar\PostgresSchemaGrammar;
use PHPdot\Database\Schema\Grammar\SqliteSchemaGrammar;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class QualifiedNamesTest extends TestCase
{
    #[Test]
    public function theSchemaAndTheTableAreQuotedApartAndThePrefixGoesOnTheTable(): void
    {
        $schema = new PostgresSchemaGrammar();
        $query = new PostgresGrammar();

        self::assertSame('"shelf"."books"', $schema->wrapTable('shelf.books'));
        self::assertSame('"books"', $schema->wrapTable('books'));
        self::assertSame(['shelf', 'books', null], [$schema->schemaOf('shelf.books'), $schema->bare('shelf.books'), $schema->schemaOf('books')]);

        $schema->setTablePrefix('app_');
        $query->setTablePrefix('app_');

        self::assertSame('"shelf"."app_books"', $schema->wrapTable('shelf.books'));
        self::assertSame('"shelf"."app_books"', $query->wrapTable('shelf.books'));
        self::assertSame('"app_books"', $query->wrapTable('books'));
    }

    #[Test]
    public function driversWithoutSchemasSaySoInsteadOfDoingNothing(): void
    {
        foreach ([[new MySqlSchemaGrammar(), 'mysql'], [new SqliteSchemaGrammar(), 'sqlite']] as [$grammar, $driver]) {
            foreach ([static fn(): string => $grammar->compileCreateSchema('shelf'), static fn(): string => $grammar->compileDropSchema('shelf', false, false)] as $compile) {
                try {
                    $compile();
                    self::fail($driver . ' pretended to have schemas');
                } catch (SchemaException $refused) {
                    self::assertSame('Operation "a schema" is not supported by the "' . $driver . '" driver', $refused->getMessage());
                }
            }
        }
    }
}
