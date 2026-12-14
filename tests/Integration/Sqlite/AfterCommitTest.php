<?php

declare(strict_types=1);

/**
 * Work asked to run after a commit runs once what was written is kept, never when it is undone.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Integration\Sqlite;

use PHPdot\Database\DatabaseConnection;
use PHPdot\Database\Exception\AfterCommitException;
use PHPdot\Database\Exception\ConnectionException;
use PHPUnit\Framework\Attributes\Test;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;

final class AfterCommitTest extends SqliteTestCase
{
    /**
     * @var list<string>
     */
    private array $ran = [];

    #[Test]
    public function itRunsAfterTheCommitAndSeesWhatWasKept(): void
    {
        $this->db->transaction(function (DatabaseConnection $db): void {
            $db->table('users')->insert(['name' => 'Ada', 'email' => 'ada@example.com']);
            $db->afterCommit(function () use ($db): void {
                $this->ran[] = 'told:' . $db->table('users')->count() . ':level ' . $db->transactionLevel();
            });
            $this->ran[] = 'still inside';
        });

        self::assertSame(['still inside', 'told:1:level 0'], $this->ran);
    }

    #[Test]
    public function itNeverRunsWhenTheTransactionRollsBack(): void
    {
        try {
            $this->db->transaction(function (DatabaseConnection $db): void {
                $db->afterCommit(function (): void {
                    $this->ran[] = 'told';
                });

                throw new RuntimeException('undone');
            });
        } catch (RuntimeException) {
        }

        $this->db->transaction(static fn(): null => null);

        self::assertSame([], $this->ran, 'dropped with its transaction, not run by the next commit');
    }

    #[Test]
    public function aSavepointHandsItsWorkToTheOuterCommitOrDropsItWhenItRollsBack(): void
    {
        $this->db->transaction(function (DatabaseConnection $db): void {
            $db->transaction(function (DatabaseConnection $inner): void {
                $inner->afterCommit(function (): void {
                    $this->ran[] = 'kept savepoint';
                });
            });

            try {
                $db->transaction(function (DatabaseConnection $inner): void {
                    $inner->afterCommit(function (): void {
                        $this->ran[] = 'undone savepoint';
                    });

                    throw new RuntimeException('undone');
                });
            } catch (RuntimeException) {
            }

            self::assertSame([], $this->ran, 'nothing runs before the outermost commit');
        });

        self::assertSame(['kept savepoint'], $this->ran);
    }

    #[Test]
    public function outsideATransactionItRunsAtOnce(): void
    {
        $this->db->afterCommit(function (): void {
            $this->ran[] = 'at once';
        });

        self::assertSame(['at once'], $this->ran);
    }

    #[Test]
    public function oneThatThrowsLetsTheRestRunAndKeepsTheCommit(): void
    {
        try {
            $this->db->transaction(function (DatabaseConnection $db): void {
                $db->table('users')->insert(['name' => 'Ada', 'email' => 'ada@example.com']);
                $db->afterCommit(static function (): void {
                    throw new RuntimeException('the broker is down');
                });
                $db->afterCommit(function (): void {
                    $this->ran[] = 'second';
                });
            });
            self::fail('the failure is told');
        } catch (AfterCommitException $failure) {
            self::assertSame('the broker is down', $failure->getPrevious()?->getMessage());
        }

        self::assertSame(['second'], $this->ran);
        self::assertSame(1, $this->db->table('users')->count());
        self::assertSame(0, $this->db->transactionLevel());
    }

    #[Test]
    public function aConnectionHandedBackDropsWhatWaited(): void
    {
        $this->db->beginTransaction();
        $this->db->afterCommit(function (): void {
            $this->ran[] = 'told';
        });
        $this->db->reset();

        $this->db->transaction(static fn(): null => null);

        self::assertSame([], $this->ran);
    }

    #[Test]
    public function anAfterCommitFailureFromInsideTheCallbackStillRollsThisTransactionBack(): void
    {
        try {
            $this->db->transaction(function (DatabaseConnection $db): void {
                $db->table('users')->insert(['name' => 'Ada', 'email' => 'ada@example.com']);
                $db->afterCommit(function (): void {
                    $this->ran[] = 'told';
                });

                throw AfterCommitException::failed(new RuntimeException('another connection\'s work'), 1);
            });
        } catch (AfterCommitException) {
        }

        self::assertSame(0, $this->db->transactionLevel(), 'never left open');
        self::assertSame(0, $this->db->table('users')->count());
        self::assertSame([], $this->ran);
    }

    #[Test]
    public function aLostConnectionRefusesWorkAndDropsWhatWaited(): void
    {
        $this->db->beginTransaction();
        $this->db->afterCommit(function (): void {
            $this->ran[] = 'told';
        });
        new ReflectionMethod($this->db, 'markLost')->invoke($this->db);

        try {
            $this->db->afterCommit(function (): void {
                $this->ran[] = 'asked after the loss';
            });
            self::fail('work asked on a lost connection is refused, never run at once');
        } catch (ConnectionException) {
        }

        self::assertSame([], $this->ran);
        self::assertSame([], new ReflectionProperty($this->db, 'afterCommit')->getValue($this->db));
    }
}
