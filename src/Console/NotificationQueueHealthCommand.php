<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\NotificationQueueRepository;
use App\Notifications\QueueHealth;
use Closure;

/**
 * `notify:queue-health` — report whether the outbox is being drained (D-09's other half).
 *
 * Exit 1 when it is not. A pending row is not a problem; a pending row that is a day old is a
 * schedule nobody is running, and the difference is invisible from every other screen.
 */
final class NotificationQueueHealthCommand implements Command
{
    /**
     * @param (Closure(): string)|null $now A test time source, not a service dependency.
     */
    public function __construct(
        private readonly NotificationQueueRepository $queue,
        private readonly ?Closure $now = null,
    ) {
    }

    public function execute(array $options): int
    {
        $snapshot = $this->queue->snapshot();

        $health = QueueHealth::assess(
            $snapshot['pending'],
            $snapshot['oldestPending'],
            $snapshot['failed'],
            $snapshot['lastSent'],
            ($this->now ?? static fn (): string => gmdate('Y-m-d H:i:s'))(),
        );

        printf("pending     : %d\n", (int) $health['pending']);
        printf("oldest      : %s\n", $health['oldest_hours'] === null
            ? '(nothing queued)'
            : sprintf('%.1f hours', $health['oldest_hours']));
        printf("failed      : %d\n", $health['failed']);
        printf("last sent   : %s\n", $health['last_sent'] ?? '(never)');
        printf("state       : %s\n", strtoupper($health['state']));
        echo PHP_EOL;

        foreach ($health['reasons'] as $reason) {
            echo '  - ' . $reason . PHP_EOL;
        }

        if ($health['state'] === QueueHealth::OK) {
            echo 'The queue has drained before and nothing is waiting longer than 24 hours.' . PHP_EOL;
        }

        return $health['state'] === QueueHealth::OK ? 0 : 1;
    }
}
