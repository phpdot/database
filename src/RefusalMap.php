<?php

declare(strict_types=1);

/**
 * Turns what the database refused into a module's own error and the field it is about. Each module lists its
 * constraints by name, so the field is decided by the constraint's name and never by reading a message.
 *
 * A unique, foreign key or check violation is looked up by its constraint in the list for its kind; an insufficient
 * privilege (row security refused) and a function's no_data_found each have one error and no field. Anything the
 * map does not name is thrown again, as a failure nobody expected.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database;

use PHPdot\Database\Exception\CheckViolationException;
use PHPdot\Database\Exception\ForeignKeyViolationException;
use PHPdot\Database\Exception\InsufficientPrivilegeException;
use PHPdot\Database\Exception\NoDataFoundException;
use PHPdot\Database\Exception\RefusalException;
use PHPdot\Database\Exception\UniqueViolationException;

/**
 * @template-covariant T
 */
final readonly class RefusalMap
{
    /**
     * @param T $forbidden The error for an insufficient privilege (42501)
     * @param T $notFound The error for a function's no_data_found (P0002)
     * @param array<string, array{T, string}> $unique Each unique index or constraint, to its error and field (23505)
     * @param array<string, array{T, string}> $foreignKey Each foreign key, to its error and field (23503)
     * @param array<string, array{T, string}> $check Each check constraint, to its error and field (23514)
     */
    public function __construct(
        private mixed $forbidden,
        private mixed $notFound,
        private array $unique = [],
        private array $foreignKey = [],
        private array $check = [],
    ) {}

    /**
     * The constraints the map names, by kind, so a check can prove each one exists with that kind.
     *
     * @return array{unique: list<string>, foreignKey: list<string>, check: list<string>}
     */
    public function constraints(): array
    {
        return [
            'unique' => array_keys($this->unique),
            'foreignKey' => array_keys($this->foreignKey),
            'check' => array_keys($this->check),
        ];
    }

    /**
     * The error and field for a refusal, the field null when the refusal is about no field.
     *
     * @param RefusalException $refusal What the database refused
     *
     * @throws RefusalException The refusal itself, when the map does not name it
     *
     * @return array{T, string|null}
     */
    public function read(RefusalException $refusal): array
    {
        if ($refusal instanceof InsufficientPrivilegeException) {
            return [$this->forbidden, null];
        }

        if ($refusal instanceof NoDataFoundException) {
            return [$this->notFound, null];
        }

        $named = match (true) {
            $refusal instanceof UniqueViolationException => $this->unique,
            $refusal instanceof ForeignKeyViolationException => $this->foreignKey,
            $refusal instanceof CheckViolationException => $this->check,
            default => [],
        };

        $constraint = $refusal->getConstraint();

        if ($constraint === null || !isset($named[$constraint])) {
            throw $refusal;
        }

        return $named[$constraint];
    }
}
