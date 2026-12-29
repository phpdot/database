<?php

declare(strict_types=1);

/**
 * A driver connection whose questions go through the statements it keeps. What is no question (`SET`, `RESET`, DDL,
 * several statements in one string) goes to the server as before.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Connection\Postgres\Statements;

use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware\AbstractConnectionMiddleware;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;

final class KeepingConnection extends AbstractConnectionMiddleware
{
    public function __construct(
        Connection $connection,
        private readonly KeptStatements $statements,
    ) {
        parent::__construct($connection);
    }

    public function prepare(string $sql): Statement
    {
        return $this->statements->keeps($sql) || KeptStatements::isPlannedWithItsValues($sql) ? new KeepingStatement($this->statements, $sql) : parent::prepare($sql);
    }

    public function query(string $sql): Result
    {
        return $this->statements->keeps($sql) ? $this->statements->run($sql, []) : parent::query($sql);
    }
}
