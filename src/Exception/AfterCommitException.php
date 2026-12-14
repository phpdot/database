<?php

declare(strict_types=1);

/**
 * Work run after a commit threw. What the transaction wrote is kept: the commit is done and is never undone for
 * what came after it. The first failure is the previous exception; the rest of the work still ran.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

use Throwable;

final class AfterCommitException extends DatabaseException
{
    public static function failed(Throwable $first, int $failures): self
    {
        return new self("Work run after the commit failed ({$failures} of it); the commit is kept.", 0, $first);
    }
}
