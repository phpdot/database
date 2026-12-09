<?php

declare(strict_types=1);

/**
 * A transaction that cannot be serialized beside another; raised once the retries are spent (SQLSTATE 40001).
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class SerializationFailureException extends RefusalException {}
