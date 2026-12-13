<?php

declare(strict_types=1);

namespace PHPdot\Database\Tests\Fixtures;

use PHPdot\Contracts\Logs\WriterInterface;

/**
 * Keeps every record the tracer writes, for a test to read.
 */
final class RecordingWriter implements WriterInterface
{
    /**
     * @var list<array<string, mixed>>
     */
    public array $records = [];

    public function write(array $record): void
    {
        $this->records[] = $record;
    }
}
