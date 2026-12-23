<?php

declare(strict_types=1);

namespace SoleClaim;

/**
 * Marks every exception that originates in this library. Its messages say how to fix the problem, but their text can change.
 *
 * Database errors are not wrapped: you receive the original \PDOException or Laravel's QueryException.
 */
interface SoleClaimException extends \Throwable {}
