<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * Builds the set of classes a sweep applies to.
 *
 * It is a factory rather than seven constructor arguments on the command because *which* classes
 * run is a decision made from the schedule at invocation time, not a fixed wiring: with the
 * schedule inactive, five of the seven do not exist for that run at all.
 *
 * `$days` is the operator's `--days` override and applies to the booking class only, which is what
 * the console did before this interface existed. The other classes take their period from the
 * schedule, because an override on a legal period is a decision, not a convenience.
 */
interface RetentionSweepFactory
{
    public function sweep(?int $days): RetentionSweepSet;
}
