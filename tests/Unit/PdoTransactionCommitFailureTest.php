<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\PdoTransaction;
use PDOException;
use PHPUnit\Framework\TestCase;
use Tests\Support\FailingCommitPdo;

/**
 * A commit that fails must not leave the unit of work claiming to be closed.
 *
 * `commit()` used to decrement the depth before asking PDO to commit, so a commit which threw —
 * a deadlock detected at commit time, or a connection that dropped between the last statement and
 * the commit — left the counter at zero while MySQL still held the transaction. The next `run()`
 * on the same instance then got "A database transaction is already open outside the unit of work"
 * from `begin()`, at a call site with no connection to the deadlock that caused it.
 *
 * These tests use `Tests\Support\FailingCommitPdo` rather than a real server: the failure being
 * described is what PDO does when `commit()` throws, and a database asked to deadlock at exactly
 * the right moment is not reproducible in CI.
 */
final class PdoTransactionCommitFailureTest extends TestCase
{
    public function testAFailedCommitUnwindsTheScopeAndRaisesTheOriginalError(): void
    {
        $pdo = new FailingCommitPdo();
        $transaction = new PdoTransaction($pdo);

        try {
            $transaction->run(static fn (): string => 'work');
            self::fail('A failed commit must reach the caller: it was told the work was not durable.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('Deadlock found', $exception->getMessage());
        }

        self::assertSame(0, $transaction->depth(), 'The scope must be closed even though the commit failed.');
        self::assertTrue($pdo->rolledBack, 'The transaction must be rolled back, not left open.');
    }

    /**
     * The instance is reusable afterwards.
     *
     * This is the property that was actually broken: one deadlock poisoned the unit of work for
     * the rest of the request, so every later write in that request failed for a reason that had
     * already passed.
     */
    public function testTheUnitOfWorkIsUsableAfterAFailedCommit(): void
    {
        $pdo = new FailingCommitPdo();
        $transaction = new PdoTransaction($pdo);

        try {
            $transaction->run(static fn (): string => 'first');
            self::fail('The first commit was set up to fail.');
        } catch (PDOException) {
            // Expected.
        }

        $pdo->failCommit = false;

        self::assertSame('second', $transaction->run(static fn (): string => 'second'));
        self::assertSame(0, $transaction->depth());
    }

    /**
     * A failed rollback must not hide the commit failure.
     *
     * When the connection is gone, both the commit and the rollback fail. The caller needs the
     * first one: it names what actually happened, where the second only says the connection was
     * already unusable.
     */
    public function testASecondaryRollbackFailureDoesNotReplaceTheCommitError(): void
    {
        $pdo = new FailingCommitPdo();
        $pdo->failRollback = true;
        $transaction = new PdoTransaction($pdo);

        try {
            $transaction->run(static fn (): string => 'work');
            self::fail('A failed commit must reach the caller.');
        } catch (PDOException $exception) {
            self::assertStringContainsString('Deadlock found', $exception->getMessage());
        }

        self::assertSame(0, $transaction->depth());
    }

    public function testANestedScopeReleasesItsSavepointWithoutTouchingTheOuterTransaction(): void
    {
        $pdo = new FailingCommitPdo();
        $pdo->failCommit = false;
        $transaction = new PdoTransaction($pdo);

        $result = $transaction->run(function () use ($transaction): string {
            $inner = $transaction->run(static fn (): string => 'inner');

            return $inner . '+outer';
        });

        self::assertSame('inner+outer', $result);
        self::assertSame(
            ['SAVEPOINT sp_1', 'RELEASE SAVEPOINT sp_1'],
            $pdo->statements,
            'A nested scope must use a savepoint, and release the one it created.',
        );
        self::assertSame(0, $transaction->depth());
    }
}
