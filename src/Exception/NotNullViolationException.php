<?php

declare(strict_types=1);

/**
 * A null in a column that takes none (SQLSTATE 23502).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class NotNullViolationException extends RefusalException {}
