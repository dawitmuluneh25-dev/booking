<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Applies the `clinical_and_procedure` class of the retention schedule (D-02: 1,825 days).
 *
 * This is the sixth class sweep and the last one that was `declared_only`. It is a separate service
 * rather than a branch in the referral sweep because its trigger is not "the parent record is
 * finished" but "the consent is old": a consent is redacted while the appointment it supports is still
 * inside its own 2,557-day period. That is the same shape as the document class — the shorter class
 * period is applied to the part, while the longer one keeps the whole.
 *
 * The consequence is worth stating where the code is: after 1,825 days a procedure record can be read
 * with consent detail that says `[redacted]`. The attestation reference, the outcome and the dates
 * survive, so the question "was this consented to, and on what information" is still answerable; the
 * question "what was said" is not. That was decided on 27 November 2026 and is recorded in
 * `docs/operations/retention-validation.md` §9, not left to be discovered from the data.
 *
 * Batched, and reports `remaining`, so a backlog drains over several runs.
 */
final class ProcedureConsentRetentionService implements RetentionSweep
{
    public function __construct(
        private readonly ProcedureConsentRetentionRepository $repository,
        private readonly RetentionPolicy $policy,
    ) {
    }

    /** @return array{eligible: int, cutoff: string, days: int} */
    public function plan(): array
    {
        $cutoff = $this->policy->cutoff();

        return [
            'eligible' => $this->repository->eligibleCount($cutoff->format('Y-m-d H:i:s')),
            'cutoff' => $cutoff->format('Y-m-d H:i:s'),
            'days' => $this->policy->days,
        ];
    }

    /** @return array{redacted: int, batches: int, cutoff: string, remaining: bool} */
    public function purge(string $actor, int $batchSize = 500, int $maxBatches = 20): array
    {
        $actor = trim($actor);

        if ($actor === '') {
            $actor = 'retention:cli';
        }

        $cutoff = $this->policy->cutoff();
        $cutoffUtc = $cutoff->format('Y-m-d H:i:s');

        $batchSize = max(1, $batchSize);
        $maxBatches = max(1, $maxBatches);

        $total = 0;
        $batches = 0;
        $remaining = false;

        while ($batches < $maxBatches) {
            $redacted = $this->repository->redactBefore($cutoffUtc, $batchSize);

            if ($redacted === 0) {
                $remaining = false;
                break;
            }

            $total += $redacted;
            $batches++;

            if ($redacted < $batchSize) {
                $remaining = false;
                break;
            }

            $remaining = $batches >= $maxBatches;
        }

        if ($total > 0) {
            $this->repository->recordRun($cutoff->format('Y-m-d'), $total, $actor);
        }

        return [
            'redacted' => $total,
            'batches' => $batches,
            'cutoff' => $cutoffUtc,
            'remaining' => $remaining,
        ];
    }
}
