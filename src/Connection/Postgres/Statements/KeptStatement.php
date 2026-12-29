<?php

declare(strict_types=1);

/**
 * One statement a connection keeps: prepared on the server the first time it runs, run by its name from then on.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Connection\Postgres\Statements;

use Doctrine\DBAL\Driver\Exception;
use Doctrine\DBAL\Driver\Result;
use Doctrine\DBAL\Driver\Statement;
use Doctrine\DBAL\ParameterType;
use WeakReference;

final class KeptStatement
{
    /**
     * Whether it ran before: the server holds it, and may refuse it for what changed since.
     */
    public private(set) bool $hasRun = false;

    /**
     * What it answered last, as long as somebody holds it.
     *
     * @var WeakReference<Result>|null
     */
    private WeakReference|null $answered = null;

    /**
     * @param Statement $statement The driver's own, which prepares on the server
     * @param list<int|string> $params What it takes, by position or name
     */
    public function __construct(
        private readonly Statement $statement,
        private readonly array $params,
    ) {}

    /**
     * Whether it can be run now with these values: not while its last answer may still be read, since running it again
     * takes that answer away; and not with other parameters than it was made with, since a value not given would be
     * the one somebody gave before.
     *
     * @param array<int|string, mixed> $values
     */
    public function isFree(array $values): bool
    {
        return $this->answered?->get() === null && array_keys($values) === $this->params;
    }

    /**
     * @param array<int|string, array{mixed, ParameterType}> $values
     *
     * @throws Exception What the server refuses
     */
    public function run(array $values): Result
    {
        foreach ($values as $param => [$value, $type]) {
            $this->statement->bindValue($param, $value, $type);
        }

        $answer = $this->statement->execute();
        $this->hasRun = true;
        $this->answered = WeakReference::create($answer);

        return $answer;
    }
}
