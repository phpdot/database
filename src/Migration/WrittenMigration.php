<?php

declare(strict_types=1);

/**
 * Where a handed-over migration is, and whether this run wrote it.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Migration;

final readonly class WrittenMigration
{
    /**
     * @param string $file The migration's path
     * @param bool $fresh Whether this run wrote it; false when one of the same name was already there
     */
    public function __construct(
        public string $file,
        public bool $fresh,
    ) {}
}
