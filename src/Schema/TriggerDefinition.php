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

    private string $newTable = '';

    private string $oldTable = '';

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
     * Give the function the rows the whole statement touched, as tables it can read by these
     * names: the new rows (insert, update) and the old ones (update, delete). For an after
     * trigger, for each statement or each row.
     *
     * @param string $newTable The name the new rows are read by; none when empty
     * @param string $oldTable The name the old rows are read by; none when empty
     *
     * @return $this
     */
    public function referencing(string $newTable = '', string $oldTable = ''): self
    {
        $this->newTable = $newTable;
        $this->oldTable = $oldTable;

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

    public function getNewTable(): string
    {
        return $this->newTable;
    }

    public function getOldTable(): string
    {
        return $this->oldTable;
    }
}
