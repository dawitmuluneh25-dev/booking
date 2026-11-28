<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\RetentionPurgeCommand;
use App\Domain\RetentionSweepSet;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRetentionSweepFactory;
use Tests\Support\InMemoryAccountRequestAttempts;
use Tests\Support\InMemoryAccountRequestRepository;
use Tests\Support\RecordingAuditTrail;
use Tests\Support\RecordingRetentionSweep;
use Tests\Support\ThrowingRetentionSweepFactory;

/**
 * The command that deletes clinical personal data; the dry run is the safety property.
 *
 * The assertion that matters here is not "it printed a warning" but "**no service was asked to
 * purge**". A guard that printed the dry-run text and then purged anyway would satisfy a test that
 * only read the output, and that is exactly the defect this pins.
 */
final class RetentionPurgeCommandTest extends TestCase
{
    private RecordingAuditTrail $audit;

    protected function setUp(): void
    {
        $this->audit = new RecordingAuditTrail();
    }

    public function testWithoutConfirmationNothingIsPurgedAndTheExitCodeIsNotSuccess(): void
    {
        [$set, $sweeps] = $this->fullSet();
        $factory = new FixedRetentionSweepFactory($set);

        [$code, $output] = $this->invoke($factory, []);

        self::assertSame(1, $code, 'A dry run must not report success: cron cannot be told otherwise.');
        self::assertStringContainsString('dry run', $output);
        self::assertStringContainsString('Nothing changed', $output);

        foreach ($sweeps as $name => $sweep) {
            self::assertSame([], $sweep->purges, "{$name} must not be purged on a dry run.");
            self::assertSame(1, $sweep->plans, "{$name} should have been asked what it would remove.");
        }

        self::assertSame([], $this->audit->entries(), 'A dry run records nothing.');
    }

    public function testWithConfirmationEveryClassInTheSetIsPurgedOnce(): void
    {
        [$set, $sweeps] = $this->fullSet();
        $factory = new FixedRetentionSweepFactory($set);

        [$code] = $this->invoke($factory, ['--yes']);

        self::assertSame(0, $code);

        foreach ($sweeps as $name => $sweep) {
            self::assertCount(1, $sweep->purges, "{$name} should have been swept exactly once.");
            self::assertSame('cli:retention', $sweep->purges[0]['actor']);
            self::assertSame(500, $sweep->purges[0]['batchSize']);
        }
    }

    public function testTheBatchSizeIsClampedRatherThanTrusted(): void
    {
        // A fresh fixture per case rather than clearing `purges` between them: an emptied list is
        // indistinguishable, to a reader, from a sweep that never ran, and the reset is the kind of
        // shared state that hides an ordering bug once a third case is added.
        [$upperSet, $upper] = $this->fullSet();
        $this->invoke(new FixedRetentionSweepFactory($upperSet), ['--yes', '--limit=999999']);
        self::assertSame(5000, $upper['bookings']->purges[0]['batchSize'], 'The upper bound holds.');

        [$lowerSet, $lower] = $this->fullSet();
        $this->invoke(new FixedRetentionSweepFactory($lowerSet), ['--yes', '--limit=0']);
        self::assertSame(1, $lower['bookings']->purges[0]['batchSize'], 'The lower bound holds.');
    }

    public function testTheDaysOverrideReachesTheFactoryAsGiven(): void
    {
        [$set] = $this->fullSet();
        $factory = new FixedRetentionSweepFactory($set);

        $this->invoke($factory, ['--yes', '--days=2557']);

        self::assertSame(2557, $factory->days, 'An operator override must not be silently ignored.');
    }

    public function testAnInactiveScheduleSweepsOnlyWhatItCovers(): void
    {
        $bookings = new RecordingRetentionSweep();
        $referrals = new RecordingRetentionSweep();

        $factory = new FixedRetentionSweepFactory(new RetentionSweepSet(
            bookings: $bookings,
            referrals: $referrals,
        ));

        [$code, $output] = $this->invoke($factory, ['--yes']);

        self::assertSame(0, $code, 'The schedule being off is not a failure; it is the old behaviour.');
        self::assertCount(1, $bookings->purges);
        self::assertCount(1, $referrals->purges);
        self::assertStringNotContainsString('outbox', $output, 'A class with no period is not reported.');
    }

    public function testASweepThatCannotBuildItsServicesExitsNonZero(): void
    {
        $command = new RetentionPurgeCommand(
            new ThrowingRetentionSweepFactory(),
            new InMemoryAccountRequestRepository(),
            new InMemoryAccountRequestAttempts(),
            $this->audit,
        );

        // The message goes to STDERR, which this harness cannot capture; the exit code is the
        // part a cron wrapper sees, and the audit trail is the part an investigator reads.
        [$code] = $this->runCommand($command, ['--yes']);

        self::assertSame(1, $code, 'A sweep that could not start must not look like one that finished.');
        self::assertSame([], $this->audit->entries(), 'A failed run records no expiry it did not perform.');
    }

    /**
     * @return array{0: RetentionSweepSet, 1: array<string, RecordingRetentionSweep>}
     */
    private function fullSet(): array
    {
        $sweeps = [
            'bookings' => new RecordingRetentionSweep(
                ['eligible' => 10, 'days' => 2557, 'cutoff' => '2019-10-01 00:00:00'],
                ['redacted' => 10, 'batches' => 2, 'cutoff' => '2019-10-01 00:00:00', 'remaining' => false],
            ),
            'referrals' => new RecordingRetentionSweep(
                ['eligible' => 4],
                ['referrals' => 4, 'documents' => 2, 'remaining' => false],
            ),
            'notifications' => new RecordingRetentionSweep(
                ['eligible' => 6, 'days' => 30, 'cutoff' => '2026-10-29 00:00:00'],
                ['redacted' => 6, 'batches' => 1, 'cutoff' => '2026-10-29 00:00:00'],
            ),
            'dispatchRuns' => new RecordingRetentionSweep(
                ['eligible' => 5, 'days' => 90, 'cutoff' => '2026-08-30 00:00:00'],
                ['removed' => 5, 'batches' => 1, 'cutoff' => '2026-08-30 00:00:00'],
            ),
            'uploads' => new RecordingRetentionSweep(
                ['eligible' => 3, 'days' => 2557, 'cutoff' => '2019-10-01 00:00:00'],
                ['documents' => 3, 'files' => 3, 'cutoff' => '2019-10-01 00:00:00'],
            ),
            'security' => new RecordingRetentionSweep(
                ['by_table' => ['audit_entries' => 7], 'days' => 365, 'cutoff' => '2025-11-28 00:00:00'],
                ['by_table' => ['audit_entries' => 7], 'batches' => 1, 'cutoff' => '2025-11-28 00:00:00'],
            ),
            'consents' => new RecordingRetentionSweep(
                ['eligible' => 2, 'days' => 1825, 'cutoff' => '2021-11-29 00:00:00'],
                ['redacted' => 2, 'batches' => 1, 'cutoff' => '2021-11-29 00:00:00'],
            ),
        ];

        return [
            new RetentionSweepSet(
                bookings: $sweeps['bookings'],
                referrals: $sweeps['referrals'],
                notifications: $sweeps['notifications'],
                dispatchRuns: $sweeps['dispatchRuns'],
                uploads: $sweeps['uploads'],
                security: $sweeps['security'],
                consents: $sweeps['consents'],
            ),
            $sweeps,
        ];
    }

    /**
     * @param list<string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function invoke(FixedRetentionSweepFactory $factory, array $options): array
    {
        $command = new RetentionPurgeCommand(
            $factory,
            new InMemoryAccountRequestRepository(),
            new InMemoryAccountRequestAttempts(),
            $this->audit,
        );

        return $this->runCommand($command, $options);
    }

    /**
     * @param list<string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function runCommand(RetentionPurgeCommand $command, array $options): array
    {
        ob_start();

        try {
            $code = $command->execute($options);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$code, $output];
    }
}
