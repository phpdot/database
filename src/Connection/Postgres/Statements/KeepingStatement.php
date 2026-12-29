<?php

declare(strict_types=1);

/**
 * One asking of a kept statement: its values are its own, so two that were made of the same SQL and not yet run never
 * see each other's.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Connection\Postgres\Statements;

use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;

final class KeepingStatement implements Statement
{
    /**
     * @var array<int|string, array{mixed, ParameterType}>
     */
    private array $values = [];

    public function __construct(
        private readonly KeptStatements $statements,
        private readonly string $sql,
    ) {}

    public function bindValue(int|string $param, mixed $value, ParameterType $type): void
    {
        $this->values[$param] = [$value, $type];
    }

    public function execute(): Result
    {
        return $this->statements->run($this->sql, $this->values);
    }
}
