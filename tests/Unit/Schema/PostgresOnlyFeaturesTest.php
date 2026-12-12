<?php

declare(strict_types=1);

/**
 * What only PostgreSQL is taught so far is refused by the other drivers, when a table is
 * created and when it is altered: never skipped in silence.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit\Schema;

use Closure;
use PHPdot\Database\Exception\SchemaException;
use PHPdot\Database\Query\Expression;
use PHPdot\Database\Schema\Blueprint;
use PHPdot\Database\Schema\Grammar\MySqlSchemaGrammar;
use PHPdot\Database\Schema\Grammar\SchemaGrammar;
use PHPdot\Database\Schema\Grammar\SqliteSchemaGrammar;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

final class PostgresOnlyFeaturesTest extends TestCase
{
    /**
     * @param Closure(Blueprint): void $asks
     */
    #[Test]
    #[DataProvider('features')]
    public function theOtherDriversRefuseIt(Closure $asks, string $feature): void
    {
        foreach ([[new MySqlSchemaGrammar(), 'mysql'], [new SqliteSchemaGrammar(), 'sqlite']] as [$grammar, $driver]) {
            foreach (['create', 'alter'] as $path) {
                $blueprint = new Blueprint('books');
                $blueprint->string('title');
                $asks($blueprint);

                try {
                    self::compile($grammar, $blueprint, $path);
                    self::fail(sprintf('%s skipped %s on %s in silence', $driver, $feature, $path));
                } catch (SchemaException $refused) {
                    self::assertSame(sprintf('Operation "%s" is not supported by the "%s" driver', $feature, $driver), $refused->getMessage());
                }
            }
        }
    }

    /**
     * @return iterable<string, array{Closure(Blueprint): void, string}>
     */
    public static function features(): iterable
    {
        yield 'a partial index' => [static function (Blueprint $table): void {
            $table->unique('title')->where('deleted_at IS NULL');
        }, 'a partial index'];
        yield 'an index on an expression' => [static function (Blueprint $table): void {
            $table->unique(new Expression('lower(title)'), 'books_title_once');
        }, 'an index on an expression'];
        yield 'a time with its zone' => [static function (Blueprint $table): void {
            $table->timestampTz('lent_at');
        }, 'a time with its zone'];
        yield 'an index comment' => [static function (Blueprint $table): void {
            $table->index('title')->comment('the list page');
        }, 'an index comment'];
        yield 'a named check' => [static function (Blueprint $table): void {
            $table->check('books_title_length', 'char_length(title) <= 200');
        }, 'a named check'];
        yield 'dropping a named check' => [static function (Blueprint $table): void {
            $table->dropCheck('books_title_length');
        }, 'a named check'];
        yield 'a trigger' => [static function (Blueprint $table): void {
            $table->trigger('books_touch')->before('update')->execute('touch');
        }, 'a trigger'];
        yield 'dropping a trigger' => [static function (Blueprint $table): void {
            $table->dropTrigger('books_touch');
        }, 'a trigger'];
        yield 'a partitioned table' => [static function (Blueprint $table): void {
            $table->partitionByRange('created_at');
        }, 'a partitioned table'];
        yield 'row-level security' => [static function (Blueprint $table): void {
            $table->enableRowSecurity();
        }, 'row-level security'];
        yield 'a policy' => [static function (Blueprint $table): void {
            $table->policy('books_own')->for('select')->using('true');
        }, 'row-level security'];
        yield 'dropping a policy' => [static function (Blueprint $table): void {
            $table->dropPolicy('books_own');
        }, 'row-level security'];
        yield 'a table spread by hash' => [static function (Blueprint $table): void {
            $table->partitionByHash('workspace_id');
        }, 'a partitioned table'];
        yield 'a replica identity' => [static function (Blueprint $table): void {
            $table->replicaIdentity();
        }, 'a replica identity'];
    }

    private static function compile(SchemaGrammar $grammar, Blueprint $blueprint, string $path): void
    {
        if ($path === 'alter') {
            $grammar->compileAlter($blueprint);

            return;
        }

        $grammar->compileCreate($blueprint);
        $grammar->compileCreateIndexes($blueprint);
    }
}
