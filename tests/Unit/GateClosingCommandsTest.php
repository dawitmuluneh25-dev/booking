<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\AssignOperationalAppointmentCommand;
use App\Console\Command;
use App\Console\PublishContentCommand;
use App\Console\RecordEscalationRouteCommand;
use App\Console\VerifyEscalationRouteCommand;
use App\Domain\Role;
use App\Validation\Validator;
use PHPUnit\Framework\TestCase;
use Tests\Support\ContentFactory;
use Tests\Support\InMemoryContentRepository;
use Tests\Support\InMemoryEscalationRouteRepository;
use Tests\Support\InMemoryOperationalAppointmentRepository;
use Tests\Support\InMemoryUserRepository;
use Tests\Support\InlineTransaction;
use Tests\Support\RecordingAuditTrail;

/**
 * The four commands that let a first deploy pass the gates it must pass (R-18).
 *
 * Four of the seven release gates are closed from administration screens, and those screens only exist
 * once the release is published — while stage 6 of `deploy.sh` refuses to publish until every gate is
 * met. Before these commands the first production deploy could not satisfy the check that gated it.
 *
 * What these tests protect is the property that makes the console twins safe to add: each one calls the
 * same use-case the screen calls, so it inherits the same permission check, the same validation and the
 * same audit entry, and none of them can supply evidence the screen could not. `content:publish` in
 * particular cannot type an approver or a date — those arrive from the approved source file, and a draft
 * missing them is refused here exactly as it is anywhere else.
 */
final class GateClosingCommandsTest extends TestCase
{
    private const KEY = 'policy.privacy';

    private InMemoryContentRepository $content;
    private InMemoryEscalationRouteRepository $routes;
    private InMemoryOperationalAppointmentRepository $appointments;
    private InMemoryUserRepository $users;
    private RecordingAuditTrail $audit;
    private PublishContentCommand $publish;
    private RecordEscalationRouteCommand $record;
    private VerifyEscalationRouteCommand $verify;
    private AssignOperationalAppointmentCommand $assign;

    protected function setUp(): void
    {
        $this->content = new InMemoryContentRepository();
        $this->routes = new InMemoryEscalationRouteRepository();
        $this->appointments = new InMemoryOperationalAppointmentRepository();
        $this->users = new InMemoryUserRepository();
        $this->audit = new RecordingAuditTrail();

        $this->publish = new PublishContentCommand($this->users, $this->content);
        $this->record = new RecordEscalationRouteCommand(
            $this->users,
            $this->routes,
            new Validator(),
            new InlineTransaction(),
            $this->audit,
        );
        $this->verify = new VerifyEscalationRouteCommand(
            $this->users,
            $this->routes,
            new InlineTransaction(),
            $this->audit,
        );
        $this->assign = new AssignOperationalAppointmentCommand(
            $this->users,
            $this->appointments,
            new Validator(),
            new InlineTransaction(),
            $this->audit,
        );
    }

    public function testPublishRefusesWithoutTheConfirmationFlag(): void
    {
        $this->content->seed(ContentFactory::content(self::KEY));
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->publish, [self::KEY, '--actor=admin@example.test']);

        self::assertSame(1, $code, 'Publishing changes the public site, so it must not run without --yes.');
        self::assertNull($this->content->published(self::KEY, 'en'), 'Nothing may be published.');
    }

    public function testPublishCannotSupplyAnApprovalOfItsOwn(): void
    {
        // A draft straight out of `content:sync` before Legal has approved it.
        $this->content->seed(ContentFactory::content(self::KEY, ['approver' => null, 'approvedOn' => null]));
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->publish, [self::KEY, '--actor=admin@example.test', '--yes']);

        self::assertSame(1, $code, 'A page with no named approver is not publishable by any route.');
        self::assertNull(
            $this->content->published(self::KEY, 'en'),
            'The command must not fill in an approval it was not given.',
        );
    }

    public function testPublishRefusesAnEffectiveDateThatIsMissing(): void
    {
        $this->content->seed(ContentFactory::content(self::KEY, ['effectiveOn' => null]));
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->publish, [self::KEY, '--actor=admin@example.test', '--yes']);

        self::assertSame(1, $code, 'D-03 makes publication contingent on an effective date.');
        self::assertNull($this->content->published(self::KEY, 'en'));
    }

    public function testPublishPublishesAReadyDraftAndReportsItsApproval(): void
    {
        $this->content->seed(ContentFactory::content(self::KEY));
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code, $output] = $this->invoke($this->publish, [
            self::KEY,
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(0, $code);
        self::assertStringContainsString('Published: ' . self::KEY, $output);
        self::assertStringContainsString('Dawit Muluneh', $output, 'The report names the approver.');

        $live = $this->content->published(self::KEY, 'en');
        self::assertNotNull($live, 'The page is now answerable on the public site.');
        self::assertNotNull($live->publishedAtUtc);
        self::assertSame('Dawit Muluneh', $live->approver, 'The approval travels with the page.');
    }

    public function testPublishRefusesToGuessBetweenTwoDraftVersions(): void
    {
        $this->content->seed(ContentFactory::content(self::KEY, ['id' => 1, 'version' => '1.0']));
        $this->content->seed(ContentFactory::content(self::KEY, ['id' => 2, 'version' => '1.1']));
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->publish, [self::KEY, '--actor=admin@example.test', '--yes']);

        self::assertSame(1, $code, 'A clinical page must not go live by whichever version was found first.');
        self::assertNull($this->content->published(self::KEY, 'en'));

        [$named] = $this->invoke($this->publish, [
            self::KEY,
            '--version=1.1',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(0, $named, 'Naming the version resolves it, as the refusal says.');
        self::assertSame('1.1', $this->content->published(self::KEY, 'en')?->version);
    }

    public function testPublishRefusesAnActorThatDoesNotExist(): void
    {
        $this->content->seed(ContentFactory::content(self::KEY));

        [$code] = $this->invoke($this->publish, [self::KEY, '--actor=nobody@example.test', '--yes']);

        self::assertSame(1, $code);
        self::assertNull($this->content->published(self::KEY, 'en'));
    }

    public function testRecordRefusesWithoutTheConfirmationFlag(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->record, [
            'primary',
            '--label=On-call registrar',
            '--contact-name=Dr A. Bekele',
            '--contact-phone=+251911000000',
            '--actor=admin@example.test',
        ]);

        self::assertSame(1, $code);
        self::assertSame([], $this->routes->all(), 'A roster row is a claim about a real phone number.');
    }

    public function testRecordRefusesAnUnknownRouteKind(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->record, [
            'imaginary',
            '--label=Nowhere',
            '--contact-name=Dr A. Bekele',
            '--contact-phone=+251911000000',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(1, $code);
        self::assertSame([], $this->routes->all());
    }

    public function testRecordingARouteDoesNotVerifyIt(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->record, [
            'primary',
            '--label=On-call registrar',
            '--contact-name=Dr A. Bekele',
            '--contact-phone=+251911000000',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(0, $code);

        $routes = $this->routes->all();
        self::assertCount(1, $routes);
        self::assertNull(
            $routes[0]->verifiedAtUtc,
            'Recording is not verifying: a filled-in route that nobody called counts toward nothing.',
        );
    }

    public function testVerifyRefusesAnEmptyNote(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');
        $this->recordRoute();

        [$code] = $this->invoke($this->verify, ['primary', '--note=', '--actor=admin@example.test', '--yes']);

        self::assertSame(1, $code, 'The note is the evidence; "verified" with no statement is not evidence.');
        self::assertNull($this->routes->all()[0]->verifiedAtUtc);
    }

    public function testVerifyMarksTheRouteAndRecordsWhoClaimedIt(): void
    {
        $userId = $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');
        $this->recordRoute();

        [$code, $output] = $this->invoke($this->verify, [
            'primary',
            '--note=Dr A. Bekele rang the number on 6 Dec and reached the on-call registrar',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(0, $code);
        self::assertStringContainsString('Verified:', $output);

        $route = $this->routes->all()[0];
        self::assertNotNull($route->verifiedAtUtc, 'The gate reads this field, so it has to be set.');
        self::assertSame($userId, $route->verifiedByUserId, 'The gate reads a verifier, not a checkbox.');

        self::assertNotSame(
            [],
            $this->audit->entries(),
            'A verification that left no audit entry would be a claim with no trail.',
        );
    }

    public function testVerifyRefusesWhenNoRouteOfThatKindExists(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->verify, [
            'secondary',
            '--note=Checked by telephone',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(1, $code, 'There is nothing to verify, and the refusal names what to record first.');
    }

    public function testAssignNamesBothHalvesAndReportsTheCoverage(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code, $output] = $this->invoke($this->assign, [
            'operations_lead',
            '--holder=Dr A. Bekele',
            '--deputy=Dr M. Girma',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(0, $code);
        self::assertStringContainsString('Dr A. Bekele', $output);
        self::assertStringContainsString('Dr M. Girma', $output);
        self::assertStringContainsString('It is covered', $output);

        $saved = $this->appointments->all()['operations_lead'];
        self::assertSame('Dr A. Bekele', $saved['holder']);
        self::assertSame('Dr M. Girma', $saved['deputy']);
    }

    public function testAssignRefusesWhenTheDeputyIsTheHolder(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code] = $this->invoke($this->assign, [
            'operations_lead',
            '--holder=Dr A. Bekele',
            '--deputy=Dr A. Bekele',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(1, $code, 'One name on both lines is not cover.');
        self::assertNull(
            $this->appointments->all()['operations_lead']['holder'],
            'The refusal must leave the appointment exactly as it was.',
        );
    }

    public function testAssignRecordsAVacancyAndSaysItIsNotCovered(): void
    {
        $this->users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code, $output] = $this->invoke($this->assign, [
            'operations_lead',
            '--holder=Dr A. Bekele',
            '--actor=admin@example.test',
            '--yes',
        ]);

        self::assertSame(0, $code, 'A vacancy is a fact, and refusing to record it hides the gap.');
        self::assertStringContainsString('not covered yet', $output);
        self::assertStringContainsString('a holder AND a deputy', $output);
        self::assertNull($this->appointments->all()['operations_lead']['deputy']);
    }

    private function recordRoute(): void
    {
        $this->invoke($this->record, [
            'primary',
            '--label=On-call registrar',
            '--contact-name=Dr A. Bekele',
            '--contact-phone=+251911000000',
            '--actor=admin@example.test',
            '--yes',
        ]);
    }

    /**
     * Runs a command with stdout buffered.
     *
     * @param list<string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function invoke(Command $command, array $options): array
    {
        ob_start();

        try {
            $code = $command->execute($options);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$code, $output];
    }
}
