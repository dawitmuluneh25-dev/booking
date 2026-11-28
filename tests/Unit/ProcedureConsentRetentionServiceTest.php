<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\ProcedureConsentRetentionService;
use App\Domain\RetentionPolicy;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryProcedureConsentRetentionRepository;

/**
 * The sweep that closed the last declared-only class.
 *
 * Three properties matter here, and they are the same three every other class sweep is pinned on: a plan
 * changes nothing, a sweep with nothing eligible writes no run row, and a sweep that hits its batch
 * ceiling says so rather than running until the table is empty inside one transaction.
 *
 * The fourth is particular to this class: it redacts rather than deletes, so the run record is the only
 * account of how much was overwritten. A missing run row would leave a consent reading `[redacted]` with
 * nothing anywhere saying when or by what authority it happened.
 */
final class ProcedureConsentRetentionServiceTest extends TestCase
{
    /** 1,825: the `clinical_and_procedure` period, spelled out as the other sweep tests do. */
    private function service(
        InMemoryProcedureConsentRetentionRepository $repository,
        int $days = 1825,
    ): ProcedureConsentRetentionService {
        return new ProcedureConsentRetentionService($repository, new RetentionPolicy($days));
    }

    public function testPlanCountsEligibleConsentsAndChangesNothing(): void
    {
        $repository = new InMemoryProcedureConsentRetentionRepository();
        $repository->seed(9);

        $plan = $this->service($repository)->plan();

        self::assertSame(9, $plan['eligible']);
        self::assertSame(1825, $plan['days']);
        self::assertSame([], $repository->runs());
        self::assertSame(9, $repository->eligibleCount('2026-01-01 00:00:00'));
    }

    public function testNothingEligibleWritesNoRunRow(): void
    {
        // A run row claiming zero is indistinguishable from a sweep that never looked, and one row a
        // month saying "nothing happened" is how the run table becomes unreadable.
        $repository = new InMemoryProcedureConsentRetentionRepository();

        $result = $this->service($repository)->purge('cli:retention');

        self::assertSame(0, $result['redacted']);
        self::assertSame(0, $result['batches']);
        self::assertFalse($result['remaining']);
        self::assertSame([], $repository->runs());
    }

    public function testASweepRecordsHowManyConsentsItRedacted(): void
    {
        $repository = new InMemoryProcedureConsentRetentionRepository();
        $repository->seed(7);

        $result = $this->service($repository)->purge('cli:retention', 500, 20);

        self::assertSame(7, $result['redacted']);
        self::assertCount(1, $repository->runs());
        self::assertSame(7, $repository->runs()[0]['redacted']);
        self::assertSame('cli:retention', $repository->runs()[0]['actor']);
    }

    public function testBatchingStopsAtTheCeilingAndSaysMoreIsWaiting(): void
    {
        // Thirty consents, batches of ten, two batches allowed: the sweep stops and says so rather than
        // holding one long transaction over a clinical table.
        $repository = new InMemoryProcedureConsentRetentionRepository();
        $repository->seed(30);

        $result = $this->service($repository)->purge('cli:retention', 10, 2);

        self::assertSame(20, $result['redacted']);
        self::assertSame(2, $result['batches']);
        self::assertTrue($result['remaining']);
        self::assertSame(10, $repository->eligibleCount('2026-01-01 00:00:00'));
    }

    public function testASweepThatDrainsTheBacklogDoesNotClaimMoreIsWaiting(): void
    {
        $repository = new InMemoryProcedureConsentRetentionRepository();
        $repository->seed(6);

        $result = $this->service($repository)->purge('cli:retention', 10, 2);

        self::assertSame(6, $result['redacted']);
        self::assertFalse($result['remaining']);
    }

    public function testABlankActorStillGetsAName(): void
    {
        // An unattributed redaction of a consent record is worse than none; the fallback exists so a
        // caller cannot produce one by passing an empty string.
        $repository = new InMemoryProcedureConsentRetentionRepository();
        $repository->seed(1);

        $this->service($repository)->purge('   ');

        self::assertSame('retention:cli', $repository->runs()[0]['actor']);
    }
}
