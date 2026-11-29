<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\NotificationQueueRepository;

/**
 * An outbox snapshot that does not need a database.
 *
 * The shape is written out in full rather than defaulted, because a null `oldestPending` or
 * `lastSent` is a fact and not an absence: "nothing queued" and "never dispatched" are two of the
 * states these commands exist to distinguish, and a default would let a fixture omit the key and
 * assert the other one by accident.
 */
final class FixedNotificationQueue implements NotificationQueueRepository
{
    /**
     * @param array{pending: int, oldestPending: string|null, failed: int, lastSent: string|null} $snapshot
     */
    public function __construct(private readonly array $snapshot)
    {
    }

    public function snapshot(): array
    {
        return $this->snapshot;
    }
}
