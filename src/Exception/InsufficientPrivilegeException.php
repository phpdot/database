<?php

declare(strict_types=1);

/**
 * A statement the role may not run, or a row its security policy refuses (SQLSTATE 42501).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class InsufficientPrivilegeException extends RefusalException {}
