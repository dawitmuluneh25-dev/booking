<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\ProcedureConsentRetentionRepository;

/**
 * A consent sweep that counts down a seeded backlog instead of writing to a database.
 *
 * The subtraction on each call matters: a repository that returned the same count every time would let
 * a batching bug pass as a long sweep, which is the only failure mode this service has.
 */
final class InMemoryProcedureConsentRetentionRepository implements ProcedureConsentRetentionRepository
{
    private int $remaining = 0;

    /** @var list<array{cutoff_date: string, redacted: int, actor: string}> */
    private array $runs = [];

    public function seed(int $consents): void
    {
        $this->remaining = max(0, $consents);
    }

    public function eligibleCount(string $cutoffUtc): int
    {
        return $this->remaining;
    }

    public function redactBefore(string $cutoffUtc, int $limit): int
    {
        $take = min($this->remaining, max(1, $limit));
        $this->remaining -= $take;

        return $take;
    }

    public function recordRun(string $cutoffDate, int $redacted, string $actor): void
    {
        $this->runs[] = [
            'cutoff_date' => $cutoffDate,
            'redacted' => $redacted,
            'actor' => $actor,
        ];
    }

    /** @return list<array{cutoff_date: string, redacted: int, actor: string}> */
    public function runs(): array
    {
        return $this->runs;
    }
}
