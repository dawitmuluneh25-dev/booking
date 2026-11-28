<?php

declare(strict_types=1);

namespace App\Database;

use PDO;

/**
 * Supplies the shared connection to `HealthController`.
 *
 * The probe is public and must answer even when the database is down, so it takes a factory and
 * catches what it raises instead of failing to construct. The connection itself stays lazy: a
 * liveness check that opens one at construction would report the process healthy and the database
 * broken in the same breath.
 */
interface ConnectionFactory
{
    public function pdo(): PDO;
}
