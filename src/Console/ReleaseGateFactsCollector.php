<?php

declare(strict_types=1);

namespace App\Console;

use App\Bootstrap\Config;
use App\Domain\ReleaseGateFacts;
use App\Domain\RestoreDrillRepository;
use PDO;
use PDOException;
use PDOStatement;
use Throwable;

/**
 * The facts behind `release:gates`, gathered in one place.
 *
 * This lived in `bin/console.php` as a 310-line free function, which made the one property it must have —
 * "an unreachable database produces a report, not a crash" — impossible to assert without a dead host. It
 * is HI-01's fix and HI-03's complaint: the fix was right and its evidence was a terminal transcript.
 *
 * The connection is passed as a closure rather than as a connection, and that is the whole design. Opening
 * it in the caller would move the failure outside the `try` that exists to survive it, so a host with a
 * stopped MySQL would get the 255-with-a-stack-trace this class was written to replace.
 *
 * Row-counting gates report "not observed" rather than zero when a table is missing or unreachable, because
 * "0 of 5 routes verified" is a claim about the routes and the truth is that nobody read them.
 */
final class ReleaseGateFactsCollector
{
    /** @var \Closure(): PDO */
    private readonly \Closure $connect;

    /** @var \Closure(): RestoreDrillRepository */
    private readonly \Closure $drills;

    /**
     * @param \Closure(): PDO                     $connect Opens the connection, inside `collect()`'s try.
     * @param string                              $root    The application root, for the files facts read.
     * @param \Closure(): RestoreDrillRepository   $drills  The drill archive, opened where it is used.
     */
    public function __construct(
        \Closure $connect,
        private readonly string $root,
        \Closure $drills,
    ) {
        $this->connect = $connect;
        $this->drills = $drills;
    }

    public function collect(): ReleaseGateFacts
    {
        $databaseUnavailable = null;

        try {
            $pdo = ($this->connect)();
        } catch (PDOException $failure) {
            $pdo = null;
            $databaseUnavailable = \App\Support\DatabaseFailure::summarise($failure);
        }

        $config = new Config($this->root);

    // "Approved and published", not "in force". D-01's evidence is an approver, an approval date and a
    // publication — the effective date determines when a reader can see the page, which is a separate
    // question and, for this release, a date in December. Counting `effective_on <= CURDATE()` here
    // made a correctly approved set read as unmet until the new year.
    // A table that does not exist yet is not something to die on mid-deployment. It is a fact about the
    // environment, and `ReleaseGates` turns it into a refusal that names the table rather than into a
    // count of zero, which would be indistinguishable from a gate that was actually assessed and failed.
        $schemaGaps = [];
        $query = static function (
            string $table,
            string $sql,
        ) use (
            $pdo,
            &$schemaGaps,
            &$databaseUnavailable
): PDOStatement|false {
            if ($pdo === null) {
                // No connection was ever opened. Every table this collector asks about is unread, and the
                // sentence for that is the connection one rather than a different table name per gate.
                $schemaGaps[] = $table;

                return false;
            }

            try {
                return $pdo->query($sql);
            } catch (PDOException $failure) {
                // A connection that was open and then was not. Same class of fact as never having one, and
                // the same report: the rows were not read, and the reason is the driver's first line.
                $databaseUnavailable ??= \App\Support\DatabaseFailure::summarise($failure);
                $schemaGaps[] = $table;

                return false;
            } catch (Throwable) {
                $schemaGaps[] = $table;

                return false;
            }
        };

        $policy = ['total' => 0, 'published' => 0];
        $statement = $query(
            'published_content',
            "SELECT content_key,
                MAX(
                    status = 'published'
                    AND effective_on IS NOT NULL
                    AND approver IS NOT NULL
                    AND approved_on IS NOT NULL
                ) AS is_live
           FROM published_content
          WHERE content_key LIKE 'policy.%'
          GROUP BY content_key"
        );

        if ($statement !== false) {
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $policy['total']++;

                $live = $row['is_live'] ?? 0;

                if (is_numeric($live) && (int) $live === 1) {
                    $policy['published']++;
                }
            }
        }

        $intussusception = $query(
            'published_content',
            "SELECT COUNT(*) FROM published_content
          WHERE content_key = 'service.intussusception' AND status = 'published'"
        );
        $publishedCount = $intussusception === false ? 0 : $intussusception->fetchColumn();
        $intussusceptionPublished = is_numeric($publishedCount) && (int) $publishedCount > 0;

        $routes = ['total' => 0, 'verified' => 0];
        $statement = $query(
            'escalation_routes',
            "SELECT COUNT(*) AS total,
                SUM(is_active = 1 AND verified_at IS NOT NULL
                    AND contact_name <> '' AND contact_phone <> '') AS verified
           FROM escalation_routes"
        );

        if ($statement !== false) {
            $row = $statement->fetch(PDO::FETCH_ASSOC);

            if (is_array($row)) {
                $total = $row['total'] ?? 0;
                $verified = $row['verified'] ?? 0;

                $routes['total'] = is_numeric($total) ? (int) $total : 0;
                $routes['verified'] = is_numeric($verified) ? (int) $verified : 0;
            }
        }

    // "Covered" means a holder and a deputy, which is the rule the Operations screen states. A row with
    // a holder and no deputy is an appointment with no cover, and counting it as covered would make the
    // gate greener than the page a coordinator reads.
        $appointments = ['named' => 0];
        $statement = $query(
            'operational_appointments',
            "SELECT COUNT(*) AS named FROM operational_appointments
           WHERE holder_name IS NOT NULL AND deputy_name IS NOT NULL"
        );

        if ($statement !== false) {
            $named = $statement->fetchColumn();
            $appointments['named'] = is_numeric($named) ? (int) $named : 0;
        }

    // A drill older than 90 days is a memory rather than evidence: the archive it proved may since have
    // been pruned and the schema has moved on. Ninety days matches the rotation ceiling D-10 sets for
    // credentials, so the two clocks agree about what "recent" means.
        $drills = ['recorded' => null];

        try {
            $latestDrill = ($this->drills)()->latestSuccessful();

            $drills['recorded'] = $latestDrill !== null && (new \DateTimeImmutable(
                $latestDrill['verifiedAt'],
                new \DateTimeZone('UTC'),
            ))->modify('+90 days') > new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        } catch (Throwable) {
            // No `restore_drills` table on this host (0049 not applied). "Cannot tell" — not "no drills".
            $drills['recorded'] = null;
        }

        $archives = 0;
        $directory = $config->backupDirectory();

        if (is_dir($directory)) {
            foreach (scandir($directory) ?: [] as $entry) {
                if (preg_match('/\Abooking-\d{8}-\d{6}(?:-\d+)?\.sql\.gz\.enc\z/', $entry) === 1) {
                    $archives++;
                }
            }
        }

    // The counts are what the gate prints; the lists are what a staging acceptance has to name. Both
    // come from the same pass, because a record that accepted "3 of 7" without saying which three would
    // be an acceptance of arithmetic rather than of secrets.
        $credentials = ['total' => 0, 'rotated' => 0, 'issued' => 0, 'named' => 0];
        $unrotated = [];
        $uncustodied = [];
        $overdue = [];
    // Named rather than counted: a deferral does not appear in the outstanding tally, so the report has
    // to say which secret was left out of it and under what authority. A number that drops without a
    // name attached is how a gap becomes invisible.
        $deferred = [];
    // Deferrals whose own condition has come true: counted again, and named with the setting that
    // ended them. Empty on most runs, which is why the gate prints the sentence only when it is not.
        $deferralEnded = [];
        $now = new \DateTimeImmutable('now', new \DateTimeZone('UTC'));
        $registerPath = $config->root('database/operations/credential-inventory.php');

        if (is_file($registerPath)) {
            $inventory = \App\Support\CredentialInventory::fromFile($registerPath);

            foreach ($inventory->credentials() as $entry) {
                $credentials['total']++;

                // A date is what the gate asks for, and either date answers it: issuance is the first day
                // in service, which is the fact the 90-day interval is measured against. A row with
                // neither, and no deferral, is the provenance gap the gate counts.
                $since = $entry['rotated_on'] ?? $entry['issued_on'];

                if ($entry['rotated_on'] !== null) {
                    $credentials['rotated']++;
                } elseif ($entry['issued_on'] !== null) {
                    $credentials['issued']++;
                } elseif ($entry['deferred'] !== null) {
                    // A deferral is honoured only while nothing uses the secret. The register names the
                    // setting that ends it, this reads that setting, and a deferral whose condition has
                    // come true is counted as the gap it now is — on the run that sets the value, not on
                    // the review date up to three months later. `release:gates` runs before the migrate on
                    // every deploy, so this is the moment somebody sets NOTIFY_DRIVER.
                    $conditions = [];

                    foreach (array_keys($entry['deferred']['ends_when']) as $setting) {
                        $conditions[$setting] = (string) \App\Bootstrap\Env::get($setting, '');
                    }

                    if (\App\Support\CredentialInventory::deferralEnded($entry['deferred'], $conditions)) {
                        $unrotated[] = $entry['key'];
                        $deferralEnded[] = $entry['key'] . ' ('
                        . implode(', ', array_map(
                            static fn (string $k, string $v): string => $k . '=' . $v,
                            array_keys($conditions),
                            array_values($conditions),
                        )) . ')';
                    } else {
                        $deferred[] = $entry['key'] . ' (' . $entry['deferred']['decision'] . ', review by '
                        . $entry['deferred']['review_by'] . ')';
                    }
                } else {
                    $unrotated[] = $entry['key'];
                }

                if ($entry['custodian'] !== null) {
                    $credentials['named']++;
                } else {
                    $uncustodied[] = $entry['key'];
                }

                // A future date or a lapsed interval, computed here rather than in the gate so that the
                // gate stays a pure function of the facts it is handed.
                if ($since !== null) {
                    $rotated = \DateTimeImmutable::createFromFormat('!Y-m-d', $since);

                    if ($rotated === false || $rotated > $now) {
                        $overdue[] = $entry['key'];
                    } elseif (
                        $entry['interval_days'] !== null
                        && $rotated->modify('+' . $entry['interval_days'] . ' days') < $now
                    ) {
                        $overdue[] = $entry['key'];
                    }
                }
            }
        }

    // Read whether or not the target is staging: the record's own state is a fact about the checkout,
    // and a production assessment that hid it would be the report that cannot explain why staging and
    // production disagree.
        $acceptance = \App\Support\StagingCredentialAcceptance::fromFile(
            $config->root('database/operations/staging-credential-acceptance.php'),
            $now->format('Y-m-d'),
        );

    // The number of policy pages is a property of the source, not of what happens to be in this
    // database: a development schema that a test has swept should not make the gate look closer to
    // met than the release candidate is. Published pages still come from the database, because
    // publication is a database fact.
        $policySource = $config->root('database/content/policy-pages.php');

        if (is_file($policySource)) {
            /** @var mixed $policyPages */
            $policyPages = require $policySource;

            if (is_array($policyPages)) {
                $policy['total'] = max($policy['total'], count($policyPages));
            }
        }

        $recovery = $config->backupRecoveryKeyFile();

    // Read from the register, not from the environment: D-02's condition is a validation, and the flag
    // only says the periods run. A checkout with no record reports `unrecorded`, which the gate treats
    // as `partial` — the safe direction, and the one that does not require a file to exist to be honest.
        $validation = \App\Support\RetentionValidationRecord::fromFile(
            $this->path('database/operations/retention-validation.php'),
        );

        return new \App\Domain\ReleaseGateFacts(
            policyPagesTotal: $policy['total'],
            policyPagesPublished: $policy['published'],
            retentionActive: $config->retentionScheduleActive(),
            intussusceptionPublished: $intussusceptionPublished,
            escalationRoutesTotal: $routes['total'],
            escalationRoutesVerified: $routes['verified'],
            appointmentsDefined: count(\App\Domain\OperationalAppointment::cases()),
            // Observable since migration 0048: the five appointments are rows, and a row counts only when
            // both a holder and a deputy are named. That is the same rule the screen states, so the gate
            // and the page cannot disagree about what "covered" means.
            appointmentsNamed: $appointments['named'],
            backupKeyConfigured: $config->backupEncryptionKey() !== null,
            encryptedArchives: $archives,
            restoreDrillRecorded: $drills['recorded'],
            credentialsTotal: $credentials['total'],
            credentialsWithRotation: $credentials['rotated'],
            credentialsWithIssuance: $credentials['issued'],
            credentialsWithCustodian: $credentials['named'],
            recoveryKeyPresent: $recovery !== null && is_file($recovery),
            retentionValidation: $validation->state,
            retentionValidationDetail: $validation->summary(),
            credentialsUnrotated: $unrotated,
            credentialsUncustodied: $uncustodied,
            credentialsOverdue: $overdue,
            credentialsDeferred: $deferred,
            credentialsDeferralEnded: $deferralEnded,
            stagingAcceptance: $acceptance->state,
            stagingAcceptanceDetail: $acceptance->summary(),
            stagingAcceptanceCovered: $acceptance->covered,
            stagingAcceptanceCoversRecovery: $acceptance->recoveryCopyAccepted,
            schemaGaps: array_values(array_unique($schemaGaps)),
            databaseUnavailable: $databaseUnavailable,
        );
    }

    /**
     * A path under the application root.
     *
     * `Application::root()` did this before, and a collector that cannot reach the container has to do it
     * itself. Normalised on both sides so a root with a trailing slash and a relative path with a leading
     * one produce the same path rather than `//`.
     */
    private function path(string $relative): string
    {
        return rtrim($this->root, '/') . '/' . ltrim($relative, '/');
    }
}
