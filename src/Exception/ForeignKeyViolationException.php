<?php

declare(strict_types=1);

/**
 * A row that points at nothing, or a row something still points at (SQLSTATE 23503).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class ForeignKeyViolationException extends RefusalException {}
