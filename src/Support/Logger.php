<?php

declare(strict_types=1);

namespace App\Support;

use RuntimeException;

/**
 * Append-only JSON-lines logger. One file per day, outside the web root.
 */
final class Logger
{
    /**
     * Severity order, lowest first. Only `info` and `error` are emitted today; the rest of the scale
     * exists so that `LOG_LEVEL` means the same thing it means everywhere else, and so that adding a
     * level later does not require deciding the comparison again.
     *
     * @var array<string, int>
     */
    private const RANKS = [
        'debug' => 10,
        'info' => 20,
        'notice' => 30,
        'warning' => 40,
        'error' => 50,
        'critical' => 60,
        'alert' => 70,
        'emergency' => 80,
    ];

    /**
     * The correlation id for this request or console run.
     *
     * Set once, by the composition root or the kernel, and copied into every record. It used to be
     * passed to the audit trail only, which meant a 500 could be found in the log and its cause
     * could not be joined to the audit row that named the same request — the two records that exist
     * to explain each other were the two that could not be matched.
     */
    private ?string $requestId = null;

    /** Records below this rank are not written. */
    private readonly int $minimumRank;

    /**
     * `$minimumLevel` is `LOG_LEVEL` as `Config` resolved it.
     *
     * It used to be read by `Config::logLevel()` and consulted by nothing: every record was written
     * at every setting, so a host that had set `LOG_LEVEL=warning` to reduce the patient data
     * landing in `var/logs` had reduced nothing. A control that reads as protection and is not is
     * worse than no control, because it stops anyone from asking.
     *
     * An unrecognised level falls back to `debug` — the permissive direction. Losing an error
     * record because of a typo in an environment file is the failure worth avoiding.
     */
    public function __construct(
        private readonly string $directory,
        string $minimumLevel = 'debug',
    ) {
        $this->minimumRank = self::threshold($minimumLevel);
    }

    public function withRequestId(string $requestId): void
    {
        $this->requestId = $requestId;
    }

    /** @param array<string, mixed> $context */
    public function info(string $message, array $context = []): void
    {
        $this->write('info', $message, $context);
    }

    /** @param array<string, mixed> $context */
    public function error(string $message, array $context = []): void
    {
        $this->write('error', $message, $context);
    }

    /**
     * The configured threshold, resolved permissively: an unset or unrecognised setting must not
     * hide records, so it becomes the lowest rank rather than the highest.
     */
    private static function threshold(string $level): int
    {
        return self::RANKS[strtolower(trim($level))] ?? self::RANKS['debug'];
    }

    /**
     * A record's rank, resolved permissively in the other direction: a level this class does not
     * know about is treated as the most severe, so it is never silently dropped.
     */
    private static function severity(string $level): int
    {
        return self::RANKS[strtolower(trim($level))] ?? self::RANKS['emergency'];
    }

    /** @param array<string, mixed> $context */
    private function write(string $level, string $message, array $context): void
    {
        if (self::severity($level) < $this->minimumRank) {
            return;
        }

        $record = [
            'ts' => (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.vP'),
            'level' => $level,
            'message' => $message,
            'context' => $context,
        ];

        if ($this->requestId !== null) {
            $record['request_id'] = $this->requestId;
        }

        $line = json_encode($record, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        if ($line === false) {
            $line = '{"level":"error","message":"log encoding failed"}';
        }

        // 0750, not 0775. A log line on this application can carry a patient reference, an email
        // address and the reason a request was refused; group-writable is not the risk, world-
        // readable is, and 0775 made the directory both.
        if (!is_dir($this->directory) && !mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Log directory is not writable.');
        }

        $file = $this->directory . DIRECTORY_SEPARATOR . 'app-' . gmdate('Y-m-d') . '.log';

        // `chmod` after the first write, because the file is created by the write. Doing it only
        // when the file did not exist keeps the syscall off every line of every request.
        $created = !is_file($file);

        file_put_contents($file, $line . PHP_EOL, FILE_APPEND | LOCK_EX);

        if ($created) {
            @chmod($file, 0640);
        }
    }
}
