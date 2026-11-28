<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\RetentionSweepFactory;
use App\Domain\RetentionSweepSet;
use RuntimeException;

/**
 * A factory that cannot build a set, which is what a misconfigured schedule or an unreachable
 * repository looks like from the command's side.
 */
final class ThrowingRetentionSweepFactory implements RetentionSweepFactory
{
    public function sweep(?int $days): RetentionSweepSet
    {
        throw new RuntimeException('the retention schedule could not be read');
    }
}
