<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Command;
use App\Console\IssueResetTokenCommand;
use App\Console\RecordReceiptCommand;
use App\Console\ShowBookingCommand;
use App\Domain\Booking;
use App\Domain\BookingService;
use App\Domain\BookingStatus;
use App\Domain\NotificationChannel;
use App\Domain\NotificationTemplate;
use App\Domain\OutboundMessage;
use App\Domain\Role;
use App\Security\Auth;
use App\Security\PasswordHasher;
use App\Validation\Validator;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryBookingRepository;
use Tests\Support\InMemoryClinicCalendar;
use Tests\Support\InMemoryOutboxRepository;
use Tests\Support\InMemoryUserRepository;

/**
 * `booking:show`, `user:reset-token`, `outbox:receipt`.
 *
 * Two of these three write something an investigator will later rely on — a reset link, a delivery
 * receipt — so the refusals are the point: a receipt must not attach to a message this system never
 * sent, and a reset token must not reveal whether an address has an account.
 */
final class InspectionCommandsTest extends TestCase
{
    public function testShowRefusesWithoutAReference(): void
    {
        [$code] = $this->invoke(new ShowBookingCommand($this->service(new InMemoryBookingRepository())), []);

        self::assertSame(1, $code);
    }

    public function testShowRefusesAReferenceThatDoesNotExist(): void
    {
        [$code] = $this->invoke(new ShowBookingCommand($this->service(new InMemoryBookingRepository())), ['BK-NOPE']);

        self::assertSame(1, $code);
    }

    public function testShowPrintsTheBookingItFound(): void
    {
        $repository = new InMemoryBookingRepository();
        $repository->create(
            new Booking(
                reference: 'BK-0200',
                patientName: 'Test Patient',
                patientPhone: '+251911000000',
                service: 'follow_up',
                scheduledAtUtc: '2099-12-02 10:00:00',
                notes: null,
                status: BookingStatus::Requested,
                createdAtUtc: '2026-11-28 09:00:00',
            ),
            '2099-12-02 10:00:00',
        );

        [$code, $output] = $this->invoke(new ShowBookingCommand($this->service($repository)), ['BK-0200']);

        self::assertSame(0, $code);
        self::assertStringContainsString('BK-0200', $output);
        self::assertStringContainsString('follow_up', $output);
        self::assertStringContainsString('requested', $output);
    }

    public function testResetTokenRefusesWithoutAnEmail(): void
    {
        [$code] = $this->invoke(new IssueResetTokenCommand($this->auth(new InMemoryUserRepository())), []);

        self::assertSame(1, $code);
    }

    public function testResetTokenIssuesALinkForAnActiveUser(): void
    {
        $users = new InMemoryUserRepository();
        $users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code, $output] = $this->invoke(new IssueResetTokenCommand($this->auth($users)), ['admin@example.test']);

        self::assertSame(0, $code);
        self::assertStringContainsString('/password/reset/', $output);
    }

    public function testResetTokenGivesTheSameAnswerForAnUnknownAddress(): void
    {
        [$code] = $this->invoke(
            new IssueResetTokenCommand($this->auth(new InMemoryUserRepository())),
            ['nobody@example.test'],
        );

        self::assertSame(1, $code);
    }

    public function testReceiptRefusesWithoutAProviderId(): void
    {
        [$code] = $this->invoke(new RecordReceiptCommand(new InMemoryOutboxRepository()), []);

        self::assertSame(1, $code);
    }

    public function testReceiptRefusesATimestampItCannotTrust(): void
    {
        $outbox = new InMemoryOutboxRepository();

        [$code] = $this->invoke(new RecordReceiptCommand($outbox), ['PROV-1', '--at=3pm']);

        self::assertSame(1, $code);
    }

    public function testReceiptRefusesAnIdThisSystemNeverHandedOver(): void
    {
        $outbox = new InMemoryOutboxRepository();

        [$code] = $this->invoke(new RecordReceiptCommand($outbox), ['PROV-UNKNOWN']);

        self::assertSame(
            1,
            $code,
            'A receipt for an unknown id was accepted, so a typo could mark an unrelated message delivered.',
        );
    }

    public function testReceiptRecordsDeliveryForAMessageThatWasSent(): void
    {
        $outbox = new InMemoryOutboxRepository();
        $id = $outbox->enqueue(new OutboundMessage(
            channel: NotificationChannel::Sms,
            template: NotificationTemplate::BookingConfirmed,
            recipient: '+251911223344',
            payload: ['body' => 'x'],
        ));
        $outbox->markSent($id, 'PROV-42');

        [$code, $output] = $this->invoke(
            new RecordReceiptCommand($outbox),
            ['PROV-42', '--at="2026-11-29 08:00:00"'],
        );

        self::assertSame(0, $code);
        self::assertStringContainsString('Delivery recorded against PROV-42', $output);
        self::assertSame('2026-11-29 08:00:00', $outbox->deliveredAtOf($id));
    }

    private function service(InMemoryBookingRepository $repository): BookingService
    {
        return new BookingService(
            $repository,
            new Validator(),
            new DateTimeZone('UTC'),
            new InMemoryClinicCalendar(),
        );
    }

    private function auth(InMemoryUserRepository $users): Auth
    {
        return new Auth($users, new PasswordHasher());
    }

    /**
     * @param array<int, string> $options
     * @return array{0: int, 1: string}
     */
    private function invoke(Command $command, array $options): array
    {
        ob_start();

        try {
            $code = $command->execute($options);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$code, $output];
    }
}
