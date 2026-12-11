<?php

declare(strict_types=1);

/**
 * The window walk, the same on every engine: each engine's test case gives the table, these give the walks.
 *
 * Ten rows with ties and NULLs in `rank`, so every walk crosses equal sort values and the NULL boundary. Each
 * expectation is computed from the seed in PHP rather than written out, so the order under test is the stated
 * one — `rank` with NULL smallest, then `id` — and nothing else.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration;

use InvalidArgumentException;
use PHPdot\Contracts\Pagination\WindowPaginator;
use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\InvalidCursorException;
use PHPdot\Database\Query\Direction;
use PHPdot\Database\Query\Expression;
use PHPUnit\Framework\Attributes\Test;

trait WindowPaginateTests
{
    /**
     * @var array<int, array{rank: int|null, title: string, active: int}>
     */
    private const array WINDOW_SEED = [
        1 => ['rank' => 3, 'title' => 'Kilo', 'active' => 1],
        2 => ['rank' => 1, 'title' => 'alpha', 'active' => 1],
        3 => ['rank' => 2, 'title' => 'Echo', 'active' => 0],
        4 => ['rank' => null, 'title' => 'delta', 'active' => 1],
        5 => ['rank' => 2, 'title' => 'Bravo', 'active' => 1],
        6 => ['rank' => 1, 'title' => 'hotel', 'active' => 1],
        7 => ['rank' => 3, 'title' => 'Golf', 'active' => 0],
        8 => ['rank' => null, 'title' => 'charlie', 'active' => 1],
        9 => ['rank' => 2, 'title' => 'india', 'active' => 1],
        10 => ['rank' => 1, 'title' => 'Juliet', 'active' => 1],
    ];

    abstract protected function windowDb(): DatabaseConnection;

    abstract protected function createWindowTable(): void;

    #[Test]
    public function aWindowOpensAtTheStartWithNothingBeforeIt(): void
    {
        $window = $this->ranked(3);

        self::assertInstanceOf(WindowPaginator::class, $window);
        self::assertSame(array_slice($this->expected(), 0, 3), $this->ids($window));
        self::assertFalse($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function aWindowFromTheEndHoldsTheLastRowsInReadingOrder(): void
    {
        $window = $this->ranked(3, fromEnd: true);

        self::assertSame(array_slice($this->expected(), -3), $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function walkingOnAcrossTiesAndNullsVisitsEveryRowOnceInOrder(): void
    {
        foreach (['asc', 'desc'] as $direction) {
            $seen = [];
            $window = $this->ranked(3, direction: $direction);

            while (true) {
                $seen = [...$seen, ...$this->ids($window)];

                if (!$window->more_after) {
                    break;
                }

                $window = $this->ranked(3, after: (string) end($seen), direction: $direction);
            }

            self::assertSame($this->expected($direction), $seen, $direction);
        }
    }

    #[Test]
    public function walkingBackFromTheEndVisitsEveryRowOnceInOrder(): void
    {
        foreach (['asc', 'desc'] as $direction) {
            $window = $this->ranked(4, direction: $direction, fromEnd: true);
            $seen = $this->ids($window);

            while ($window->more_before) {
                $window = $this->ranked(4, before: (string) $seen[0], direction: $direction);
                $seen = [...$this->ids($window), ...$seen];
                self::assertTrue($window->more_after);
            }

            self::assertSame($this->expected($direction), $seen, $direction);
        }
    }

    #[Test]
    public function aWindowAroundARowPutsItInTheMiddle(): void
    {
        $order = $this->expected();
        $window = $this->ranked(5, around: (string) $order[5]);

        self::assertSame(array_slice($order, 3, 5), $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function aWindowAroundARowNearTheStartHoldsWhatThereIs(): void
    {
        $order = $this->expected();
        $window = $this->ranked(5, around: (string) $order[0]);

        self::assertSame(array_slice($order, 0, 3), $this->ids($window));
        self::assertFalse($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function aWindowAroundARowOutsideTheListIsEmpty(): void
    {
        $window = $this->windowDb()->table('window_rows')->where('active', 1)
            ->windowPaginate(5, around: '3', sort: 'rank');

        self::assertSame([], $window->items);
        self::assertFalse($window->more_before);
        self::assertFalse($window->more_after);
    }

    #[Test]
    public function aCursorRowOutsideTheListIsRefusedExactlyLikeOneThatIsGone(): void
    {
        $refusal = function (string $cursor, string $way): string {
            try {
                $this->windowDb()->table('window_rows')->where('active', 1)->orWhere('title', 'nobody')
                    ->windowPaginate(2, sort: 'rank', after: $way === 'after' ? $cursor : null, before: $way === 'before' ? $cursor : null);
            } catch (InvalidCursorException $refused) {
                return $refused::class . '|' . $refused->getMessage() . '|' . $refused->getCode();
            }

            self::fail("A cursor outside the list ({$cursor}) was walked from.");
        };

        foreach (['after', 'before'] as $way) {
            self::assertSame($refusal('999', $way), $refusal('3', $way), 'a row the query does not hold, such as another tenant\'s');
            self::assertSame($refusal('999', $way), $refusal('7', $way));
        }
    }

    #[Test]
    public function aCursorRowThatIsGoneIsRefused(): void
    {
        $this->windowDb()->table('window_rows')->where('id', 5)->delete();

        $this->expectException(InvalidCursorException::class);

        $this->ranked(3, after: '5');
    }

    #[Test]
    public function aGoneRowIsStillACursorWhenTheListIsOrderedByItsKey(): void
    {
        $this->windowDb()->table('window_rows')->where('id', 5)->delete();

        $window = $this->windowDb()->table('window_rows')->windowPaginate(2, after: '5');

        self::assertSame([6, 7], $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function anOrAmongTheWheresStaysInsideTheList(): void
    {
        $window = $this->windowDb()->table('window_rows')
            ->where('rank', 1)->orWhere('rank', 3)
            ->windowPaginate(10, after: '2', sort: 'rank');

        self::assertSame([6, 10, 1, 7], $this->ids($window));
    }

    #[Test]
    public function anExpressionCanOrderTheList(): void
    {
        $window = $this->windowDb()->table('window_rows')
            ->windowPaginate(3, after: '5', sort: new Expression('lower(title)'));

        self::assertSame([8, 4, 3], $this->ids($window));
    }

    #[Test]
    public function aWindowIsNeverLargerThanAsked(): void
    {
        $window = $this->ranked(1, around: '9');

        self::assertSame([9], $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function anOrderedQueryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->windowDb()->table('window_rows')->orderBy('title')->windowPaginate(3);
    }

    #[Test]
    public function twoCursorsAreRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->windowDb()->table('window_rows')->windowPaginate(3, before: '1', after: '2');
    }

    #[Test]
    public function aLimitedQueryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->windowDb()->table('window_rows')->limit(5)->windowPaginate(3);
    }

    #[Test]
    public function anOffsetQueryIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->windowDb()->table('window_rows')->offset(2)->windowPaginate(3);
    }

    #[Test]
    public function aGroupedHavingOrDistinctQueryIsRefused(): void
    {
        $table = fn(): \PHPdot\Database\Query\Builder => $this->windowDb()->table('window_rows');

        foreach ([
            'groupBy' => $table()->groupBy('rank'),
            'groupByRaw' => $table()->groupByRaw('active'),
            'having' => $table()->having('id', '>', 1),
            'distinct' => $table()->distinct(),
        ] as $what => $query) {
            try {
                $query->windowPaginate(3);
                self::fail("A query with {$what} was walked.");
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString('windowPaginate()', $refused->getMessage(), $what);
            }
        }
    }

    #[Test]
    public function aDirectionThatIsNeitherAscNorDescIsRefused(): void
    {
        foreach (['descending', 'down', '', 'ASC;'] as $direction) {
            try {
                $this->windowDb()->table('window_rows')->windowPaginate(3, direction: $direction);
                self::fail("Direction '{$direction}' was read as one.");
            } catch (InvalidArgumentException $refused) {
                self::assertStringContainsString('asc', $refused->getMessage());
            }
        }
    }

    #[Test]
    public function aColumnTheQueryNamesWindowSortIsKept(): void
    {
        $window = $this->windowDb()->table('window_rows')
            ->select(['id', new Expression('title AS window_sort')])
            ->windowPaginate(3, around: '5', sort: 'rank');

        self::assertSame([3, 5, 9], $this->ids($window));
        self::assertSame(['Echo', 'Bravo', 'india'], array_column($window->items, 'window_sort'));

        foreach ($window->items as $row) {
            self::assertSame(['id', 'window_sort'], array_keys($row));
        }
    }

    #[Test]
    public function aWindowOfNoRowsIsRefused(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->windowDb()->table('window_rows')->windowPaginate(0);
    }

    #[Test]
    public function theDirectionReadsTheSameAsAnEnumOrAsText(): void
    {
        $query = fn(Direction|string $direction): array => $this->ids(
            $this->windowDb()->table('window_rows')->windowPaginate(4, after: '7', sort: 'rank', direction: $direction),
        );

        self::assertSame($query('desc'), $query(Direction::DESC));
        self::assertSame($query('DESC'), $query(Direction::DESC));
        self::assertSame($query('asc'), $query(Direction::ASC));
        self::assertNotSame($query('asc'), $query('desc'));
    }

    #[Test]
    public function walkingBackFromARowWithNoSortValueStaysAmongTheSmallest(): void
    {
        $window = $this->ranked(5, before: '8');

        self::assertSame([4], $this->ids($window));
        self::assertFalse($window->more_before);
        self::assertTrue($window->more_after);
    }

    #[Test]
    public function aWindowAroundARowKeepsOnlyTheColumnsAsked(): void
    {
        $window = $this->windowDb()->table('window_rows')->select(['id', 'title'])
            ->windowPaginate(3, around: '5', sort: 'rank');

        self::assertSame([3, 5, 9], $this->ids($window));

        foreach ($window->items as $row) {
            self::assertSame(['id', 'title'], array_keys($row));
        }
    }

    #[Test]
    public function aListOrderedByItsKeyWalksBackAndAround(): void
    {
        $back = $this->windowDb()->table('window_rows')->windowPaginate(3, before: '5');
        $around = $this->windowDb()->table('window_rows')->windowPaginate(3, around: '10');

        self::assertSame([2, 3, 4], $this->ids($back));
        self::assertTrue($back->more_before);
        self::assertTrue($back->more_after);
        self::assertSame([9, 10], $this->ids($around));
        self::assertTrue($around->more_before);
        self::assertFalse($around->more_after);
    }

    #[Test]
    public function theLastWindowSaysNothingFollows(): void
    {
        $order = $this->expected();
        $window = $this->ranked(5, after: (string) $order[6]);

        self::assertSame(array_slice($order, 7), $this->ids($window));
        self::assertTrue($window->more_before);
        self::assertFalse($window->more_after);
    }

    /**
     * @return WindowPaginator<array<string, mixed>>
     */
    private function ranked(
        int $perPage,
        null|string $before = null,
        null|string $after = null,
        null|string $around = null,
        string $direction = 'asc',
        bool $fromEnd = false,
    ): WindowPaginator {
        return $this->windowDb()->table('window_rows')
            ->windowPaginate($perPage, $before, $after, $around, 'rank', $direction, 'id', $fromEnd);
    }

    /**
     * The seed's ids in the window's order: `rank` with NULL smallest, then `id`; reversed whole for desc.
     *
     * @return list<int>
     */
    private function expected(string $direction = 'asc', bool $active = false): array
    {
        $rows = array_filter(self::WINDOW_SEED, static fn(array $row): bool => !$active || $row['active'] === 1);
        $ids = array_keys($rows);

        usort($ids, static fn(int $a, int $b): int => [$rows[$a]['rank'] ?? PHP_INT_MIN, $a] <=> [$rows[$b]['rank'] ?? PHP_INT_MIN, $b]);

        return $direction === 'desc' ? array_reverse($ids) : $ids;
    }

    /**
     * @param WindowPaginator<array<string, mixed>> $window
     *
     * @return list<int>
     */
    private function ids(WindowPaginator $window): array
    {
        return array_map(static function (array $row): int {
            self::assertIsNumeric($row['id']);

            return (int) $row['id'];
        }, $window->items);
    }

    private function seedWindowRows(): void
    {
        $this->createWindowTable();

        foreach (self::WINDOW_SEED as $id => $row) {
            $this->windowDb()->table('window_rows')->insert(['id' => $id, ...$row]);
        }
    }
}
