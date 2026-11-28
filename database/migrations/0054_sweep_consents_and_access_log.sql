-- D-02: `clinical_and_procedure` is 1,825 days and `security_and_audit` is 2,557. Two gaps closed here.
--
-- 1. `clinical_and_procedure` had a period and nothing that applied it. The catalogue (`procedures`) is
--    reference data with no patient in it, and `procedure_milestones` belongs to an appointment, which the
--    schedule already keeps for 2,557 days. What is left, and unambiguously a procedure record, is
--    `procedure_consents`: a participant name, what was discussed, what was asked, and a capacity note.
--
--    `redacted_at` follows `referrals` and `referral_documents`: the row stays, the personal and free-text
--    fields are overwritten, and the attestation reference, the outcome and the dates remain readable. A
--    deleted row would take with it the fact that consent was obtained at all, which is the one thing an
--    audit years later needs to establish.
--
--    The index matches the sweep's predicate (`redacted_at IS NULL AND consented_at < cutoff`) rather than
--    being a generic second one on `consented_at`, so the plan for the sweep cannot drift into a full scan
--    once the table is large enough for that to matter.
--
-- 2. `document_access_events` (0016) recorded who opened which document and belonged to no class at all.
--    It joins `security_and_audit` — it is an audit trail, so it shares that clock, and it outlives the
--    document it describes, which is what an access log is for. Removing it with the document would
--    destroy the record of who had read a record just as that record was deleted.
--
-- Both counters are added in one statement, in the order the classes are swept, so a reader of a run row
-- can tell a consent redaction from an access-log deletion without looking up a second table.

ALTER TABLE retention_runs
    ADD COLUMN document_access_events_removed INT UNSIGNED NOT NULL DEFAULT 0 AFTER login_attempts_removed,
    ADD COLUMN procedure_consents_redacted INT UNSIGNED NOT NULL DEFAULT 0 AFTER document_access_events_removed;

ALTER TABLE procedure_consents
    ADD COLUMN redacted_at DATETIME NULL AFTER created_at;

ALTER TABLE procedure_consents
    ADD KEY ix_procedure_consents_redaction (redacted_at, consented_at);
