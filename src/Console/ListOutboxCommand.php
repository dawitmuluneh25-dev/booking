<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\OutboxRepository;
use Throwable;

/**
 * `outbox:list` — the messages this system has queued, and whether they left.
 *
 * Recipients are truncated to their last three characters. The outbox is the one console listing
 * that would otherwise print hundreds of patient phone numbers into a terminal, a scrollback
 * buffer, and whatever an operator pastes into a support ticket. Three digits are enough to match a
 * message against a complaint and not enough to contact anybody.
 *
 * A missing delivery receipt prints "unknown" rather than a blank: no receipt is a fact, and a
 * blank cell reads as a column that failed to print.
 */
final class ListOutboxCommand implements Command
{
    public function __construct(private readonly OutboxRepository $outbox)
    {
    }

    public function execute(array $options): int
    {
        try {
            $messages = $this->outbox->recent(20);
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Cannot read the outbox: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if ($messages === []) {
            echo "Outbox is empty.\n";

            return 0;
        }

        printf(
            "%-4s %-22s %-8s %-9s %-8s %-19s %s\n",
            'ID',
            'TEMPLATE',
            'CHANNEL',
            'STATUS',
            'ATTEMPTS',
            'DELIVERED',
            'RECIPIENT',
        );

        foreach ($messages as $message) {
            printf(
                "%-4d %-22s %-8s %-9s %-8d %-19s %s\n",
                $message->id,
                $message->template->value,
                $message->channel->value,
                $message->status->value,
                $message->attempts,
                $message->deliveredAt ?? 'unknown',
                '***' . substr($message->recipient, -3),
            );
        }

        return 0;
    }
}
