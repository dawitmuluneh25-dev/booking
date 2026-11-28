<?php

declare(strict_types=1);

namespace Tests\Support;

use PDO;

/**
 * Gives a test's database handle back without leaving a transaction behind.
 *
 * A PHPUnit test object is dropped when the method returns, and a `PDO` with it — but only if
 * nothing else still references it, and only once the destructor actually runs. Until then the
 * connection is alive, and if it is inside a transaction it holds a **metadata lock** on every
 * table it has touched. The next test that needs `TRUNCATE`, `ALTER` or `DROP` on one of those
 * tables then waits for a lock the server will not release for up to `lock_wait_timeout` —
 * one year by default. That is the shape of the failure that stopped the suite at test 1,037:
 * not a slow test, a blocked one, with nothing in the output to say so.
 *
 * `Connection` now bounds that wait to 30 seconds, so the failure is at least loud. This trait is
 * the other half: a test that opens a transaction rolls it back before its handle goes out of
 * scope, and says so when it had to, because a leaked transaction is a defect in the test rather
 * than a nuisance to be cleared silently.
 */
trait ReleasesDatabase
{
    /**
     * Rolls back a transaction left open by the test.
     *
     * @param PDO|null $pdo the handle about to be released; null is a no-op so a skipped test can call it
     *
     * @return bool true when a transaction had to be rolled back — the caller asserts on this
     */
    private function rollBackBeforeRelease(?PDO $pdo): bool
    {
        if ($pdo === null || !$pdo->inTransaction()) {
            return false;
        }

        $pdo->rollBack();

        return true;
    }
}
