<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\DispatchRunRepository;
use App\Notifications\DispatchLiveness;
use Closure;
use Throwable;

/**
 * `notify:dispatch-check [--interval=N]` — report whether the dispatcher has run at all, and recently.
 *
 * `notify:queue-health` reads the queue and can only report a missing schedule once something is
 * queueing in it. This reads the record the dispatcher writes about itself, so an empty queue on a
 * host with no cron entry is reported as a missing schedule rather than as a quiet one.
 */
final class NotificationDispatchCheckCommand implements Command
{
    /**
     * @param (Closure(): string)|null $now A test time source, not a service dependency.
     */
    public function __construct(
        private readonly DispatchRunRepository $runs,
        private readonly ?Closure $now = null,
    ) {
    }

    public function execute(array $options): int
    {
        $interval = DispatchLiveness::DEFAULT_INTERVAL_MINUTES;

        foreach ($options as $option) {
            if (str_starts_with($option, '--interval=')) {
                $interval = max(1, min((int) substr($option, 11), 1440));
            }
        }

        try {
            $lastRun = $this->runs->lastRun();
        } catch (Throwable $exception) {
            printf("UNKNOWN: the dispatch ledger could not be read: %s\n", $exception->getMessage());

            return 1;
        }

        $liveness = DispatchLiveness::assess(
            $lastRun?->finishedAtUtc,
            ($this->now ?? static fn (): string => gmdate('Y-m-d H:i:s'))(),
            $interval,
        );

        printf("schedule    : every %d minutes (two missed intervals is late)\n", $interval);
        printf(
            "last run    : %s\n",
            $lastRun === null
                ? '(never)'
                : sprintf('%s on %s', $lastRun->finishedAtUtc, $lastRun->host),
        );
        $counts = $lastRun === null
            ? ['claimed' => 0, 'sent' => 0, 'retrying' => 0, 'dead' => 0]
            : [
                'claimed' => $lastRun->claimed,
                'sent' => $lastRun->sent,
                'retrying' => $lastRun->retrying,
                'dead' => $lastRun->dead,
            ];

        printf(
            "that run    : %d claimed, %d sent, %d retrying, %d dead\n",
            $counts['claimed'],
            $counts['sent'],
            $counts['retrying'],
            $counts['dead'],
        );
        printf(
            "age         : %s\n",
            $liveness['age_minutes'] === null
                ? '(no run to measure)'
                : sprintf('%.1f minutes', $liveness['age_minutes']),
        );
        echo PHP_EOL;

        if ($liveness['state'] === DispatchLiveness::OK) {
            echo 'OK: the dispatcher is running.' . PHP_EOL;

            return 0;
        }

        printf("%s:\n", strtoupper($liveness['state']));

        foreach ($liveness['reasons'] as $reason) {
            echo '  ' . $reason . PHP_EOL;
        }

        return 1;
    }
}
