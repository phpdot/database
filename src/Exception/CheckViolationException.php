<?php

declare(strict_types=1);

/**
 * A row a CHECK constraint refuses (SQLSTATE 23514).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class CheckViolationException extends RefusalException {}
