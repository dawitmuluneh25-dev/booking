<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\ReleaseGateFacts;
use App\Domain\ReleaseGates;
use App\Support\RetentionValidationRecord;
use App\Support\StagingCredentialAcceptance;
use PHPUnit\Framework\TestCase;

/**
 * §3.2's seven gates, and the two things that must stay true of the report.
 *
 * First: **the rows are the record's rows.** A gate that is renamed, merged or quietly dropped is a
 * gate that stops being checked while the report still looks complete, so the names, authorities and
 * required evidence are asserted against the decision record's own words.
 *
 * Second: **a gate cannot be talked into `met`.** `met` is reserved for evidence that was observed.
 * A set environment variable, a defined appointment with nobody in it, an encrypted archive with no
 * restore behind it — each of those is `partial`, because each is exactly the substitution of a
 * process artefact for a decision that this project has been caught making before.
 */
final class ReleaseGatesTest extends TestCase
{
    /** @param array<string, mixed> $overrides */
    private function facts(array $overrides = []): ReleaseGateFacts
    {
        $defaults = [
            'policyPagesTotal' => 3,
            'policyPagesPublished' => 0,
            'retentionActive' => false,
            'intussusceptionPublished' => false,
            'escalationRoutesTotal' => 5,
            'escalationRoutesVerified' => 0,
            'appointmentsDefined' => 5,
            'appointmentsNamed' => null,
            'backupKeyConfigured' => true,
            'encryptedArchives' => 1,
            'restoreDrillRecorded' => null,
            'credentialsTotal' => 8,
            // The register's real shape on 1 December 2026: one rotation on record (APP_SECRET), every
            // custodian named. The counts below are derived from these lists rather than given, so a test
            // cannot assert a count the list does not support.
            'credentialsUnrotated' => [
                'DB_PASSWORD',
                'BACKUP_ENCRYPTION_KEY',
                'NOTIFY_BREVO_API_KEY',
                'NOTIFY_HTTP_TOKEN',
                'PANEL_PASSWORD',
                'STAGING_BASIC_AUTH',
                'ADMIN_LOGIN',
            ],
            'credentialsUncustodied' => [],
            'credentialsOverdue' => [],
            'recoveryKeyPresent' => false,
            'retentionValidation' => null,
            'retentionValidationDetail' => null,
            'stagingAcceptance' => null,
            'stagingAcceptanceDetail' => null,
            'stagingAcceptanceCovered' => [],
            'stagingAcceptanceCoversRecovery' => false,
            'schemaGaps' => [],
            'databaseUnavailable' => null,
        ];

        /** @var array<string, mixed> $merged */
        $merged = $overrides + $defaults;

        // Coerced rather than cast: `(int)` on a mixed value is a lie PHPStan is right to refuse, and in
        // a test helper it would quietly turn a typo in an override key into a zero that looks like a
        // real observation.
        $count = static fn (mixed $value): int => is_int($value) ? $value : 0;
        $flag = static fn (mixed $value): bool => $value === true;

        /** @var list<string> $unrotated */
        $unrotated = is_array($merged['credentialsUnrotated']) ? array_values($merged['credentialsUnrotated']) : [];
        /** @var list<string> $uncustodied */
        $uncustodied = is_array($merged['credentialsUncustodied'])
            ? array_values($merged['credentialsUncustodied'])
            : [];
        /** @var list<string> $overdueRotations */
        $overdueRotations = is_array($merged['credentialsOverdue'])
            ? array_values($merged['credentialsOverdue'])
            : [];
        /** @var list<string> $accepted */
        $accepted = is_array($merged['stagingAcceptanceCovered'])
            ? array_values($merged['stagingAcceptanceCovered'])
            : [];
        // Read through a variable: `is_array($merged['x'] ?? [])` is true when the key is absent, so the
        // ternary's false branch is unreachable and the true branch reads an undefined key. The helper
        // is the one place a test fixture should not be clever.
        $rawDeferred = $merged['credentialsDeferred'] ?? [];
        /** @var list<string> $deferredCredentials */
        $deferredCredentials = is_array($rawDeferred)
            ? array_values(array_filter($rawDeferred, static fn (mixed $entry): bool => is_string($entry)))
            : [];
        $rawEnded = $merged['credentialsDeferralEnded'] ?? [];
        /** @var list<string> $endedDeferrals */
        $endedDeferrals = is_array($rawEnded)
            ? array_values(array_filter($rawEnded, static fn (mixed $entry): bool => is_string($entry)))
            : [];

        $total = $count($merged['credentialsTotal']);

        return new ReleaseGateFacts(
            policyPagesTotal: $count($merged['policyPagesTotal']),
            policyPagesPublished: $count($merged['policyPagesPublished']),
            retentionActive: $flag($merged['retentionActive']),
            intussusceptionPublished: $flag($merged['intussusceptionPublished']),
            escalationRoutesTotal: $count($merged['escalationRoutesTotal']),
            escalationRoutesVerified: $count($merged['escalationRoutesVerified']),
            appointmentsDefined: $count($merged['appointmentsDefined']),
            appointmentsNamed: is_int($merged['appointmentsNamed']) ? $merged['appointmentsNamed'] : null,
            backupKeyConfigured: $flag($merged['backupKeyConfigured']),
            encryptedArchives: $count($merged['encryptedArchives']),
            restoreDrillRecorded: is_bool($merged['restoreDrillRecorded'])
                ? $merged['restoreDrillRecorded']
                : null,
            credentialsTotal: $total,
            credentialsWithRotation: max(0, $total - count($unrotated)),
            credentialsWithCustodian: max(0, $total - count($uncustodied)),
            credentialsUnrotated: $unrotated,
            credentialsUncustodied: $uncustodied,
            credentialsOverdue: $overdueRotations,
            credentialsDeferred: $deferredCredentials,
            credentialsDeferralEnded: $endedDeferrals,
            stagingAcceptance: is_string($merged['stagingAcceptance']) ? $merged['stagingAcceptance'] : null,
            stagingAcceptanceDetail: is_string($merged['stagingAcceptanceDetail'])
                ? $merged['stagingAcceptanceDetail']
                : null,
            stagingAcceptanceCovered: $accepted,
            stagingAcceptanceCoversRecovery: $flag($merged['stagingAcceptanceCoversRecovery']),
            // Filtered rather than cast: a stray non-string in an override should vanish, not become a
            // table name that the gate then reports as missing.
            schemaGaps: array_values(array_filter(
                is_array($merged['schemaGaps']) ? $merged['schemaGaps'] : [],
                static fn (mixed $table): bool => is_string($table),
            )),
            recoveryKeyPresent: $flag($merged['recoveryKeyPresent']),
            retentionValidation: is_string($merged['retentionValidation'])
                ? $merged['retentionValidation']
                : null,
            retentionValidationDetail: is_string($merged['retentionValidationDetail'])
                ? $merged['retentionValidationDetail']
                : null,
            databaseUnavailable: is_string($merged['databaseUnavailable'])
                ? $merged['databaseUnavailable']
                : null,
        );
    }

    /**
     * @param array<string, mixed> $overrides
     *
     * @return array{state: string, detail: string}
     */
    private function gate(
        string $id,
        array $overrides = [],
        string $target = ReleaseGates::TARGET_PRODUCTION,
    ): array {
        foreach ((new ReleaseGates($this->facts($overrides), $target))->assess() as $row) {
            if ($row['id'] === $id) {
                return ['state' => $row['state'], 'detail' => $row['detail']];
            }
        }

        self::fail('No gate named "' . $id . '".');
    }

    public function testTheReportCarriesTheRecordsSevenGatesInItsOrder(): void
    {
        $names = array_column((new ReleaseGates($this->facts()))->assess(), 'name');

        self::assertSame([
            'Policy publication',
            'Retention activation',
            'Intussusception service activation',
            'Escalation-route activation',
            'Operational coverage',
            'Backup production readiness',
            'Credential production readiness',
        ], $names);
    }

    public function testEachGateNamesTheAuthorityTheRecordGivesIt(): void
    {
        $expected = [
            'Policy publication' => 'Legal / Data Protection',
            'Retention activation' => 'Legal / Data Protection',
            'Intussusception service activation' => 'Clinical Approver / Receiving institution',
            'Escalation-route activation' => 'Operations / Clinical',
            'Operational coverage' => 'Operations',
            'Backup production readiness' => 'Engineering / Operations',
            'Credential production readiness' => 'Engineering / Owner',
        ];

        foreach ((new ReleaseGates($this->facts()))->assess() as $row) {
            self::assertSame($expected[$row['name']], $row['authority'], $row['name']);
            self::assertNotSame('', $row['evidence'], $row['name'] . ' does not state its evidence.');
        }
    }

    public function testNothingIsMetOnTheStateThisRecordActuallyDescribes(): void
    {
        $report = (new ReleaseGates($this->facts()))->assess();

        self::assertSame(7, ReleaseGates::blockedCount($report));
    }

    public function testPolicyPublicationIsMetOnlyWhenEveryPageIsLive(): void
    {
        self::assertSame('open', $this->gate('policy_publication')['state']);
        self::assertSame('open', $this->gate('policy_publication', ['policyPagesPublished' => 2])['state']);
        self::assertSame('met', $this->gate('policy_publication', ['policyPagesPublished' => 3])['state']);
    }

    public function testAnEmptySourceDoesNotReportPolicyPublicationAsMet(): void
    {
        $gate = $this->gate('policy_publication', ['policyPagesTotal' => 0, 'policyPagesPublished' => 0]);

        self::assertSame('open', $gate['state']);
        self::assertStringContainsString('No policy page', $gate['detail']);
    }

    /**
     * The flag is an attestation. Turning it on must not turn the gate green, because the thing the
     * gate requires — Legal having validated the periods — is not something a deployment can perform.
     */
    public function testTheRetentionFlagAloneIsPartialRatherThanMet(): void
    {
        self::assertSame('open', $this->gate('retention_activation')['state']);

        $gate = $this->gate('retention_activation', ['retentionActive' => true]);

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('No validation record', $gate['detail']);
    }

    /**
     * And with a current record it is met — the branch that did not exist until 26 November 2026, when
     * the gate could only ever say `open` or `partial` and therefore never stop asking.
     */
    public function testAValidatedScheduleMeetsTheRetentionGate(): void
    {
        $gate = $this->gate('retention_activation', [
            'retentionActive' => true,
            'retentionValidation' => RetentionValidationRecord::CURRENT,
            'retentionValidationDetail' => 'Validated by Gemechisa Dalu on 2026-11-27.',
        ]);

        self::assertSame('met', $gate['state']);
        self::assertStringContainsString('Gemechisa Dalu', $gate['detail']);
        // Met is not the same as silent: the row still names the class that closed last, so a reader can
        // see when the last gap was shut rather than having to trust that there never was one.
        // `security_and_audit` left this sentence on 26 November 2026 and `clinical_and_procedure` on
        // 27 November 2026; a row that still described either as a gap would be out of date.
        self::assertStringContainsString('clinical_and_procedure', $gate['detail']);
        self::assertStringNotContainsString('no sweep', $gate['detail']);
        self::assertStringNotContainsString('security_and_audit', $gate['detail']);
    }

    public function testAStaleValidationLeavesTheGatePartialAndSaysWhy(): void
    {
        // The property the prose version could not have: the schedule moved, so the approval stopped
        // covering it, and the gate says so without anyone having to remember to revoke anything.
        $gate = $this->gate('retention_activation', [
            'retentionActive' => true,
            'retentionValidation' => RetentionValidationRecord::STALE,
            'retentionValidationDetail' => 'The schedule changed after 2026-11-27.',
        ]);

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('The schedule changed after 2026-11-27.', $gate['detail']);
    }

    public function testTheIntussusceptionGateTurnsOnPublicationWhichD03MakesContingent(): void
    {
        self::assertSame('open', $this->gate('intussusception_activation')['state']);
        self::assertSame(
            'met',
            $this->gate('intussusception_activation', ['intussusceptionPublished' => true])['state']
        );
    }

    public function testEscalationRoutesAreCountedOnlyWhenActiveAndVerified(): void
    {
        self::assertSame('open', $this->gate('escalation_routes')['state']);

        $partly = $this->gate('escalation_routes', ['escalationRoutesVerified' => 4]);

        self::assertSame('open', $partly['state']);
        self::assertStringContainsString('4 of 5', $partly['detail']);

        self::assertSame(
            'met',
            $this->gate('escalation_routes', ['escalationRoutesVerified' => 5])['state']
        );
    }

    /**
     * A defined appointment with nobody in it is not coverage, and the report may not pretend that it
     * is merely "unobservable" in a way that reads like a pass.
     */
    public function testOperationalCoverageIsPartialWhileNoIndividualIsNamed(): void
    {
        $gate = $this->gate('operational_coverage');

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('unobservable', $gate['detail']);

        self::assertSame(
            'met',
            $this->gate('operational_coverage', ['appointmentsNamed' => 5])['state']
        );
        self::assertSame(
            'open',
            $this->gate('operational_coverage', ['appointmentsNamed' => 3])['state']
        );
    }

    /**
     * A database behind the code cannot answer four of these gates, and must say so.
     *
     * Found on staging during the R-06 rehearsal, not by reading the code: the deploy script asks for the
     * gates *before* it migrates — deliberately, so an unapproved release never moves a schema — which
     * means the first deploy to an environment whose schema is behind HEAD asks a question that
     * environment cannot answer. It answered with a PDOException and a stack trace through the deploy log.
     *
     * A refusal that names the table is both legible and true. A count of zero would be neither: "0 of 5
     * appointments have a holder and a deputy" sends the reader to the staffing question when the real
     * answer is that no row was ever read.
     */
    public function testAGateWhoseTableIsMissingRefusesRatherThanCountingZero(): void
    {
        $coverage = $this->gate('operational_coverage', ['schemaGaps' => ['operational_appointments']]);

        self::assertSame('open', $coverage['state']);
        self::assertStringContainsString('Cannot be assessed', $coverage['detail']);
        self::assertStringContainsString('operational_appointments', $coverage['detail']);
        self::assertStringNotContainsString('0 of 5', $coverage['detail']);

        // A gate that reads records and files rather than a table keeps its ordinary answer, so a missing
        // table does not become a blanket excuse.
        self::assertSame(
            $this->gate('retention_activation')['state'],
            $this->gate('retention_activation', ['schemaGaps' => ['escalation_routes']])['state'],
            'a gate that reads no table is unaffected by a gap in someone else\'s',
        );
        self::assertSame('partial', $this->gate('operational_coverage')['state'], 'no gap, no refusal');
    }

    /**
     * HI-01. The collector used to die on an unopened connection — exit 255, a stack trace, absolute
     * paths, and not one gate printed. The refusal was the right decision and an unusable report, and
     * the deploy script could not tell "seven gates assessed" from "nothing was assessed".
     *
     * The four gates that count rows now say so, in the same shape as a missing table but with the
     * sentence that sends the operator to `DB_HOST` rather than to the migrations.
     */
    public function testAnUnopenedConnectionRefusesTheRowsRatherThanCountingZero(): void
    {
        $down = [
            'databaseUnavailable' => 'SQLSTATE[HY000] [2002] Connection refused',
            // What the collector does when it cannot connect: every table it would have read is a gap.
            'schemaGaps' => ['published_content', 'escalation_routes', 'operational_appointments'],
        ];

        $rowCounting = [
            'policy_publication',
            'intussusception_activation',
            'escalation_routes',
            'operational_coverage',
        ];

        foreach ($rowCounting as $id) {
            $gate = $this->gate($id, $down);

            self::assertSame('open', $gate['state'], $id . ' cannot be met without a connection');
            self::assertStringContainsString('could not open a database connection', $gate['detail'], $id);
            self::assertStringContainsString('SQLSTATE[HY000] [2002] Connection refused', $gate['detail'], $id);
            // The distinction that matters: this is not "the table is missing", and the repair is not
            // "apply the migrations".
            self::assertStringNotContainsString('has no `', $gate['detail'], $id . ' must not blame the schema');
            self::assertStringNotContainsString('Apply the migrations', $gate['detail'], $id);
        }
    }

    /** What the sentence has to be worth: a reason the operator can act on, and the keys to look at. */
    public function testTheConnectionSentenceNamesTheSettingsToCheck(): void
    {
        $detail = $this->gate('operational_coverage', [
            'databaseUnavailable' => 'SQLSTATE[HY000] [2002] Connection refused',
            'schemaGaps' => ['operational_appointments'],
        ])['detail'];

        foreach (['DB_HOST', 'DB_PORT', 'DB_NAME', 'DB_USER'] as $setting) {
            self::assertStringContainsString($setting, $detail);
        }

        self::assertStringContainsString('Nothing was changed', $detail, 'a refusal must not read as a change');
    }

    /** A connection failure is not a blanket excuse: the gates that read files keep their own answers. */
    public function testTheFileBackedGatesAnswerWithoutAConnection(): void
    {
        $down = [
            'databaseUnavailable' => 'SQLSTATE[HY000] [2002] Connection refused',
            'schemaGaps' => ['published_content', 'escalation_routes', 'operational_appointments'],
        ];

        foreach (['retention_activation', 'backup_readiness', 'credential_readiness'] as $id) {
            $gate = $this->gate($id, $down);

            self::assertStringNotContainsString('could not open a database connection', $gate['detail'], $id);
            self::assertSame($this->gate($id)['state'], $gate['state'], $id . ' reads no table');
        }
    }

    /** The two gates that read `published_content` both name it; neither borrows the other's table. */
    public function testEachGateNamesOnlyTheTableItReads(): void
    {
        $policies = $this->gate('policy_publication', ['schemaGaps' => ['published_content']]);
        self::assertStringContainsString('published_content', $policies['detail']);

        $routes = $this->gate('escalation_routes', ['schemaGaps' => ['published_content']]);
        self::assertStringNotContainsString('Cannot be assessed', $routes['detail'], 'escalation_routes was read');
    }

    /** An encrypted archive is half of that gate; the restore test is the half nobody has run. */
    public function testBackupReadinessNeedsARestoreResultBeforeItIsMet(): void
    {
        self::assertSame(
            'open',
            $this->gate('backup_readiness', ['backupKeyConfigured' => false])['state']
        );
        self::assertSame(
            'open',
            $this->gate('backup_readiness', ['encryptedArchives' => 0])['state']
        );
        self::assertSame('partial', $this->gate('backup_readiness')['state']);
        self::assertSame(
            'met',
            $this->gate('backup_readiness', ['restoreDrillRecorded' => true])['state']
        );
    }

    public function testCredentialReadinessSeparatesTheInventoryFromTheHistory(): void
    {
        $partial = $this->gate('credential_readiness');

        self::assertSame('partial', $partial['state']);
        self::assertStringContainsString('no rotation or issue date on record', $partial['detail']);

        self::assertSame('met', $this->gate('credential_readiness', [
            'credentialsUnrotated' => [],
            'recoveryKeyPresent' => true,
        ])['state']);
    }

    /**
     * A deferred credential leaves the count and stays in the sentence.
     *
     * The risk this pins is a number that falls without anything to explain it. A credential out of
     * service is not a rotation gap, so it does not belong in the tally — but a reader comparing this
     * report with the last one would otherwise see six become five and conclude that a secret had been
     * rotated. The name, the decision and the review date are the explanation.
     */
    public function testADeferredCredentialIsExcludedFromTheCountAndNamedInTheReport(): void
    {
        $gate = $this->gate('credential_readiness', [
            'credentialsUnrotated' => ['DB_PASSWORD'],
            'credentialsDeferred' => ['NOTIFY_BREVO_API_KEY (HR-ENG-DEC-R1-003 D-09, review by 2027-03-04)'],
        ]);

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('1 with no rotation or issue date on record', $gate['detail']);
        self::assertStringContainsString('not counted above', $gate['detail']);
        self::assertStringContainsString('NOTIFY_BREVO_API_KEY', $gate['detail']);
        self::assertStringContainsString('2027-03-04', $gate['detail'], 'the deferral carries its own expiry');
    }

    /**
     * A deferral that ended on its own condition is counted again, and the setting that ended it is
     * named. The credential appears in both sentences otherwise: once as "not counted" and once in the
     * tally, which reads as double-counting unless the reason is given.
     */
    public function testAnEndedDeferralIsCountedAgainAndSaysWhichSettingEndedIt(): void
    {
        $gate = $this->gate('credential_readiness', [
            'credentialsUnrotated' => ['DB_PASSWORD', 'NOTIFY_BREVO_API_KEY'],
            'credentialsDeferralEnded' => ['NOTIFY_BREVO_API_KEY (NOTIFY_DRIVER=brevo)'],
        ]);

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('2 with no rotation or issue date on record', $gate['detail']);
        self::assertStringContainsString('A deferral has ended and is counted again', $gate['detail']);
        self::assertStringContainsString('NOTIFY_DRIVER=brevo', $gate['detail']);
        self::assertStringNotContainsString('not counted above', $gate['detail']);
    }

    /** And nothing deferred means no sentence: a gate that always says "0 deferred" trains the eye off it. */
    public function testTheDeferralSentenceIsAbsentWhenNothingIsDeferred(): void
    {
        self::assertStringNotContainsString(
            'not counted above',
            $this->gate('credential_readiness')['detail']
        );
    }

    /**
     * The direction that must never happen: a signed staging record turning the production answer green.
     */
    public function testAStagingAcceptanceCannotMakeProductionMet(): void
    {
        $signed = $this->signedAcceptance();

        self::assertSame('met', $this->gate(
            'credential_readiness',
            $signed,
            ReleaseGates::TARGET_STAGING,
        )['state']);

        $production = $this->gate('credential_readiness', $signed);

        self::assertSame('partial', $production['state']);
        self::assertStringContainsString('7 with no rotation or issue date on record', $production['detail']);
        self::assertStringNotContainsString('Met for staging only', $production['detail']);
    }

    public function testStagingDefaultsToTheProductionQuestionWhenNoTargetIsGiven(): void
    {
        $gates = new ReleaseGates($this->facts($this->signedAcceptance()));

        self::assertSame(ReleaseGates::TARGET_PRODUCTION, $gates->target());
        self::assertTrue($gates->isProduction());
    }

    public function testTheDefaultFactsAreNotAcceptedForStagingUnlessTheRecordIsValid(): void
    {
        // Same coverage, but the record is absent: the gap is the record, not the intent to accept.
        $gate = $this->gate(
            'credential_readiness',
            ['credentialsUnrotated' => ['DB_PASSWORD'], 'recoveryKeyPresent' => true],
            ReleaseGates::TARGET_STAGING,
        );

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('held to the production rule', $gate['detail']);
    }

    public function testStagingRefusesACredentialTheRecordDoesNotName(): void
    {
        $gate = $this->gate('credential_readiness', [
            'credentialsUnrotated' => ['DB_PASSWORD', 'SOMETHING_ADDED_LATER'],
            'recoveryKeyPresent' => true,
            'stagingAcceptance' => StagingCredentialAcceptance::VALID,
            'stagingAcceptanceDetail' => '[VALID] accepted',
            'stagingAcceptanceCovered' => ['DB_PASSWORD'],
            'stagingAcceptanceCoversRecovery' => true,
        ], ReleaseGates::TARGET_STAGING);

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('does not cover SOMETHING_ADDED_LATER', $gate['detail']);
    }

    public function testStagingCannotAcceptASecretNobodyOwns(): void
    {
        $gate = $this->gate('credential_readiness', [
            'credentialsUncustodied' => ['ADMIN_LOGIN'],
        ] + $this->signedAcceptance(), ReleaseGates::TARGET_STAGING);

        self::assertSame('partial', $gate['state']);
        self::assertStringContainsString('cannot accept an unowned secret', $gate['detail']);
    }

    public function testNeitherTargetAcceptsAnOverdueOrFutureDatedRotation(): void
    {
        foreach ([ReleaseGates::TARGET_PRODUCTION, ReleaseGates::TARGET_STAGING] as $target) {
            $gate = $this->gate('credential_readiness', [
                'credentialsOverdue' => ['APP_SECRET'],
                'recoveryKeyPresent' => true,
            ] + $this->signedAcceptance(), $target);

            self::assertSame('partial', $gate['state'], 'target: ' . $target);
            self::assertStringContainsString('is not a staging trade-off', $gate['detail']);
        }
    }

    public function testStagingStillNeedsTheRecoveryCopyUnlessTheRecordSaysWhyNot(): void
    {
        $withoutReason = $this->gate('credential_readiness', [
            'recoveryKeyPresent' => false,
            'stagingAcceptanceCoversRecovery' => false,
        ] + $this->signedAcceptance(), ReleaseGates::TARGET_STAGING);

        self::assertSame('partial', $withoutReason['state']);
        self::assertStringContainsString('the D-08 recovery copy', $withoutReason['detail']);

        $withReason = $this->gate('credential_readiness', [
            'recoveryKeyPresent' => false,
            'stagingAcceptanceCoversRecovery' => true,
        ] + $this->signedAcceptance(), ReleaseGates::TARGET_STAGING);

        self::assertSame('met', $withReason['state']);
        self::assertStringContainsString('Production deployment remains out of scope', $withReason['detail']);
    }

    /**
     * A signed record for the seven real gaps, plus the reason staging may run without the recovery copy.
     *
     * @return array<string, mixed>
     */
    private function signedAcceptance(): array
    {
        return [
            'recoveryKeyPresent' => false,
            'stagingAcceptance' => StagingCredentialAcceptance::VALID,
            'stagingAcceptanceDetail' => '[VALID] Accepted by A Person on 2026-12-01, review by 2027-01-31.',
            'stagingAcceptanceCovered' => [
                'ADMIN_LOGIN',
                'BACKUP_ENCRYPTION_KEY',
                'DB_PASSWORD',
                'NOTIFY_BREVO_API_KEY',
                'NOTIFY_HTTP_TOKEN',
                'PANEL_PASSWORD',
                'STAGING_BASIC_AUTH',
            ],
            'stagingAcceptanceCoversRecovery' => true,
        ];
    }

    public function testAGateCannotBeMetByAnEmptyRegister(): void
    {
        $gate = $this->gate('credential_readiness', ['credentialsTotal' => 0]);

        self::assertSame('open', $gate['state']);
    }

    public function testEveryGateCarriesASentenceRatherThanACheckmark(): void
    {
        foreach ((new ReleaseGates($this->facts()))->assess() as $row) {
            self::assertGreaterThan(40, strlen($row['detail']), $row['name'] . ' explains nothing.');
        }
    }
}
