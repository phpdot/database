<?php

declare(strict_types=1);

/**
 * A transaction chosen as the victim of a deadlock; raised once the retries are spent (SQLSTATE 40P01).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class DeadlockException extends RefusalException {}
