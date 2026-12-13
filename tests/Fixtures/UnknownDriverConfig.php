<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Fixtures;

use PHPdot\Database\Connection\ConnectionConfig;
use PHPdot\Database\Connection\ConnectionOptions;

/**
 * A connection for a driver the package has no grammar for.
 */
final readonly class UnknownDriverConfig implements ConnectionConfig
{
    public function driver(): string
    {
        return 'oracle';
    }

    public function database(): string
    {
        return 'orcl';
    }

    public function dbalParams(): array
    {
        return ['driver' => 'pdo_sqlite', 'memory' => true];
    }

    public function readReplicaParams(): null|array
    {
        return null;
    }

    public function options(): ConnectionOptions
    {
        return new ConnectionOptions();
    }
}
