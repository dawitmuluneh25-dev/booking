<?php

declare(strict_types=1);

namespace App\Database;

use PDO;
use RuntimeException;

/**
 * PDO factory with predictable session state.
 *
 * Every connection is pinned to UTC and strict mode so timestamps and
 * truncation behaviour do not depend on the server default.
 */
final class Connection
{
    /**
     * @param array{
     *     host: string,
     *     port: int,
     *     database: string,
     *     username: string,
     *     password: string,
     *     charset: string
     * } $config
     */
    public static function create(array $config, bool $administrative = false): PDO
    {
        if ($config['username'] === '') {
            throw new RuntimeException('Database credentials are not configured.');
        }

        if ($config['database'] === '' && !$administrative) {
            throw new RuntimeException('DB_NAME is not configured.');
        }

        $dsn = sprintf(
            'mysql:host=%s;port=%d;%scharset=%s',
            $config['host'],
            $config['port'],
            $config['database'] === '' ? '' : 'dbname=' . $config['database'] . ';',
            $config['charset'],
        );

        if ($administrative) {
            // Administrative connection: used only to create or drop a scratch
            // schema for a restore drill, never to serve a request. It still gets the bounded
            // lock waits, because `CREATE DATABASE` and `DROP DATABASE` are exactly the statements
            // that wait on a metadata lock held by a leaked session.
            return self::applySessionState(new PDO($dsn, $config['username'], $config['password'], [
                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                PDO::ATTR_EMULATE_PREPARES => false,
                PDO::ATTR_TIMEOUT => 5,
            ]), false);
        }

        $pdo = new PDO($dsn, $config['username'], $config['password'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STRINGIFY_FETCHES => false,
            PDO::ATTR_TIMEOUT => 5,
        ]);

        return self::applySessionState($pdo, true);
    }

    private static function applySessionState(PDO $pdo, bool $timezoneAndMode): PDO
    {
        if ($timezoneAndMode) {
            $pdo->exec("SET time_zone = '+00:00'");
            $pdo->exec("SET SESSION sql_mode = 'STRICT_ALL_TABLES,NO_ENGINE_SUBSTITUTION'");
        }

        // Both waits are bounded, because MySQL's defaults are not. `lock_wait_timeout` defaults to
        // 31,536,000 seconds — one year — so a single connection that opens a transaction and never
        // closes it blocks every `TRUNCATE`, `ALTER` and `DROP` on those tables for as long as the
        // process lives. That is not a hypothetical: it is what made the test suite stop at test
        // 1,037 for thirty-seven minutes, with the blocked statement sitting in `checking permissions`
        // waiting for a metadata lock the server would not have released until next November.
        //
        // A metadata lock held for thirty seconds means something is already wrong — a request
        // wedged, a migration waiting on traffic. Failing then is a debuggable error; waiting a year
        // is an outage with no log line. The row-lock bound is tightened for the same reason: fifteen
        // seconds is far longer than any statement in this application holds one, so reaching it
        // means a deadlock pattern rather than contention.
        $pdo->exec('SET SESSION lock_wait_timeout = 30');
        $pdo->exec('SET SESSION innodb_lock_wait_timeout = 15');

        return $pdo;
    }
}
