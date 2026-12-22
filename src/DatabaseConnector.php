<?php

declare(strict_types=1);

/**
 * Database Connector
 *
 * Adapts `phpdot/database`'s `DatabaseConnection` to `phpdot/pool`'s connector contract.
 *
 * Lets any pool (e.g., `phpdot/pool`) hold and manage `DatabaseConnection` instances:
 * `connect()` builds a fresh `DatabaseConnection` and ensures it's connected; `isAlive()`
 * issues a `SELECT 1` ping; `reset()` cleans a returned connection for its next borrower;
 * `close()` shuts the underlying DBAL connection down.
 *
 * The connector itself depends only on `PHPdot\Contracts\Pool\ConnectorInterface`
 * — it does not require `phpdot/pool` at runtime, so `phpdot/database` stays
 * usable in non-pooled contexts (FPM, CLI) without pulling pooling code along.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database;

use PHPdot\Contracts\Logs\TracerInterface;
use PHPdot\Contracts\Pool\ConnectorInterface;
use PHPdot\Database\Connection\ConnectionConfig;

final class DatabaseConnector implements ConnectorInterface
{
    /**
     * Wire the connector to a resolved config and the tracer its connections log to.
     *
     * @param ConnectionConfig $config The resolved connection configuration to pool
     * @param TracerInterface|null $tracer Where each connection logs; null logs nothing
     */
    public function __construct(
        private readonly ConnectionConfig $config,
        private readonly null|TracerInterface $tracer = null,
    ) {}

    /**
     * Build a fresh `DatabaseConnection`, ensuring it is connected before handing back.
     */
    public function connect(): object
    {
        $connection = new DatabaseConnection($this->config, $this->tracer);
        $connection->ensureConnected();

        return $connection;
    }

    /**
     * Ping the connection with `SELECT 1`. Returns `false` on any error.
     *
     * Only a check: cleaning a returned connection is reset()'s job, which the
     * pool runs on every release whatever its validation settings.
     */
    public function isAlive(object $connection): bool
    {
        if (!$connection instanceof DatabaseConnection) {
            return false;
        }

        try {
            return $connection->ping();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Scrub what the last borrower left: a transaction still open, the
     * session's settings, sticky read/write routing and the query log (see
     * `DatabaseConnection::reset()`). Returns `false`, never throws, when the
     * connection is lost or the cleaning failed.
     */
    public function reset(object $connection): bool
    {
        if (!$connection instanceof DatabaseConnection) {
            return false;
        }

        try {
            return $connection->reset();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Close the connection. Never throws.
     */
    public function close(object $connection): void
    {
        if (!$connection instanceof DatabaseConnection) {
            return;
        }

        try {
            $connection->close();
        } catch (\Throwable) {
        }
    }
}
