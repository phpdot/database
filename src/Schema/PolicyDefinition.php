<?php

declare(strict_types=1);

/**
 * A row-security policy on a table: for which statements, for which roles, which rows may be
 * seen (using) and which rows may be written (withCheck).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Schema;

final class PolicyDefinition
{
    private string $verb = 'ALL';

    /**
     * @var list<string>
     */
    private array $roles = [];

    private string $using = '';

    private string $check = '';

    public function __construct(private readonly string $name) {}

    /**
     * The statements the policy is for: select, insert, update, delete, or all.
     *
     * @param string $verb The statement kind
     *
     * @return $this
     */
    public function for(string $verb): self
    {
        $this->verb = strtoupper($verb);

        return $this;
    }

    /**
     * The roles the policy applies to; every role when none is named.
     *
     * @param string ...$roles The role names
     *
     * @return $this
     */
    public function to(string ...$roles): self
    {
        $this->roles = array_values($roles);

        return $this;
    }

    /**
     * Which existing rows the statement may see. SQL, written as it is.
     *
     * @param string $expression The condition
     *
     * @return $this
     */
    public function using(string $expression): self
    {
        $this->using = $expression;

        return $this;
    }

    /**
     * Which new rows the statement may write. SQL, written as it is.
     *
     * @param string $expression The condition
     *
     * @return $this
     */
    public function withCheck(string $expression): self
    {
        $this->check = $expression;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getVerb(): string
    {
        return $this->verb;
    }

    /**
     * @return list<string>
     */
    public function getRoles(): array
    {
        return $this->roles;
    }

    public function getUsing(): string
    {
        return $this->using;
    }

    public function getCheck(): string
    {
        return $this->check;
    }
}
