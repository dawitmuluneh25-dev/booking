<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\ChangeBookingStatusCommand;
use App\Domain\Booking;
use App\Domain\BookingService;
use App\Domain\BookingStatus;
use App\Validation\Validator;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryBookingRepository;
use Tests\Support\InMemoryClinicCalendar;

/**
 * `booking:confirm|cancel|complete` through the console.
 *
 * The interesting property is not that a booking changes status — the service already had tests for
 * that. It is that the console passes the right arguments: that `--actor=someone` is not mistaken
 * for the booking reference, and that a missing reference is refused before anything is written.
 */
final class ChangeBookingStatusCommandTest extends TestCase
{
    private InMemoryBookingRepository $repository;
    private BookingService $service;
    private int $slot = 0;

    protected function setUp(): void
    {
        $this->repository = new InMemoryBookingRepository();
        $this->service = new BookingService(
            $this->repository,
            new Validator(),
            new DateTimeZone('UTC'),
            new InMemoryClinicCalendar(),
        );
    }

    public function testItRefusesWithoutAReference(): void
    {
        $command = new ChangeBookingStatusCommand($this->service, 'confirm');

        // The usage line goes to STDERR, which this harness cannot capture, so the assertion is
        // the exit code: a cron wrapper and an operator both act on that, and neither reads stdout
        // to decide whether the command refused.
        [$code] = $this->invoke($command, []);

        self::assertSame(1, $code);
    }

    public function testItDoesNotTreatAFlagValueAsTheReference(): void
    {
        $command = new ChangeBookingStatusCommand($this->service, 'confirm');

        [$code] = $this->invoke($command, ['--actor=admin@example.test']);

        self::assertSame(1, $code, 'A flag was read as the subject, so the usage guard never fired.');
    }

    public function testItRefusesAReferenceThatDoesNotExist(): void
    {
        $command = new ChangeBookingStatusCommand($this->service, 'confirm');

        [$code] = $this->invoke($command, ['BK-NOPE']);

        self::assertSame(1, $code);
    }

    public function testItConfirmsABookingAndReportsTheNewStatus(): void
    {
        $this->seed('BK-0001', BookingStatus::Requested);

        $command = new ChangeBookingStatusCommand($this->service, 'confirm');

        [$code, $output] = $this->invoke($command, ['BK-0001', '--actor=admin@example.test']);

        self::assertSame(0, $code);
        self::assertStringContainsString('BK-0001', $output);
        self::assertStringContainsString('confirmed', $output);
        self::assertSame(BookingStatus::Confirmed, $this->repository->findByReference('BK-0001')?->status);
    }

    public function testOnlyCancellationSaysTheSlotWasReleased(): void
    {
        $this->seed('BK-0002', BookingStatus::Requested);
        $this->seed('BK-0003', BookingStatus::Requested);

        $cancel = new ChangeBookingStatusCommand($this->service, 'cancel');
        [, $cancelOutput] = $this->invoke($cancel, ['BK-0002', '--reason=patient asked']);

        $confirm = new ChangeBookingStatusCommand($this->service, 'confirm');
        [, $confirmOutput] = $this->invoke($confirm, ['BK-0003']);

        self::assertStringContainsString('slot released', $cancelOutput);
        self::assertStringNotContainsString('slot released', $confirmOutput);
    }

    private function seed(string $reference, BookingStatus $status): void
    {
        // Each seeded booking gets its own slot: the in-memory repository keys slots by start time
        // and treats a repeat as "that time was just taken", which is correct behaviour and would
        // otherwise turn a seeding bug into an exception in the middle of an unrelated assertion.
        $scheduledAtUtc = sprintf('2026-12-%02d 09:00:00', 1 + $this->slot++);

        $this->repository->create(
            new Booking(
                reference: $reference,
                patientName: 'Test Patient',
                patientPhone: '+251911000000',
                service: 'consultation',
                scheduledAtUtc: $scheduledAtUtc,
                notes: null,
                status: $status,
                createdAtUtc: '2026-11-28 09:00:00',
            ),
            $scheduledAtUtc,
        );
    }

    /**
     * @param array<int, string> $options
     * @return array{0: int, 1: string}
     */
    private function invoke(ChangeBookingStatusCommand $command, array $options): array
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
