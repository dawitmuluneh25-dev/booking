<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\BookingService;
use Throwable;

/**
 * `bookings:list` — the next twenty bookings.
 *
 * Read-only, but it reads clinical appointments: a failure has to say so and exit non-zero rather
 * than print an empty list, because "no upcoming bookings" and "the database was unreachable" look
 * identical to an operator glancing at the output.
 */
final class ListBookingsCommand implements Command
{
    public function __construct(private readonly BookingService $bookings)
    {
    }

    public function execute(array $options): int
    {
        try {
            $bookings = $this->bookings->upcoming(20);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Cannot read bookings: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if ($bookings === []) {
            echo "No upcoming bookings.\n";

            return 0;
        }

        foreach ($bookings as $booking) {
            printf(
                "%s  %s  %-12s %s\n",
                $booking->reference,
                $booking->scheduledAtUtc,
                $booking->service,
                $booking->patientName,
            );
        }

        return 0;
    }
}
