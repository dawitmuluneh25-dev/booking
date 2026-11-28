<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\RetentionSweep;

/**
 * A retention class that records what it was asked to do.
 *
 * The counts it returns are deliberately implausible (3 bookings, 7 audit rows) so an assertion
 * cannot pass by coincidence against a zero it printed for some other reason.
 */
final class RecordingRetentionSweep implements RetentionSweep
{
    /** @var list<array{actor: string, batchSize: int, maxBatches: int}> */
    public array $purges = [];

    public int $plans = 0;

    /**
     * @param array<string, mixed> $plan
     * @param array<string, mixed> $result
     */
    public function __construct(
        private readonly array $plan = ['eligible' => 2, 'days' => 30, 'cutoff' => '2026-01-01 00:00:00'],
        private readonly array $result = [
            'redacted' => 3,
            'referrals' => 2,
            'documents' => 1,
            'batches' => 1,
            'cutoff' => '2026-01-01 00:00:00',
            'remaining' => false,
        ],
    ) {
    }

    public function plan(): array
    {
        $this->plans++;

        return $this->plan;
    }

    public function purge(string $actor, int $batchSize = 500, int $maxBatches = 20): array
    {
        $this->purges[] = ['actor' => $actor, 'batchSize' => $batchSize, 'maxBatches' => $maxBatches];

        return $this->result;
    }
}
