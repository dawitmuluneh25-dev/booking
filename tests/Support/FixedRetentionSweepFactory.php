<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\RetentionSweepFactory;
use App\Domain\RetentionSweepSet;

/**
 * Hands back a set the test built, and remembers what it was asked for.
 *
 * `$days` is recorded because the interesting defect is not "the factory was not called" but "the
 * factory was called with the operator's override where the schedule should have decided" — the
 * shape of a bug that would apply one class's period to another's records.
 */
final class FixedRetentionSweepFactory implements RetentionSweepFactory
{
    public ?int $days = null;

    public int $calls = 0;

    public function __construct(private readonly RetentionSweepSet $set)
    {
    }

    public function sweep(?int $days): RetentionSweepSet
    {
        $this->calls++;
        $this->days = $days;

        return $this->set;
    }
}
