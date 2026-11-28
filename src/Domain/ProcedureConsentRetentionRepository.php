<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * The storage half of the `clinical_and_procedure` retention class (D-02: 1,825 days).
 *
 * The class was `declared_only` until 27 November 2026, and the reason it stayed that way is worth
 * keeping: the obvious table, `procedures`, is a catalogue — a code, a label, a clinical code, a
 * category and a duration — and has no patient in it, so a sweep against it would have deleted the
 * name of a procedure that every historical appointment still references. `procedure_milestones`
 * belongs to an appointment and follows the appointment's 2,557 days, which is longer than this class.
 *
 * That leaves `procedure_consents`: a participant name, a discussion record, the questions asked, a
 * capacity note. It is the only table in the schema that is both procedure-specific and about a person,
 * and it is what this repository redacts.
 *
 * Redaction, not deletion. A consent row is evidence that consent was obtained — the attestation
 * reference, the outcome, the version of the patient information, who recorded it and when. Removing
 * the row would remove the ability to answer "was this procedure consented to?" years later, which is
 * the question the row exists for. So the identifying and free-text fields are overwritten and
 * `redacted_at` is stamped, exactly as `referrals` and `referral_documents` are treated.
 */
interface ProcedureConsentRetentionRepository
{
    /** Consents past the cutoff that have not been redacted yet. */
    public function eligibleCount(string $cutoffUtc): int;

    /** Redacts up to `$limit` eligible consents, oldest `consented_at` first. */
    public function redactBefore(string $cutoffUtc, int $limit): int;

    public function recordRun(string $cutoffDate, int $redacted, string $actor): void;
}
