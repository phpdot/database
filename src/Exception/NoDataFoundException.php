<?php

declare(strict_types=1);

/**
 * A database function's answer that what it was asked for is missing or not the asker's (SQLSTATE P0002, raised as
 * `no_data_found`): one answer for both, so a refusal never tells whether the row exists.
 *
 * @author Omar Hamdan <omar@phpdot.com>
 * @license MIT
 */

namespace PHPdot\Database\Exception;

final class NoDataFoundException extends RefusalException {}
