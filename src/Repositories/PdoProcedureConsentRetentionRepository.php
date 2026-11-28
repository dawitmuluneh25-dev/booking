<?php

declare(strict_types=1);

namespace App\Repositories;

use App\Domain\ProcedureConsentRetentionRepository;
use PDO;
use PDOStatement;
use RuntimeException;
use Throwable;

/**
 * Redacts procedure consents past their retention period.
 *
 * `eligibleCount` and `redactBefore` share one predicate — `redacted_at IS NULL AND consented_at <
 * :cutoff` — so a plan cannot report 40 rows and a purge redact 12 of them. Migration 0054 carries an
 * index on exactly that pair.
 *
 * The cutoff column is `consented_at`, not `created_at`. They differ only for a consent transcribed
 * later, and when they do, the clinical date is the record's own date: consent taken in March and typed
 * in April is a March record, and the alternative would let a slow transcription buy an extra month of
 * retention forever.
 *
 * Fields overwritten: the participant's name, the discussion record, the questions recorded, the
 * capacity note and any withdrawal reason. Fields kept: the attestation reference, the outcome, the
 * information version and language, the interpreter involvement, the authority and capacity flags, the
 * recording and responsible practitioners, `consented_at` and `withdrawn_at`. The row has to keep
 * answering "was this consented to, by whom, on what information" after the person is no longer
 * identifiable in it.
 *
 * `target_site` is kept. It is clinical content rather than personal data, and a body site with no name
 * attached identifies nobody — whereas removing it would leave a consent row that cannot say what it
 * concerned.
 */
final class PdoProcedureConsentRetentionRepository implements ProcedureConsentRetentionRepository
{
    private const PLACEHOLDER = '[redacted]';

    public function __construct(private readonly PDO $pdo)
    {
    }

    public function eligibleCount(string $cutoffUtc): int
    {
        $statement = $this->prepare(
            'SELECT COUNT(*) FROM procedure_consents
              WHERE redacted_at IS NULL
                AND consented_at < :cutoff'
        );
        $statement->execute(['cutoff' => $cutoffUtc]);

        return (int) $statement->fetchColumn();
    }

    public function redactBefore(string $cutoffUtc, int $limit): int
    {
        $limit = max(1, $limit);

        $this->pdo->beginTransaction();

        try {
            $select = $this->prepare(
                'SELECT id FROM procedure_consents
                  WHERE redacted_at IS NULL
                    AND consented_at < :cutoff
                  ORDER BY consented_at
                  LIMIT :limit
                  FOR UPDATE'
            );
            $select->bindValue('cutoff', $cutoffUtc);
            $select->bindValue('limit', $limit, PDO::PARAM_INT);
            $select->execute();

            $ids = [];

            foreach ($select->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (!is_array($row)) {
                    continue;
                }

                $id = $row['id'] ?? null;

                if (is_int($id) || is_string($id)) {
                    $ids[] = (int) $id;
                }
            }

            if ($ids === []) {
                $this->pdo->commit();

                return 0;
            }

            // Positional throughout: PDO cannot mix named and positional parameters in one statement,
            // and the id list is variable in length.
            $placeholders = array_fill(0, count($ids), '?');

            $statement = $this->prepare(
                'UPDATE procedure_consents
                    SET participant_name = ?,
                        discussion_record = ?,
                        questions_recorded = NULL,
                        capacity_note = NULL,
                        withdrawal_reason = NULL,
                        redacted_at = UTC_TIMESTAMP()
                  WHERE id IN (' . implode(', ', $placeholders) . ')'
            );

            $statement->bindValue(1, self::PLACEHOLDER);
            $statement->bindValue(2, self::PLACEHOLDER);

            $position = 3;

            foreach ($ids as $id) {
                $statement->bindValue($position, $id, PDO::PARAM_INT);
                $position++;
            }

            $statement->execute();
            $redacted = $statement->rowCount();

            $this->pdo->commit();

            return $redacted;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function recordRun(string $cutoffDate, int $redacted, string $actor): void
    {
        // The other counters are stated as zero so a consent sweep is not indistinguishable from a
        // booking sweep that touched nothing.
        $statement = $this->prepare(
            'INSERT INTO retention_runs
                (cutoff_date, bookings_redacted, referrals_redacted, documents_redacted,
                 notifications_redacted, dispatch_runs_removed, uploaded_documents_redacted,
                 audit_events_removed, login_attempts_removed, document_access_events_removed,
                 procedure_consents_redacted, actor, ran_at)
             VALUES
                (:cutoff_date, 0, 0, 0, 0, 0, 0, 0, 0, 0, :redacted, :actor, :ran_at)'
        );
        $statement->execute([
            'cutoff_date' => $cutoffDate,
            'redacted' => $redacted,
            'actor' => $actor,
            'ran_at' => gmdate('Y-m-d H:i:s'),
        ]);
    }

    private function prepare(string $sql): PDOStatement
    {
        $statement = $this->pdo->prepare($sql);

        if ($statement === false) {
            throw new RuntimeException('The driver refused to prepare a retention statement.');
        }

        return $statement;
    }
}
