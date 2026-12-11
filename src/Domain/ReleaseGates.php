<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * HR-ENG-DEC-R1-003 §3.2's seven release gates, assessed against what this host can see.
 *
 * The record states the gates in a table: what must be true, and who is accountable for it being true.
 * That table has lived in three places since 22 November — the decision record, §4 and §29 of the plan,
 * and the heads of the people who were in the room. This class is the table, executable: one row per
 * gate, the authority that owns it, the evidence it requires, and the state of that evidence here.
 *
 * Three states, and the middle one is why this exists:
 *
 *   - **met** — every element of the required evidence was observed. Not "believed": observed.
 *   - **partial** — some elements are observed and the rest is either an attestation the repository
 *     cannot check (a Legal validation expressed as a flag) or a record that does not exist to be
 *     checked (a restore drill, a named rota). A gate in this state is not a pass, and the report says
 *     exactly which element is missing rather than shading the whole row.
 *   - **open** — the required evidence is absent.
 *
 * **What this class deliberately does not do:** decide anything. It cannot approve a policy, validate a
 * retention period, sign a pathway, appoint a person, or attest that a drill ran. It reports, and names
 * the authority in the row, so the next step is a conversation with a person rather than a hunt through
 * documents. §3.3 is the reason for the restraint — "no item in this record authorizes production
 * release by itself" — and a command that could turn its own rows green would be the mechanism that
 * decision forbids.
 */
final class ReleaseGates
{
    public const MET = 'met';

    public const PARTIAL = 'partial';

    public const OPEN = 'open';

    /** The target whose answer matters: every rotation on record, or the row is not met. */
    public const TARGET_PRODUCTION = 'production';

    /**
     * A named, narrower target.
     *
     * Staging may run on a partial credential state, but only when somebody has committed a record that
     * says which gaps they accepted, why, and until when — `database/operations/staging-credential-acceptance.php`.
     * The acceptance is a human artefact; nothing in this class can write it. That is the line §3.3 draws,
     * and it is why this is a target rather than a flag that relaxes the production answer.
     */
    public const TARGET_STAGING = 'staging';

    /**
     * §3.2, transcribed. The order is the record's order, and the strings are the record's strings:
     * a report that renames a gate is a report nobody can check against the decision.
     *
     * @var list<array{id: string, name: string, authority: string, evidence: string}>
     */
    public const GATES = [
        [
            'id' => 'policy_publication',
            'name' => 'Policy publication',
            'authority' => 'Legal / Data Protection',
            'evidence' => 'Approved policy content and dates',
        ],
        [
            'id' => 'retention_activation',
            'name' => 'Retention activation',
            'authority' => 'Legal / Data Protection',
            'evidence' => 'Validated retention periods and exceptions',
        ],
        [
            'id' => 'intussusception_activation',
            'name' => 'Intussusception service activation',
            'authority' => 'Clinical Approver / Receiving institution',
            'evidence' => 'Verified clinical and receiving-institution sign-off',
        ],
        [
            'id' => 'escalation_routes',
            'name' => 'Escalation-route activation',
            'authority' => 'Operations / Clinical',
            'evidence' => 'Real contacts, responsibility, hours, acknowledgement and fallback verified',
        ],
        [
            'id' => 'operational_coverage',
            'name' => 'Operational coverage',
            'authority' => 'Operations',
            'evidence' => 'Named individuals and documented coverage',
        ],
        [
            'id' => 'backup_readiness',
            'name' => 'Backup production readiness',
            'authority' => 'Engineering / Operations',
            'evidence' => 'Encrypted backup and successful restore test',
        ],
        [
            'id' => 'credential_readiness',
            'name' => 'Credential production readiness',
            'authority' => 'Engineering / Owner',
            'evidence' => 'Credential inventory and recovery/rotation procedure',
        ],
    ];

    public function __construct(
        private readonly ReleaseGateFacts $facts,
        private readonly string $target = self::TARGET_PRODUCTION,
    ) {
    }

    /**
     * Which question is being answered.
     *
     * Defaulting to production is deliberate. A caller that forgets to say otherwise gets the strict
     * answer, so a staging acceptance can never make a production assessment look green by omission —
     * the failure mode that turns every temporary exception into a permanent one.
     */
    public function target(): string
    {
        return $this->target;
    }

    public function isProduction(): bool
    {
        return $this->target === self::TARGET_PRODUCTION;
    }

    /**
     * @return list<array{
     *     id: string,
     *     name: string,
     *     authority: string,
     *     evidence: string,
     *     state: string,
     *     detail: string
     * }>
     */
    public function assess(): array
    {
        $assessments = [
            'policy_publication' => $this->policyPublication(),
            'retention_activation' => $this->retentionActivation(),
            'intussusception_activation' => $this->intussusceptionActivation(),
            'escalation_routes' => $this->escalationRoutes(),
            'operational_coverage' => $this->operationalCoverage(),
            'backup_readiness' => $this->backupReadiness(),
            'credential_readiness' => $this->credentialReadiness(),
        ];

        $report = [];

        $databaseDown = $this->facts->databaseUnavailable;

        foreach (self::GATES as $gate) {
            $assessment = $assessments[$gate['id']];
            $table = self::tableFor($gate['id']);

            // Four of these gates count rows. On a database that is behind the code, the table those rows
            // live in does not exist yet — and the deploy script asks for the gates *before* it migrates,
            // deliberately, so the first deploy to such an environment asks a question the environment
            // cannot answer. That used to be a PDOException with a stack trace and absolute paths in the
            // middle of a deployment; it is now a refusal that names the table and says what to do.
            //
            // The gate cannot be met here, and it also cannot be reported as a count of zero: "0 of 5
            // routes verified" is a claim about the routes, when the truth is that nobody read them.
            if ($table !== null && $databaseDown !== null) {
                // A connection that was never opened is the same class of fact as a table that is not
                // there — the rows were not read — but a different sentence and a different repair. It
                // used to be neither: the collector threw, the command died at 255 without printing a
                // single gate, and the operator learned nothing they could act on (HI-01).
                $assessment = [
                    'state' => 'open',
                    'detail' => 'Cannot be assessed: this host could not open a database connection (`'
                        . $databaseDown . '`), so the rows this gate counts were never read. Reported as open'
                        . ' rather than as zero — an empty count would be a claim about the data, and this is'
                        . ' the absence of one. Check DB_HOST, DB_PORT, DB_NAME and DB_USER in `.env`, confirm'
                        . ' the server is running, then run this command again. Nothing was changed by this'
                        . ' run.',
                ];
            } elseif ($table !== null && in_array($table, $this->facts->schemaGaps, true)) {
                $assessment = [
                    'state' => 'open',
                    'detail' => 'Cannot be assessed: this database has no `' . $table . '` table, so the'
                        . ' evidence this gate counts is not there to read. Reported as open rather than as'
                        . ' zero — an empty count would be a claim, and this is the absence of one. Apply the'
                        . ' migrations to this environment first; the deploy path asks for the gates before'
                        . ' migrating, so it cannot bootstrap a database that is behind the code.',
                ];
            }

            $report[] = $gate + [
                'state' => $assessment['state'],
                'detail' => $assessment['detail'],
            ];
        }

        return $report;
    }

    /**
     * The table a gate counts rows from, when it is one of the four that do.
     *
     * `retention_activation`, `backup_readiness` and `credential_readiness` read records and files rather
     * than tables, so they keep their ordinary answer on a database that has none — and on a host that
     * cannot reach one, which is why the sentence for an unopened connection is attached only to the
     * gates that needed the rows.
     */
    private static function tableFor(string $gateId): ?string
    {
        return match ($gateId) {
            'policy_publication', 'intussusception_activation' => 'published_content',
            'escalation_routes' => 'escalation_routes',
            'operational_coverage' => 'operational_appointments',
            default => null,
        };
    }

    /**
     * How many gates are not met — the number that has to reach zero before release, and the number the
     * command exits on.
     *
     * @param list<array{state: string}> $report
     */
    public static function blockedCount(array $report): int
    {
        $blocked = 0;

        foreach ($report as $row) {
            if ($row['state'] !== self::MET) {
                $blocked++;
            }
        }

        return $blocked;
    }

    /** @return array{state: string, detail: string} */
    private function policyPublication(): array
    {
        $facts = $this->facts;

        if ($facts->policyPagesTotal === 0) {
            return [
                'state' => self::OPEN,
                'detail' => 'No policy page is in the content source at all; nothing can be published.',
            ];
        }

        if ($facts->policyPagesPublished === $facts->policyPagesTotal) {
            return [
                'state' => self::MET,
                'detail' => $facts->policyPagesPublished . ' of ' . $facts->policyPagesTotal
                    . ' policy pages are published with an effective date.',
            ];
        }

        return [
            'state' => self::OPEN,
            'detail' => $facts->policyPagesPublished . ' of ' . $facts->policyPagesTotal
                . ' policy pages are published with an effective date. D-01 needs an approver name and an'
                . ' approval date from Legal / Data Protection; until both exist the publish gate refuses'
                . ' the row (ck_published_content_complete).',
        ];
    }

    /**
     * A flag is an attestation, not evidence. A record with a fingerprint is evidence of an attestation.
     *
     * `RETENTION_SCHEDULE_ACTIVE=true` means somebody in Legal's name decided the periods in D-02 may
     * run. Nothing in this repository can confirm that decision was taken, so a set flag alone is
     * `partial` — the activation is real, the validation behind it is asserted.
     *
     * That was the whole story until 26 November 2026, and it made the gate impossible to close: a
     * row that can only say "asserted" forever stops being read. The record at
     * `database/operations/retention-validation.php` carries the validator, the date, the scope and a
     * fingerprint of the schedule they validated, so the gate can now ask a sharper question — does the
     * schedule this build executes still match the one that was validated? If it does, the row is
     * `met`; if the table moved, the fingerprint moved with it and the row is `partial` again with the
     * change named. The approval is still a human act; only its scope is now checkable.
     *
     * @return array{state: string, detail: string}
     */
    private function retentionActivation(): array
    {
        if (!$this->facts->retentionActive) {
            return [
                'state' => self::OPEN,
                'detail' => 'RETENTION_SCHEDULE_ACTIVE is off, so D-02\'s per-class schedule does not run;'
                    . ' retention:purge still applies the single seven-year window. Activation is a Legal'
                    . ' decision, not a deployment flag.',
            ];
        }

        if ($this->facts->retentionValidation === \App\Support\RetentionValidationRecord::CURRENT) {
            return [
                'state' => self::MET,
                'detail' => ($this->facts->retentionValidationDetail ?? 'The validation record matches the'
                    . ' schedule this build executes.') . ' Every class in the schedule has a sweep:'
                    . ' clinical_and_procedure closed on 27 November 2026, when procedure_consents became'
                    . ' the table that class redacts. Coverage is reported separately by retention:plan;'
                    . ' this row is about the periods, not about the code.',
            ];
        }

        return [
            'state' => self::PARTIAL,
            'detail' => 'RETENTION_SCHEDULE_ACTIVE is on and the class sweeps run: bookings, referrals and'
                . ' documents at their class period, outbox rows retired at 365 days. '
                . ($this->facts->retentionValidationDetail ?? 'No validation record could be read.')
                . ' D-02 requires Legal / Data Protection to validate the periods, lawful basis and'
                . ' exceptions before production activation; the record at'
                . ' database/operations/retention-validation.php is where that is asserted.',
        ];
    }

    /** @return array{state: string, detail: string} */
    private function intussusceptionActivation(): array
    {
        if ($this->facts->intussusceptionPublished) {
            return [
                'state' => self::MET,
                'detail' => 'The page is published, which is only possible with an effective date, which'
                    . ' D-03 makes contingent on the recorded sign-off.',
            ];
        }

        return [
            'state' => self::OPEN,
            'detail' => 'The page is held as an unpublishable draft: no effective date, because D-03 makes'
                . ' publication contingent on the Clinical Approver and the receiving paediatric/surgical'
                . ' authority. Neither signature is recorded anywhere this repository can read.',
        ];
    }

    /** @return array{state: string, detail: string} */
    private function escalationRoutes(): array
    {
        $facts = $this->facts;

        if ($facts->escalationRoutesTotal === 0) {
            return [
                'state' => self::OPEN,
                'detail' => 'No escalation route exists. escalation:record creates one D-06 route with its'
                    . ' contact, and escalation:verify is what makes it count. Nothing here can supply a'
                    . ' contact nobody has confirmed, which is why this gate is Operations / Clinical\'s.',
            ];
        }

        if ($facts->escalationRoutesVerified === $facts->escalationRoutesTotal) {
            return [
                'state' => self::MET,
                'detail' => $facts->escalationRoutesVerified . ' of ' . $facts->escalationRoutesTotal
                    . ' routes are active, carry a contact and were verified by a named person.',
            ];
        }

        return [
            'state' => self::OPEN,
            'detail' => $facts->escalationRoutesVerified . ' of ' . $facts->escalationRoutesTotal
                . ' routes are active and verified. The rest are the D-06 placeholders: real contacts,'
                . ' responsibility, hours, acknowledgement and a fallback are Operations / Clinical\'s to'
                . ' supply, and a route that has never been called is not verified by being filled in.',
        ];
    }

    /**
     * Names are not a repository artefact.
     *
     * D-07 defines five appointments with titles and responsibilities and deliberately names nobody:
     * a person named in a commit would be an identity engineering invented, which that decision
     * forbids. So the fact is null — unobservable — and the gate cannot be closed from here however
     * complete the code is.
     *
     * @return array{state: string, detail: string}
     */
    private function operationalCoverage(): array
    {
        $facts = $this->facts;

        if ($facts->appointmentsDefined === 0) {
            return [
                'state' => self::OPEN,
                'detail' => 'No operating appointments are defined.',
            ];
        }

        if ($facts->appointmentsNamed === null) {
            return [
                'state' => self::PARTIAL,
                'detail' => $facts->appointmentsDefined . ' appointments are defined with titles and'
                    . ' responsibilities, but this database has no table holding the holders — migration'
                    . ' 0048 has not been applied here, so coverage is unobservable from this host.',
            ];
        }

        // "Covered" means a holder and a deputy, which is the rule the Operations screen states. A
        // holder with no deputy is an appointment with no cover, and counting it would make this row
        // greener than the page a coordinator reads.
        $detail = $facts->appointmentsNamed . ' of ' . $facts->appointmentsDefined
            . ' appointments have both a holder and a deputy.';

        return [
            'state' => $facts->appointmentsNamed >= $facts->appointmentsDefined ? self::MET : self::OPEN,
            'detail' => $detail,
        ];
    }

    /** @return array{state: string, detail: string} */
    private function backupReadiness(): array
    {
        $facts = $this->facts;

        if (!$facts->backupKeyConfigured) {
            return [
                'state' => self::OPEN,
                'detail' => 'BACKUP_ENCRYPTION_KEY is not set, so archives are plain gzipped SQL. D-09'
                    . ' makes the hourly job fail closed once it is set; until then it is not met.',
            ];
        }

        if ($facts->encryptedArchives === 0) {
            return [
                'state' => self::OPEN,
                'detail' => 'The key is set but no encrypted archive exists on this host yet.',
            ];
        }

        if ($facts->restoreDrillRecorded === true) {
            return [
                'state' => self::MET,
                'detail' => $facts->encryptedArchives . ' encrypted archive(s) on disk, key configured,'
                    . ' and a successful restore drill is on record.',
            ];
        }

        return [
            'state' => self::PARTIAL,
            'detail' => $facts->encryptedArchives . ' encrypted archive(s) on disk and the key is'
                . ' configured, but no successful restore drill within the last 90 days is recorded.'
                . ' Run `php bin/console db:restore-drill --record`: the row is written only after the'
                . ' comparison passes, because a backup nobody has restored is a hypothesis.',
        ];
    }

    /**
     * The credential gate, asked twice: once for production, once — separately — for staging.
     *
     * The production answer is computed first and is unaffected by any staging record. `$this->target`
     * only ever narrows the question; it cannot widen what counts as evidence, because the three lists
     * it reasons about (`credentialsUnrotated`, `credentialsUncustodied`, `credentialsOverdue`) are
     * facts from the register, not permissions.
     *
     * @return array{state: string, detail: string}
     */
    private function credentialReadiness(): array
    {
        $facts = $this->facts;

        if ($facts->credentialsTotal === 0) {
            return [
                'state' => self::OPEN,
                'detail' => 'No credential register exists.',
            ];
        }

        // A rotation date in the future, or an interval that has lapsed, is not a provenance gap
        // somebody can accept on another person's behalf. It is wrong data or a missed rotation, and
        // forgiving it for staging would make the register uncomputable rather than merely incomplete.
        if ($facts->credentialsOverdue !== []) {
            return [
                'state' => self::PARTIAL,
                'detail' => 'The register is internally wrong or overdue for '
                    . $this->keys($facts->credentialsOverdue) . '. That is not a staging trade-off: a future'
                    . ' rotation date is a typo, and a lapsed interval is a rotation that was due and was'
                    . ' not done. Fix the date or perform the rotation; no acceptance covers these.',
            ];
        }

        $unowned = $facts->credentialsUncustodied;
        $unrotated = $facts->credentialsUnrotated;
        $gaps = [];

        if ($unrotated !== []) {
            // "Rotation or issue date" rather than "rotation": a credential issued five days ago on a
            // new environment has never been replaced and has nothing to record a replacement for. It
            // is not a provenance gap, and the interval the gate enforces runs from its first day.
            $gaps[] = count($unrotated) . ' with no rotation or issue date on record';
        }

        if ($unowned !== []) {
            $gaps[] = count($unowned) . ' with no named custodian';
        }

        if (!$facts->recoveryKeyPresent) {
            $gaps[] = 'no independent recovery copy of the backup key (D-08)';
        }

        if ($gaps === []) {
            return [
                'state' => self::MET,
                'detail' => $facts->credentialsTotal . ' credentials registered, rotated, held by a named'
                    . ' custodian, with the recovery copy in place.',
            ];
        }

        if ($this->target === self::TARGET_STAGING) {
            return $this->stagingCredentialReadiness($unowned, $unrotated, $gaps);
        }

        return [
            'state' => self::PARTIAL,
            'detail' => 'The register and the rotation procedures exist (' . $facts->credentialsTotal
                . ' credentials), so the inventory half of this gate is met. Outstanding: '
                . implode('; ', $gaps) . '.' . $this->deferredSentence($facts->credentialsDeferred)
                . $this->deferralEndedSentence($facts->credentialsDeferralEnded)
                . ' Under D-10 the panel password is already an exposure event.',
        ];
    }

    /**
     * The staging answer: `met` only when a signed, dated, in-window record accepts exactly the gaps
     * that remain — and never for production.
     *
     * Three things this function refuses to accept, each for a stated reason:
     *
     *   - **An unowned secret.** A gap in provenance is a fact about a past act that cannot now be
     *     reconstructed. A gap in custody is a present one: nobody is answerable for the secret today.
     *     Staging can trade away the first; trading away the second is how a staging-only login becomes
     *     an unowned account.
     *   - **A key the record does not name.** Coverage is enumerated. If a credential appears in the
     *     register after the acceptance was written, it is not covered, and the gate drops back until
     *     somebody looks at it. Consent to a list is not consent to whatever is added later.
     *   - **An expired record.** The `review_by` date is the mechanism that stops the exception outliving
     *     the reason for it.
     *
     * @param list<string> $unowned
     * @param list<string> $unrotated
     * @param list<string> $gaps
     *
     * @return array{state: string, detail: string}
     */
    private function stagingCredentialReadiness(array $unowned, array $unrotated, array $gaps): array
    {
        $facts = $this->facts;
        $record = $facts->stagingAcceptance;
        $detail = $facts->stagingAcceptanceDetail ?? 'No staging acceptance record could be read.';

        if ($unowned !== []) {
            return [
                'state' => self::PARTIAL,
                'detail' => 'Staging cannot accept an unowned secret: ' . $this->keys($unowned)
                    . ' name no custodian. A rotation that never happened is a fact about the past; a'
                    . ' secret nobody holds is a gap today, and no acceptance record can close it.'
                    . ' Outstanding: ' . implode('; ', $gaps) . '.',
            ];
        }

        if ($record !== \App\Support\StagingCredentialAcceptance::VALID) {
            return [
                'state' => self::PARTIAL,
                'detail' => 'Staging is held to the production rule. Outstanding: ' . implode('; ', $gaps)
                    . '. ' . $detail,
            ];
        }

        $uncovered = [];

        foreach ($unrotated as $key) {
            if (!$this->acceptsKey($key)) {
                $uncovered[] = $key;
            }
        }

        // The recovery copy is a gap of its own: it is not a credential in the register, so naming every
        // credential does not name it. The record has to say why staging may run without one.
        if (!$facts->recoveryKeyPresent && !$facts->stagingAcceptanceCoversRecovery) {
            $uncovered[] = 'the D-08 recovery copy';
        }

        if ($uncovered === []) {
            return [
                'state' => self::MET,
                'detail' => 'Met for staging only. ' . $facts->credentialsTotal . ' credentials are'
                    . ' registered, ' . count($unrotated) . ' of them unrotated and accepted for staging by'
                    . ' a committed record (' . $detail . '). This is not a production result: the same'
                    . ' register assessed for production stays partial until each rotation has a date.'
                    . ' Production deployment remains out of scope.',
            ];
        }

        return [
            'state' => self::PARTIAL,
            'detail' => 'The staging acceptance does not cover ' . implode(', ', $uncovered)
                . '. Coverage is enumerated rather than wildcarded, so a credential the record does not'
                . ' name is not accepted — including one added to the register after it was signed.'
                . ' ' . $detail,
        ];
    }

    /** Whether the committed staging acceptance names this credential. */
    private function acceptsKey(string $key): bool
    {
        return in_array($key, $this->facts->stagingAcceptanceCovered, true);
    }

    /** @param list<string> $keys */
    private function keys(array $keys): string
    {
        return implode(', ', $keys);
    }

    /**
     * The sentence that keeps a deferral visible once it has left the tally.
     *
     * The outstanding count is the number a reader checks, so a credential can only leave it if the
     * gate says so in the same breath. Empty when nothing is deferred, because a gate that announces
     * "0 deferred" on every run teaches the reader to skip the sentence that matters.
     *
     * @param list<string> $deferred
     */
    private function deferredSentence(array $deferred): string
    {
        if ($deferred === []) {
            return '';
        }

        return ' Deliberately out of service and not counted above: ' . implode('; ', $deferred)
            . '. Each one returns to the count on its review date, so the deferral cannot outlive the'
            . ' reason for it.';
    }

    /**
     * The sentence for a deferral that has already ended on its own condition.
     *
     * Worth a sentence of its own rather than a silent extra row: the reader's previous report said
     * this credential was out of service, and this one counts it. The setting that changed is the
     * whole explanation, and it also tells the operator what to undo if the change was a mistake.
     *
     * @param list<string> $ended
     */
    private function deferralEndedSentence(array $ended): string
    {
        if ($ended === []) {
            return '';
        }

        return ' A deferral has ended and is counted again: ' . implode('; ', $ended)
            . ' — the secret is in service, so it needs a date like any other.';
    }
}
