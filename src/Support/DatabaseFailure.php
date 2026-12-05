<?php

declare(strict_types=1);

namespace App\Support;

use Throwable;

/**
 * One line of a database failure, fit to print in a command's output.
 *
 * HI-01 was not "the gate crashed" — a deploy script treats a non-zero exit as a refusal, so the gate
 * failing closed was correct. It was that the *reason* arrived as a PHP stack trace with the absolute
 * paths of the installation, which is unreadable to the operator holding the panel and is a disclosure
 * of the filesystem to anyone who can trigger it. The gate now says "no connection, here is the
 * driver's first line" instead.
 *
 * Only the first line is kept. PDO appends the statement and a backtrace to some failures, and a
 * message that grows with the length of the query is a message nobody finishes reading. The result is
 * bounded as well, because a driver on a badly configured network can produce a paragraph.
 *
 * The password is not in any of this: `Connection` builds a DSN without one and passes the secret to
 * the constructor, so a driver message can name the host, the port and the user — never the secret.
 */
final class DatabaseFailure
{
    /** Long enough for a hostname and a driver sentence; short enough to fit one terminal line. */
    private const LIMIT = 200;

    public static function summarise(Throwable $failure): string
    {
        $message = $failure->getMessage();
        $newline = strpos($message, "\n");

        if ($newline !== false) {
            $message = substr($message, 0, $newline);
        }

        $collapsed = preg_replace('/\s+/', ' ', $message) ?? '';
        $collapsed = trim($collapsed);

        if ($collapsed === '') {
            return 'the driver reported no reason';
        }

        if (mb_strlen($collapsed) > self::LIMIT) {
            return mb_substr($collapsed, 0, self::LIMIT) . '…';
        }

        return $collapsed;
    }
}
