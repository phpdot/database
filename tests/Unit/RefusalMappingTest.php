<?php

declare(strict_types=1);

/**
 * A failure is typed by the SQLSTATE its cause carries, wherever in the chain it sits.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Unit;

use Doctrine\DBAL\Driver\PDO\Exception as DbalPdoException;
use PDOException;
use PHPdot\Database\Exception\DeadlockException;
use PHPdot\Database\Exception\InsufficientPrivilegeException;
use PHPdot\Database\Exception\QueryException;
use PHPdot\Database\Exception\RefusalException;
use PHPdot\Database\Exception\SerializationFailureException;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class RefusalMappingTest extends TestCase
{
    #[Test]
    public function aDeadlockAndASerializationFailureAreTypedByTheirState(): void
    {
        self::assertInstanceOf(DeadlockException::class, self::failed('40P01', 'ERROR:  deadlock detected'));
        self::assertInstanceOf(SerializationFailureException::class, self::failed('40001', 'ERROR:  could not serialize access due to concurrent update'));
    }

    #[Test]
    public function aRowSecurityPolicyIsNamedAsTheConstraint(): void
    {
        $refusal = self::failed('42501', 'ERROR:  new row violates row-level security policy "notes_owner" for table "notes"');

        self::assertInstanceOf(InsufficientPrivilegeException::class, $refusal);
        self::assertSame(['notes_owner', 'notes'], [$refusal->getConstraint(), $refusal->getTable()]);
    }

    #[Test]
    public function aStateNobodyMapsOrACauseWithoutOneStaysAPlainQueryException(): void
    {
        self::assertSame(QueryException::class, self::failed('42P01', 'ERROR:  relation "nope" does not exist')::class);
        self::assertSame(QueryException::class, QueryException::executionFailed('SELECT 1', [], 'gone', new RuntimeException('gone'))::class);
        self::assertSame(QueryException::class, QueryException::executionFailed('SELECT 1', [], 'gone')::class);
    }

    #[Test]
    public function theCauseIsKeptSoRetriesStillSeeIt(): void
    {
        $refusal = self::failed('40P01', 'ERROR:  deadlock detected');

        self::assertInstanceOf(RefusalException::class, $refusal);
        self::assertInstanceOf(DbalPdoException::class, $refusal->getPrevious());
        self::assertSame('40P01', $refusal->getSqlState());
    }

    private static function failed(string $sqlState, string $message): QueryException
    {
        $pdo = new PDOException($message);
        $pdo->errorInfo = [$sqlState, 7, $message];

        return QueryException::executionFailed('UPDATE notes SET title = ?', ['a'], $message, DbalPdoException::new($pdo));
    }
}
