<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;
use PDOException;

/**
 * A PDO that answers bookkeeping questions without a server and fails on demand.
 *
 * The parent constructor is deliberately not called: the point of the double is that no
 * connection exists, so nothing can reach MySQL and make a test of commit failure depend on a
 * running database. That is also why it lives under `tests/Support` beside the other doubles
 * rather than inside the test that uses it.
 */
final class FailingCommitPdo extends PDO
{
    public bool $failCommit = true;

    public bool $failRollback = false;

    public bool $rolledBack = false;

    /** @var list<string> */
    public array $statements = [];

    private bool $open = false;

    public function __construct()
    {
    }

    public function beginTransaction(): bool
    {
        $this->open = true;

        return true;
    }

    public function commit(): bool
    {
        if ($this->failCommit) {
            throw new PDOException(
                'SQLSTATE[40001]: Serialization failure: 1213 Deadlock found when trying to get lock'
            );
        }

        $this->open = false;

        return true;
    }

    public function rollBack(): bool
    {
        if ($this->failRollback) {
            throw new PDOException('SQLSTATE[08S01]: Communication link failure');
        }

        $this->open = false;
        $this->rolledBack = true;

        return true;
    }

    public function inTransaction(): bool
    {
        return $this->open;
    }

    /**
     * Narrowed from `int|false`: this double always succeeds, so the `false` arm is dead and
     * PHPStan is right that carrying it would be a lie about what the class does.
     */
    public function exec(string $statement): int
    {
        $this->statements[] = $statement;

        return 0;
    }
}
