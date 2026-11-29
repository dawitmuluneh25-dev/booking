<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\ListBookingsCommand;
use App\Console\ListOutboxCommand;
use App\Console\ListUsersCommand;
use App\Domain\Booking;
use App\Domain\BookingService;
use App\Domain\BookingStatus;
use App\Domain\NotificationChannel;
use App\Domain\NotificationTemplate;
use App\Domain\OutboundMessage;
use App\Domain\Role;
use App\Validation\Validator;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryBookingRepository;
use Tests\Support\InMemoryClinicCalendar;
use Tests\Support\InMemoryOutboxRepository;
use Tests\Support\InMemoryUserRepository;

/**
 * The three listing commands that were still arms of the console switch.
 *
 * A listing is the easiest kind of command to get wrong without noticing, because every mistake
 * looks like data: an empty table for a database that was unreachable, a recipient column that
 * prints a phone number in full. So the assertions here are about what the output must *not* say.
 */
final class ListingCommandsTest extends TestCase
{
    public function testAnEmptyBookingListSaysSoRatherThanNothing(): void
    {
        $command = new ListBookingsCommand($this->bookingService(new InMemoryBookingRepository()));

        [$code, $output] = $this->invoke($command);

        self::assertSame(0, $code);
        self::assertStringContainsString('No upcoming bookings.', $output);
    }

    public function testABookingIsListedByReferenceAndService(): void
    {
        $repository = new InMemoryBookingRepository();
        $repository->create(
            new Booking(
                reference: 'BK-0100',
                patientName: 'Test Patient',
                patientPhone: '+251911000000',
                service: 'consultation',
                scheduledAtUtc: '2099-12-01 09:00:00',
                notes: null,
                status: BookingStatus::Requested,
                createdAtUtc: '2026-11-28 09:00:00',
            ),
            '2099-12-01 09:00:00',
        );

        [$code, $output] = $this->invoke(new ListBookingsCommand($this->bookingService($repository)));

        self::assertSame(0, $code);
        self::assertStringContainsString('BK-0100', $output);
        self::assertStringContainsString('consultation', $output);
    }

    public function testAnEmptyUserListExplainsHowToCreateTheFirstOne(): void
    {
        [$code, $output] = $this->invoke(new ListUsersCommand(new InMemoryUserRepository()));

        self::assertSame(0, $code);
        self::assertStringContainsString('user:create', $output);
    }

    public function testAUserIsListedWithRoleAndState(): void
    {
        $users = new InMemoryUserRepository();
        $users->seed('admin@example.test', 'Admin', Role::Admin, 'hash');

        [$code, $output] = $this->invoke(new ListUsersCommand($users));

        self::assertSame(0, $code);
        self::assertStringContainsString('admin@example.test', $output);
        self::assertStringContainsString('admin', $output);
        self::assertStringContainsString('active', $output);
    }

    public function testTheOutboxTruncatesRecipientsRatherThanPrintingThem(): void
    {
        $outbox = new InMemoryOutboxRepository();
        $outbox->enqueue(new OutboundMessage(
            channel: NotificationChannel::Sms,
            template: NotificationTemplate::BookingConfirmed,
            recipient: '+251911223344',
            payload: ['body' => 'x'],
        ));

        [$code, $output] = $this->invoke(new ListOutboxCommand($outbox));

        self::assertSame(0, $code);
        self::assertStringContainsString('***344', $output, 'The last three digits identify a message.');
        self::assertStringNotContainsString('+251911223344', $output, 'A full number reached the terminal.');
        self::assertStringNotContainsString('25191122', $output, 'A usable part of the number reached the terminal.');
    }

    public function testAnEmptyOutboxSaysSo(): void
    {
        [$code, $output] = $this->invoke(new ListOutboxCommand(new InMemoryOutboxRepository()));

        self::assertSame(0, $code);
        self::assertStringContainsString('Outbox is empty.', $output);
    }

    private function bookingService(InMemoryBookingRepository $repository): BookingService
    {
        return new BookingService(
            $repository,
            new Validator(),
            new DateTimeZone('UTC'),
            new InMemoryClinicCalendar(),
        );
    }

    /**
     * @return array{0: int, 1: string}
     */
    private function invoke(\App\Console\Command $command): array
    {
        ob_start();

        try {
            $code = $command->execute([]);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$code, $output];
    }
}
