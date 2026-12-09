<?php

declare(strict_types=1);

/**
 * A lock asked for without waiting that another transaction holds (SQLSTATE 55P03).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class LockNotAvailableException extends RefusalException {}
