<?php

declare(strict_types=1);

/**
 * A row that repeats a value a unique index holds (SQLSTATE 23505).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class UniqueViolationException extends RefusalException {}
