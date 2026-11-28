<?php

declare(strict_types=1);

namespace App\Database;

use App\Domain\Transaction;
use PDO;
use RuntimeException;
use Throwable;

/**
 * PDO unit of work with savepoint-based nesting.
 *
 * One instance is shared by every repository and command in a request, which is
 * what makes nesting work: the depth counter belongs to the unit of work, not to
 * whoever happens to call it. A second instance over the same PDO would try to
 * open a second transaction and MySQL would refuse it — the same failure the
 * referral integration test hit before this existed.
 *
 * Savepoint names are derived from the depth, never from input.
 */
final class PdoTransaction implements Transaction
{
    private int $depth = 0;


    public function __construct(private readonly PDO $pdo)
    {
    }

    public function run(callable $work): mixed
    {
        $this->begin();

        try {
            $result = $work();
        } catch (Throwable $exception) {
            $this->rollback();

            throw $exception;
        }

        $this->commit();

        return $result;
    }

    public function depth(): int
    {
        return $this->depth;
    }

    private function begin(): void
    {
        if ($this->depth === 0) {
            if ($this->pdo->inTransaction()) {
                // Somebody opened a transaction without going through this object.
                throw new RuntimeException(
                    'A database transaction is already open outside the unit of work.'
                );
            }

            $this->pdo->beginTransaction();
        } else {
            // Nested scope: MySQL has no nested transactions, so mark a point we
            // can return to if this scope fails on its own.
            $this->pdo->exec('SAVEPOINT ' . $this->savepoint($this->depth));
        }

        $this->depth++;
    }

    /**
     * Closes this scope, and the transaction with it when it is the outermost one.
     *
     * The depth is left where it is until the statement has actually succeeded. Decrementing
     * first meant that a `commit()` which threw — a deadlock found at commit time is the real
     * case, and so is a dropped connection — left the counter at zero while MySQL still held the
     * transaction open. The next `run()` on the same instance then believed it was starting a new
     * transaction, `begin()` refused because one was still open, and the failure surfaced as
     * "already open outside the unit of work" at a call site with nothing to do with the deadlock.
     *
     * A failed commit is unwound rather than retried. MySQL has already rolled the transaction
     * back itself in the deadlock case, and in the connection case there is nothing left to
     * commit; either way the caller is told, because work it believed was durable is not.
     */
    private function commit(): void
    {
        if ($this->depth > 1) {
            $this->pdo->exec('RELEASE SAVEPOINT ' . $this->savepoint($this->depth - 1));
            $this->depth--;

            return;
        }

        try {
            $this->pdo->commit();
        } catch (Throwable $exception) {
            try {
                $this->rollback();
            } catch (Throwable) {
                // Best effort. The transaction is already lost, and the exception worth following
                // is the one the commit raised: a secondary failure here would replace the
                // deadlock that caused it with a symptom.
            }

            // Whatever the rollback managed, this scope is over. Leaving the depth at one would
            // make every later call on this instance fail for a reason that has already passed.
            $this->depth = 0;

            throw $exception;
        }

        $this->depth = 0;
    }

    private function rollback(): void
    {
        $this->depth--;

        if ($this->depth > 0) {
            $this->pdo->exec('ROLLBACK TO SAVEPOINT ' . $this->savepoint($this->depth));
            $this->pdo->exec('RELEASE SAVEPOINT ' . $this->savepoint($this->depth));

            return;
        }

        if ($this->pdo->inTransaction()) {
            $this->pdo->rollBack();
        }
    }

    private function savepoint(int $depth): string
    {
        return 'sp_' . $depth;
    }
}
