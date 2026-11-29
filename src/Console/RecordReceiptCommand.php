<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\OutboxRepository;
use Throwable;

/**
 * `outbox:receipt <provider-message-id> [--at="YYYY-MM-DD HH:MM:SS"]`
 *
 * Records that the provider reported delivery. It sends nothing.
 *
 * The rule worth keeping is the refusal: a receipt is accepted only for a message this system
 * actually handed over. Without that, a mistyped id would mark some unrelated row delivered, and
 * the delivery record is what an operator uses to decide whether a patient was ever told about an
 * appointment.
 */
final class RecordReceiptCommand implements Command
{
    public function __construct(private readonly OutboxRepository $outbox)
    {
    }

    public function execute(array $options): int
    {
        $positional = array_values(array_filter(
            $options,
            static fn (string $option): bool => !str_starts_with($option, '--'),
        ));

        $providerMessageId = trim($positional[0] ?? '');

        if ($providerMessageId === '') {
            fwrite(STDERR, "Usage: outbox:receipt <provider-message-id> [--at=\"YYYY-MM-DD HH:MM:SS\"]\n");

            return 1;
        }

        $at = gmdate('Y-m-d H:i:s');

        foreach ($options as $option) {
            if (str_starts_with($option, '--at=')) {
                $at = trim(substr($option, 5), " \"'");
            }
        }

        // Checked before the write, not after: a receipt dated "yesterday" or "3pm" would be stored
        // as whatever the database makes of it, and a delivery timestamp is evidence.
        if (preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $at) !== 1) {
            fwrite(STDERR, "The --at value must be a UTC timestamp like \"2026-11-13 09:00:00\".\n");

            return 1;
        }

        try {
            $recorded = $this->outbox->markDelivered($providerMessageId, $at);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Cannot record the receipt: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if (!$recorded) {
            fwrite(STDERR, sprintf(
                "No sent message carries the provider id %s. A receipt is only recorded for a message "
                    . "this system handed over; check the id against the provider's log.\n",
                $providerMessageId,
            ));

            return 1;
        }

        echo "Delivery recorded against {$providerMessageId} at {$at} (UTC).\n";

        return 0;
    }
}
