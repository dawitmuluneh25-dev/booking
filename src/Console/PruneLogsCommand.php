<?php

declare(strict_types=1);

namespace App\Console;

use App\Support\LogReader;

/**
 * `logs:prune [--days=N] [--dry-run]`
 *
 * `--dry-run` walks the same directory with the same cutoff and reports what it would delete. It
 * does not call the reader's `prune()` with a flag, because a dry run that shares the deleting code
 * path is only dry by convention.
 */
final class PruneLogsCommand implements Command
{
    private const DEFAULT_DAYS = 30;

    public function __construct(
        private readonly LogReader $reader,
        private readonly string $logDirectory,
    ) {
    }

    public function execute(array $options): int
    {
        $days = self::DEFAULT_DAYS;

        foreach ($options as $option) {
            if (preg_match('/^--days=(\d+)$/', $option, $matches) === 1) {
                // Clamped at 1: `--days=0` would otherwise delete today's log, which is the one an
                // operator is most likely to be reading while they run this.
                $days = max(1, (int) $matches[1]);
            }
        }

        if (in_array('--dry-run', $options, true)) {
            $cutoff = time() - ($days * 86400);
            $kept = 0;
            $removed = 0;

            foreach (glob($this->logDirectory . DIRECTORY_SEPARATOR . 'app-*.log') ?: [] as $file) {
                $modified = filemtime($file);

                if ($modified !== false && $modified < $cutoff) {
                    echo 'would remove ' . $file . PHP_EOL;
                    $removed++;
                } else {
                    $kept++;
                }
            }

            echo $removed . ' file(s) older than ' . $days . ' days, ' . $kept . ' kept.' . PHP_EOL;

            return 0;
        }

        $result = $this->reader->prune($days);

        echo 'removed ' . $result['removed'] . ' file(s) older than ' . $days . ' days, '
            . $result['kept'] . ' kept.' . PHP_EOL;

        return 0;
    }
}
