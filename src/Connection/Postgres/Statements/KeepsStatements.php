<?php

declare(strict_types=1);

/**
 * Has every PostgreSQL connection it opens keep the statements it prepared and run the same one again
 * ({@see KeptStatements}), so the server reads and plans a question once and not each time it is asked.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Connection\Postgres\Statements;

use Doctrine\DBAL\Driver;
use Doctrine\DBAL\Driver\Connection;
use Doctrine\DBAL\Driver\Middleware;
use Doctrine\DBAL\Driver\Middleware\AbstractDriverMiddleware;
use PDO;
use SensitiveParameter;

final readonly class KeepsStatements implements Middleware
{
    /**
     * @param int $limit How many statements one connection keeps at most
     */
    public function __construct(
        private int $limit,
    ) {}

    public function wrap(Driver $driver): Driver
    {
        return new class ($driver, $this->limit) extends AbstractDriverMiddleware {
            public function __construct(Driver $driver, private readonly int $limit)
            {
                parent::__construct($driver);
            }

            public function connect(
                #[SensitiveParameter]
                array $params,
            ): Connection {
                $connection = parent::connect($params);
                $native = $connection->getNativeConnection();

                return $native instanceof PDO ? new KeepingConnection($connection, new KeptStatements($connection, $native, $this->limit)) : $connection;
            }
        };
    }
}
