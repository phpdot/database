<?php

declare(strict_types=1);

/**
 * A service that asks for a named connection by injection, as an application's would.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Fixtures\Injected;

use PHPdot\Container\Attribute\Inject;
use PHPdot\Database\DatabaseConnection;

final readonly class ReportsReader
{
    public function __construct(
        #[Inject('db.reports')]
        public DatabaseConnection $reports,
        public DatabaseConnection $main,
    ) {}
}
