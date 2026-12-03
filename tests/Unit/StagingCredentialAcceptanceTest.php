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
    /** @param array<string, mixed> $overrides */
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

    public function testTheCommittedRecordIsShippedUnsigned(): void
    {
        // The one assertion about the real file: it must not arrive already signed. A record committed
        // with somebody's name in it would be engineering writing a signature, which is the specific
        // thing this pattern exists to prevent — the retention record has the same rule and the same
        // reason (its approval is a human act, and the diff is the provenance).
        $acceptance = StagingCredentialAcceptance::fromFile(
            dirname(__DIR__, 2) . '/database/operations/staging-credential-acceptance.php',
            '2026-12-02',
        );

        self::assertNotSame(
            StagingCredentialAcceptance::VALID,
            $acceptance->state,
            'The acceptance must not be valid until a person signs it; a signed record committed by'
            . ' engineering is invented provenance.',
        );
        self::assertSame(StagingCredentialAcceptance::INCOMPLETE, $acceptance->state);
        self::assertStringContainsString('names no approver', $acceptance->summary());
    }
}
