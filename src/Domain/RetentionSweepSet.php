<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * The classes one `retention:purge` run sweeps, with the ones the schedule does not cover left null.
 *
 * The nullability is not laziness: when `RETENTION_SCHEDULE_ACTIVE` is off, the notification,
 * dispatch-run, upload, security and consent classes have no legal period, so they are not swept at
 * all — the run is exactly what it was before those classes existed. Passing a service here that
 * the schedule did not authorise would delete records on a period nobody has approved.
 *
 * Referrals are not optional: they follow the same window as bookings, and a run that redacted
 * bookings while leaving referral text in place would be a half-applied retention decision.
 */
final class RetentionSweepSet
{
    public function __construct(
        public readonly RetentionSweep $bookings,
        public readonly RetentionSweep $referrals,
        public readonly ?RetentionSweep $notifications = null,
        public readonly ?RetentionSweep $dispatchRuns = null,
        public readonly ?RetentionSweep $uploads = null,
        public readonly ?RetentionSweep $security = null,
        public readonly ?RetentionSweep $consents = null,
    ) {
    }
}
