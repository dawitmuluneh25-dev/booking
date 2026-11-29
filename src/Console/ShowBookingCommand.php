<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\BookingService;
use Throwable;

/**
 * `booking:show <reference>` — one booking, in full.
 *
 * This prints a patient's name and phone number to a terminal, so a reference that does not exist
 * has to be a distinct outcome from a reference that does. Both exit non-zero, but the message says
 * which: "no booking with reference X" is a fact about the database, and a failed read is a fact
 * about the connection.
 */
final class ShowBookingCommand implements Command
{
    public function __construct(private readonly BookingService $bookings)
    {
    }

    public function execute(array $options): int
    {
        $reference = Arguments::first($options);

        if ($reference === '') {
            fwrite(STDERR, "Usage: booking:show <reference>\n");

            return 1;
        }

        try {
            $booking = $this->bookings->find($reference);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Cannot read booking: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if ($booking === null) {
            fwrite(STDERR, "No booking with reference {$reference}.\n");

            return 1;
        }

        printf("reference : %s\n", $booking->reference);
        printf("status    : %s\n", $booking->status->value);
        printf("when (UTC): %s\n", $booking->scheduledAtUtc);
        printf("service   : %s\n", $booking->service);
        printf("name      : %s\n", $booking->patientName);
        printf("phone     : %s\n", $booking->patientPhone);

        return 0;
    }
}
