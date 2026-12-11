<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Domain\EscalationReadiness;
use App\Domain\EscalationRoute;
use App\Domain\EscalationRouteKind;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryEscalationRouteRepository;

/**
 * D-06's register: five categories, and the line between recording a contact and verifying one.
 *
 * HR-ENG-DEC-R1-003 D-06 requires the register to contain five named route categories and, in the same
 * breath, forbids inventing contact names, numbers, addresses or URLs. Until 11 December a seeder created
 * the five categories empty and `escalation:record` was documented as filling them in — but it inserts, so
 * the two descriptions disagreed and re-seeding made the gate unclosable. The seeder was removed by owner
 * decision: a category now comes into existence only alongside a contact somebody supplied.
 *
 * What is left to pin is the shape of that compromise rather than the seeding step. A category that exists
 * with a contact but no verification still counts toward nothing, which is why recording and verifying are
 * two commands; and escalation stays disabled until the three required routes are verified, not until they
 * are listed.
 */
final class EscalationRegisterTest extends TestCase
{
    /** D-06's table, in its order. */
    private const KEYS = [
        'PRIMARY_IR' => 'Primary receiving interventional radiologist',
        'SECONDARY_RAD' => 'Secondary radiology lead / clinical lead',
        'SURGICAL_TEAM' => 'Receiving surgical or paediatric team',
        'AFTER_HOURS' => 'Verified on-call clinician',
        'TECHNICAL_SUPPORT' => 'Engineering support lead',
    ];

    /** The three D-06 categories that gate activation. */
    private const REQUIRED = [
        EscalationRouteKind::Primary,
        EscalationRouteKind::Secondary,
        EscalationRouteKind::ReceivingTeam,
    ];

    private InMemoryEscalationRouteRepository $routes;

    protected function setUp(): void
    {
        $this->routes = new InMemoryEscalationRouteRepository();
    }

    public function testTheFiveKindsAreTheFiveKeysTheDecisionNames(): void
    {
        $keys = [];

        foreach (EscalationRouteKind::cases() as $kind) {
            $keys[$kind->routeKey()] = $kind->receivingRole();
        }

        self::assertSame(self::KEYS, $keys, 'The register and D-06 do not name the same five routes.');
    }

    public function testTheThreeRequiredRoutesAreStillTheThreeProductOwnerDecisionFourRequired(): void
    {
        $required = [];

        foreach (EscalationRouteKind::cases() as $kind) {
            if ($kind->requiredForActivation()) {
                $required[] = $kind->routeKey();
            }
        }

        // D-06 restates the five categories without changing which of them gate activation, so a
        // re-reading of the decision must not quietly widen or narrow the gate.
        self::assertSame(['PRIMARY_IR', 'SECONDARY_RAD', 'SURGICAL_TEAM'], $required);
    }

    public function testAnEmptyRegisterLeavesEscalationDisabledAndNamesWhatIsMissing(): void
    {
        $report = (new EscalationReadiness($this->routes))->assess();

        self::assertFalse($report->activated, 'Escalation was active with no route recorded at all.');
        self::assertSame(
            ['PRIMARY_IR', 'SECONDARY_RAD', 'SURGICAL_TEAM'],
            array_map(static fn (EscalationRouteKind $kind): string => $kind->routeKey(), $report->missing),
            'The board must name the routes to go and confirm, not just say the capability is unavailable.',
        );
    }

    public function testARecordedContactWithoutVerificationDoesNotActivateEscalation(): void
    {
        // The property the deleted seeder tests used to cover from the other direction: filling the
        // register in is not the same act as confirming somebody answers. All three required routes are
        // present and carry a number here, and escalation is still off.
        foreach (self::REQUIRED as $kind) {
            $this->routes->create($this->route($kind));
        }

        $report = (new EscalationReadiness($this->routes))->assess();

        self::assertFalse($report->activated, 'A roster nobody has checked switched urgent escalation on.');
        self::assertCount(3, $report->missing);
    }

    public function testVerifiedRequiredRoutesActivateEscalation(): void
    {
        foreach (self::REQUIRED as $kind) {
            $this->routes->create($this->route($kind, verified: true));
        }

        $report = (new EscalationReadiness($this->routes))->assess();

        self::assertTrue($report->activated);
        self::assertSame([], $report->missing);
    }

    public function testAnInactiveRouteCountsTowardNothingEvenWhenVerified(): void
    {
        // Retiring a route is a decision, and it has to take the capability away with it.
        foreach (self::REQUIRED as $kind) {
            $this->routes->create($this->route(
                $kind,
                verified: true,
                active: $kind !== EscalationRouteKind::ReceivingTeam,
            ));
        }

        $report = (new EscalationReadiness($this->routes))->assess();

        self::assertFalse($report->activated, 'A retired route was still counted as coverage.');
        self::assertSame(
            ['SURGICAL_TEAM'],
            array_map(static fn (EscalationRouteKind $kind): string => $kind->routeKey(), $report->missing),
        );
    }

    private function route(
        EscalationRouteKind $kind,
        bool $verified = false,
        bool $active = true,
    ): EscalationRoute {
        return new EscalationRoute(
            id: 0,
            kind: $kind,
            label: $kind->receivingRole(),
            contactName: 'Dr Example',
            contactPhone: '+251911000555',
            isStaffed: true,
            isActive: $active,
            verifiedByUserId: $verified ? 7 : null,
            verifiedAtUtc: $verified ? '2026-12-11 09:00:00' : null,
            verificationNote: $verified ? 'Called the number and somebody answered.' : null,
            createdAtUtc: '2026-12-11 08:00:00',
        );
    }
}
