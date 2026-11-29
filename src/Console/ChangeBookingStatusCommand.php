<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\BookingService;
use Throwable;

/**
 * `booking:confirm`, `booking:cancel`, `booking:complete`.
 *
 * One class for the three verbs because they are one operation with three destinations, and the
 * parts that could be got wrong are shared: which argument is the reference, what the actor
 * defaults to, and what a failure prints. Three copies of that parsing is how one of them ends up
 * treating `--actor=someone` as the reference.
 */
final class ChangeBookingStatusCommand implements Command
{
    /** @param string $action One of confirm, cancel, complete. */
    public function __construct(
        private readonly BookingService $bookings,
        private readonly string $action,
    ) {
    }

    public function execute(array $options): int
    {
        $reference = Arguments::first($options);
        $actor = 'cli';
        $reason = null;

        foreach ($options as $option) {
            if (str_starts_with($option, '--actor=')) {
                $actor = substr($option, 8);
            }
            if (str_starts_with($option, '--reason=')) {
                $reason = substr($option, 9);
            }
        }

        if ($reference === '') {
            fwrite(STDERR, "Usage: booking:{$this->action} <reference>\n");

            return 1;
        }

        try {
            $booking = match ($this->action) {
                'confirm' => $this->bookings->confirm($reference, $actor),
                'cancel' => $this->bookings->cancel($reference, $actor, $reason),
                'complete' => $this->bookings->complete($reference, $actor),
            };
        } catch (Throwable $exception) {
            // The service's message is the diagnosis: "no booking with reference BK-..." is more
            // use to an operator than a stack trace, and the exit code carries the verdict.
            fwrite(STDERR, $exception->getMessage() . PHP_EOL);

            return 1;
        }

        printf("%s  →  %s\n", $booking->reference, $booking->status->value);

        if ($this->action === 'cancel') {
            // The only one of the three that frees a slot, and the only one an operator needs to
            // be told about: a cancellation that did not release the slot is a booking that cannot
            // be re-sold.
            echo "slot released\n";
        }

        return 0;
    }
}
