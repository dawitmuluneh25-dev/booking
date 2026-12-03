<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\StagingCredentialAcceptance;
use PHPUnit\Framework\TestCase;

/**
 * The staging acceptance, and the four ways it must refuse to mean more than it says.
 *
 * Each test here corresponds to a way a temporary exception quietly becomes a permanent one: a record
 * that names no environment, one that nobody signed, one with no end date, and one that accepts a class
 * of secrets rather than a list of them. The happy path is the least interesting case in this file.
 */
final class StagingCredentialAcceptanceTest extends TestCase
{
    /**
     * @param array<string, mixed> $overrides
     *
     * @return array<string, mixed>
     */
    private function record(array $overrides = []): array
    {
        return $overrides + [
            'environment' => 'staging',
            'accepted_by' => 'A Person',
            'accepted_on' => '2026-12-01',
            'review_by' => '2027-01-31',
            'credentials' => ['DB_PASSWORD' => 'seeded demo data only'],
            'recovery_copy' => 'staging retains nothing worth recovering',
        ];
    }

    public function testACompleteRecordForStagingIsValid(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray($this->record(), '2026-12-02');

        self::assertSame(StagingCredentialAcceptance::VALID, $acceptance->state);
        self::assertTrue($acceptance->isCurrent());
        self::assertTrue($acceptance->covers('DB_PASSWORD'));
        self::assertFalse($acceptance->covers('PANEL_PASSWORD'), 'coverage is enumerated, not assumed');
        self::assertTrue($acceptance->recoveryCopyAccepted);
        self::assertStringContainsString('Accepted by A Person on 2026-12-01', $acceptance->summary());
    }

    public function testARecordForAnotherEnvironmentAuthorisesNothing(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray(
            $this->record(['environment' => 'production']),
            '2026-12-02',
        );

        self::assertSame(StagingCredentialAcceptance::WRONG_ENVIRONMENT, $acceptance->state);
        self::assertFalse($acceptance->isCurrent());
        self::assertSame([], $acceptance->covered, 'a wrong-environment record covers nothing at all');
        self::assertStringContainsString('authorises nothing', $acceptance->summary());
    }

    public function testAnUnsignedRecordIsIncomplete(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray(
            $this->record(['accepted_by' => null]),
            '2026-12-02',
        );

        self::assertSame(StagingCredentialAcceptance::INCOMPLETE, $acceptance->state);
        self::assertFalse($acceptance->isCurrent());
        self::assertStringContainsString('names no approver', $acceptance->summary());
    }

    public function testAReviewDateThatDoesNotFollowTheAcceptanceIsIncomplete(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray(
            $this->record(['accepted_on' => '2027-02-01', 'review_by' => '2027-01-31']),
            '2026-12-02',
        );

        self::assertSame(StagingCredentialAcceptance::INCOMPLETE, $acceptance->state);
        self::assertStringContainsString('is not after accepted_on', $acceptance->summary());
    }

    public function testAnImpossibleDateIsNotReadAsADate(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray(
            $this->record(['accepted_on' => '2026-02-31']),
            '2026-12-02',
        );

        self::assertSame(StagingCredentialAcceptance::INCOMPLETE, $acceptance->state);
        self::assertStringContainsString('real YYYY-MM-DD dates', $acceptance->summary());
    }

    public function testAWindowThatHasPassedIsExpiredRatherThanValid(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray($this->record(), '2027-02-01');

        self::assertSame(StagingCredentialAcceptance::EXPIRED, $acceptance->state);
        self::assertFalse($acceptance->isCurrent());
        self::assertStringContainsString('The acceptance lapsed', $acceptance->summary());
    }

    public function testTheLastDayOfTheWindowIsStillInsideIt(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray($this->record(), '2027-01-31');

        self::assertSame(StagingCredentialAcceptance::VALID, $acceptance->state);
    }

    public function testAnEmptyCoverageListAcceptsNothing(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray(
            $this->record(['credentials' => []]),
            '2026-12-02',
        );

        self::assertSame(StagingCredentialAcceptance::INCOMPLETE, $acceptance->state);
        self::assertStringContainsString('deliberately without a wildcard', $acceptance->summary());
    }

    public function testAReasonlessEntryIsNotCoverage(): void
    {
        $acceptance = StagingCredentialAcceptance::fromArray(
            $this->record(['credentials' => ['DB_PASSWORD' => '   ', 'APP_SECRET' => 'a reason']]),
            '2026-12-02',
        );

        self::assertSame(['APP_SECRET'], $acceptance->covered);
        self::assertStringContainsString('covering 1 credential(s)', $acceptance->summary());
    }

    public function testAMissingFileIsAbsentRatherThanAnError(): void
    {
        $acceptance = StagingCredentialAcceptance::fromFile(
            __DIR__ . '/does-not-exist.php',
            '2026-12-02',
        );

        self::assertSame(StagingCredentialAcceptance::ABSENT, $acceptance->state);
        self::assertFalse($acceptance->isCurrent());
        self::assertStringContainsString('held to the production rule', $acceptance->summary());
    }

    /**
     * The committed record may be unsigned or signed, and this test must allow both.
     *
     * It used to assert that the file shipped unsigned — which was right while nobody had signed it,
     * and would have failed the build the moment somebody legitimately did. A test that freezes the
     * state a file is meant to leave is a test that argues against the workflow it belongs to.
     *
     * What is asserted instead is the property that must hold in either state: the record never
     * claims more than staging, and never covers a credential without a reason. Those are the two
     * ways a signed record could quietly become broader than the person who signed it.
     */
    public function testTheCommittedRecordNeverClaimsMoreThanStaging(): void
    {
        $path = dirname(__DIR__, 2) . '/database/operations/staging-credential-acceptance.php';

        /** @var mixed $record */
        $record = require $path;
        self::assertIsArray($record, 'the record must return an array');

        self::assertSame(
            'staging',
            $record['environment'] ?? null,
            'the committed record may only ever describe staging',
        );

        $acceptance = StagingCredentialAcceptance::fromFile($path, '2026-12-02');

        self::assertContains(
            $acceptance->state,
            [StagingCredentialAcceptance::INCOMPLETE, StagingCredentialAcceptance::VALID],
            'the record is either awaiting a signature or signed; anything else means it is broken,'
            . ' not merely unsigned',
        );

        /** @var array<string, string> $covered */
        $covered = $record['credentials'];
        self::assertNotSame([], $covered, 'an acceptance that covers nothing accepts nothing');

        foreach ($covered as $key => $reason) {
            self::assertNotSame('', trim($reason), 'the reason for accepting ' . $key . ' is blank');
        }

        if ($acceptance->state === StagingCredentialAcceptance::VALID) {
            self::assertNotNull($acceptance->acceptedBy, 'a valid record must name its signer');
            self::assertNotNull($acceptance->acceptedOn, 'a valid record must carry its date');
        }
    }
}
