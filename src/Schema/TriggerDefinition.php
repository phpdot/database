<?php

declare(strict_types=1);

/**
 * A trigger on a table: when it fires, for which statements, and the function it runs. The
 * function is made apart (SchemaBuilder::createFunction) so many tables can share one.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Schema;

final class TriggerDefinition
{
    private string $timing = '';

    /**
     * @var list<string>
     */
    private array $events = [];

    private bool $eachRow = true;

    private string $condition = '';

    private string $function = '';

    public function __construct(private readonly string $name) {}

    /**
     * Fire before the statement touches the row.
     *
     * @param string ...$events insert, update, delete
     *
     * @return $this
     */
    public function before(string ...$events): self
    {
        $this->timing = 'BEFORE';
        $this->events = array_values($events);

        return $this;
    }

    /**
     * Fire after the statement touched the row.
     *
     * @param string ...$events insert, update, delete
     *
     * @return $this
     */
    public function after(string ...$events): self
    {
        $this->timing = 'AFTER';
        $this->events = array_values($events);

        return $this;
    }

    /**
     * Fire once for the whole statement instead of once for each row.
     *
     * @return $this
     */
    public function forEachStatement(): self
    {
        $this->eachRow = false;

        return $this;
    }

    /**
     * Fire only for the rows the condition holds for. SQL, written as it is.
     *
     * @param string $condition The condition, without WHEN
     *
     * @return $this
     */
    public function when(string $condition): self
    {
        $this->condition = $condition;

        return $this;
    }

    /**
     * The function the trigger runs, by name ("control.touch").
     *
     * @param string $function The function name, qualified or not
     *
     * @return $this
     */
    public function execute(string $function): self
    {
        $this->function = $function;

        return $this;
    }

    public function getName(): string
    {
        return $this->name;
    }

    public function getTiming(): string
    {
        return $this->timing;
    }

    /**
     * @return list<string>
     */
    public function getEvents(): array
    {
        return $this->events;
    }

    public function isForEachRow(): bool
    {
        return $this->eachRow;
    }

    public function getCondition(): string
    {
        return $this->condition;
    }

    public function getFunction(): string
    {
        return $this->function;
    }
}
