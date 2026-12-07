<?php

declare(strict_types=1);

/**
 * A path registry for tests that maps every name under one base directory.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Tests\Support;

use PHPdot\Path\Contract\PathRegistryInterface;

final readonly class FixedPaths implements PathRegistryInterface
{
    public function __construct(
        private string $base,
    ) {}

    public function base(): string
    {
        return $this->base;
    }

    public function config(): string
    {
        return $this->get('config');
    }

    public function vendor(): string
    {
        return $this->get('vendor');
    }

    public function public(): string
    {
        return $this->get('public');
    }

    public function protected(): string
    {
        return $this->get('protected');
    }

    public function get(string $name): string
    {
        return "{$this->base}/{$name}";
    }

    public function has(string $name): bool
    {
        return true;
    }
}
