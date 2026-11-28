<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\AccountRequestAttempts;
use App\Domain\AccountRequestRepository;
use App\Domain\AuditAction;
use App\Domain\AuditEntry;
use App\Domain\AuditTrail;
use App\Domain\RetentionSweepFactory;
use App\Domain\RetentionSweepSet;
use Throwable;

/**
 * `retention:purge [--days=N] [--yes] [--limit=N]`
 *
 * The command that deletes clinical personal data. Everything about it is arranged so that the
 * destructive half cannot happen by accident:
 *
 *  - without `--yes` it prints what it *would* remove and exits 1, which is not a success code:
 *    a cron wrapper that ignores exit codes still cannot mistake a dry run for a completed sweep;
 *  - `--limit` is clamped to 1..5000 rather than trusted, so a typo cannot turn one sweep into an
 *    unbounded delete that holds locks past its slot;
 *  - the classes it sweeps come from `RetentionSweepFactory`, which returns null for the five
 *    classes the schedule has not activated — a purge cannot apply a period nobody approved;
 *  - a refusal or a failure writes nothing: every sweep service is asked only after both the
 *    confirmation and the option parsing have completed.
 *
 * The account-request expiry at the end is the one piece that is not clinical: an applicant nobody
 * answered is closed after 60 days and the public form's rate counters after one, because an
 * unattended host would otherwise grow both without limit.
 */
final class RetentionPurgeCommand implements Command
{
    private const DEFAULT_BATCH = 500;

    private const MAX_BATCH = 5000;

    /** 60 days, in seconds: unanswered is not a decision, so it is recorded as expiry. */
    private const REQUEST_EXPIRY_SECONDS = 5184000;

    public function __construct(
        private readonly RetentionSweepFactory $sweeps,
        private readonly AccountRequestRepository $requests,
        private readonly AccountRequestAttempts $attempts,
        private readonly AuditTrail $audit,
    ) {
    }

    public function execute(array $options): int
    {
        $confirmed = in_array('--yes', $options, true);
        $batch = self::DEFAULT_BATCH;
        $days = null;

        foreach ($options as $option) {
            if (str_starts_with($option, '--limit=')) {
                $batch = max(1, min((int) substr($option, 8), self::MAX_BATCH));
            }

            if (str_starts_with($option, '--days=')) {
                $days = (int) substr($option, 7);
            }
        }

        try {
            $set = $this->sweeps->sweep($days);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Retention failed: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if (!$confirmed) {
            $this->reportPlan($set);

            echo 'Nothing changed. Re-run with --yes to redact.' . PHP_EOL;

            return 1;
        }

        try {
            $results = $this->purge($set, $batch);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Retention failed: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        $this->reportResults($results);

        $this->expireAccountRequests();

        if (
            ($results['bookings']['remaining'] ?? false)
            || ($results['referrals']['remaining'] ?? false)
            || ($results['security']['remaining'] ?? false)
            || ($results['consents']['remaining'] ?? false)
        ) {
            echo 'More rows remain; run the command again.' . PHP_EOL;
        }

        return 0;
    }

    /**
     * Ask every service in the set to purge, in the order an operator reads the report.
     *
     * Written out rather than looped: each service reports different counters, and a loop over a
     * uniform contract would have to flatten them into one number nobody can act on.
     *
     * @return array<string, array<string, mixed>>
     */
    private function purge(RetentionSweepSet $set, int $batch): array
    {
        return [
            'bookings' => $set->bookings->purge('cli:retention', $batch),
            'referrals' => $set->referrals->purge('cli:retention', $batch),
            'notifications' => $set->notifications?->purge('cli:retention', $batch) ?? [],
            'dispatchRuns' => $set->dispatchRuns?->purge('cli:retention', $batch) ?? [],
            'uploads' => $set->uploads?->purge('cli:retention', $batch) ?? [],
            'security' => $set->security?->purge('cli:retention', $batch) ?? [],
            'consents' => $set->consents?->purge('cli:retention', $batch) ?? [],
        ];
    }

    private function reportPlan(RetentionSweepSet $set): void
    {
        /** @var array{eligible: int, days: int, cutoff: string} $plan */
        $plan = $set->bookings->plan();

        /** @var array{eligible: int} $referrals */
        $referrals = $set->referrals->plan();

        printf(
            "dry run: %d booking(s) and %d referral(s) would be redacted (retention %d days, cutoff %s)\n",
            $plan['eligible'],
            $referrals['eligible'],
            $plan['days'],
            $plan['cutoff'],
        );

        if ($set->notifications !== null) {
            /** @var array{eligible: int, days: int, cutoff: string} $notifications */
            $notifications = $set->notifications->plan();

            printf(
                "         %d outbox row(s) would be retired (%d days, cutoff %s)\n",
                $notifications['eligible'],
                $notifications['days'],
                $notifications['cutoff'],
            );
        }

        if ($set->dispatchRuns !== null) {
            /** @var array{eligible: int, days: int, cutoff: string} $runs */
            $runs = $set->dispatchRuns->plan();

            printf(
                "         %d dispatch run row(s) would be removed (%d days, cutoff %s)\n",
                $runs['eligible'],
                $runs['days'],
                $runs['cutoff'],
            );
        }

        if ($set->uploads !== null) {
            /** @var array{eligible: int, days: int, cutoff: string} $uploads */
            $uploads = $set->uploads->plan();

            printf(
                "         %d uploaded document(s) would be redacted and removed (%d days, cutoff %s)\n",
                $uploads['eligible'],
                $uploads['days'],
                $uploads['cutoff'],
            );
        }

        if ($set->security !== null) {
            /** @var array{by_table: array<string, int>, days: int, cutoff: string} $security */
            $security = $set->security->plan();

            foreach ($security['by_table'] as $table => $rows) {
                printf(
                    "         %d %s row(s) would be removed (%d days, cutoff %s)\n",
                    $rows,
                    str_replace('_', ' ', $table),
                    $security['days'],
                    $security['cutoff'],
                );
            }
        }

        if ($set->consents !== null) {
            /** @var array{eligible: int, days: int, cutoff: string} $consents */
            $consents = $set->consents->plan();

            printf(
                "         %d procedure consent(s) would be redacted (%d days, cutoff %s)\n",
                $consents['eligible'],
                $consents['days'],
                $consents['cutoff'],
            );
        }
    }

    /**
     * @param array<string, array<string, mixed>> $results
     */
    private function reportResults(array $results): void
    {
        /** @var array{redacted: int, batches: int, cutoff: string} $bookings */
        $bookings = $results['bookings'];

        printf(
            "redacted %d booking(s) in %d batch(es), cutoff %s\n",
            $bookings['redacted'],
            $bookings['batches'],
            $bookings['cutoff'],
        );

        /** @var array{referrals: int, documents: int} $referrals */
        $referrals = $results['referrals'];

        printf(
            "redacted %d referral(s) and removed %d document file(s)\n",
            $referrals['referrals'],
            $referrals['documents'],
        );

        if ($results['notifications'] !== []) {
            /** @var array{redacted: int, batches: int, cutoff: string} $notifications */
            $notifications = $results['notifications'];

            printf(
                "retired %d outbox row(s) in %d batch(es), cutoff %s\n",
                $notifications['redacted'],
                $notifications['batches'],
                $notifications['cutoff'],
            );
        }

        if ($results['dispatchRuns'] !== []) {
            /** @var array{removed: int, batches: int, cutoff: string} $runs */
            $runs = $results['dispatchRuns'];

            printf(
                "removed %d dispatch run row(s) in %d batch(es), cutoff %s\n",
                $runs['removed'],
                $runs['batches'],
                $runs['cutoff'],
            );
        }

        if ($results['security'] !== []) {
            /** @var array{by_table: array<string, int>, batches: int, cutoff: string} $security */
            $security = $results['security'];

            // One line per table rather than a sentence naming two: the class gained a third table
            // on 27 November 2026, and a hand-written sentence is how a counter goes missing from
            // the report that is supposed to account for it.
            foreach ($security['by_table'] as $table => $rows) {
                printf(
                    "removed %d %s row(s) (%d batch(es), cutoff %s)\n",
                    $rows,
                    str_replace('_', ' ', $table),
                    $security['batches'],
                    $security['cutoff'],
                );
            }
        }

        if ($results['consents'] !== []) {
            /** @var array{redacted: int, batches: int, cutoff: string} $consents */
            $consents = $results['consents'];

            printf(
                "redacted %d procedure consent(s) in %d batch(es), cutoff %s\n",
                $consents['redacted'],
                $consents['batches'],
                $consents['cutoff'],
            );
        }

        if ($results['uploads'] !== []) {
            /** @var array{documents: int, files: int, cutoff: string} $uploads */
            $uploads = $results['uploads'];

            printf(
                "redacted %d uploaded document(s), removed %d file(s), cutoff %s\n",
                $uploads['documents'],
                $uploads['files'],
                $uploads['cutoff'],
            );
        }
    }

    /**
     * The account-request queue is not clinical, so it does not follow the clinical window.
     *
     * Both cutoffs are computed here rather than passed in: they are hygiene periods fixed by the
     * queue's own rules, and a flag that could move them would be a flag that quietly keeps an
     * unanswered applicant's details for longer than the policy says.
     */
    private function expireAccountRequests(): void
    {
        $requestsExpired = $this->requests->expirePendingOlderThan(
            gmdate('Y-m-d H:i:s', time() - self::REQUEST_EXPIRY_SECONDS),
        );

        $attemptsRemoved = $this->attempts->purgeOlderThan(gmdate('Y-m-d H:i:s', time() - 86400));

        printf(
            "expired %d unanswered account request(s); removed %d rate-limit counter row(s)\n",
            $requestsExpired,
            $attemptsRemoved,
        );

        if ($requestsExpired > 0) {
            $this->audit->record(new AuditEntry(
                action: AuditAction::AccountRequestExpired,
                objectType: 'account_request',
                objectRef: 'batch',
                after: ['expired' => $requestsExpired, 'after_days' => 60],
            ));
        }
    }
}
