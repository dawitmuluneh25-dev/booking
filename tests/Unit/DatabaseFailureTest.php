<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\DatabaseFailure;
use PDOException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * HI-01's other half: the sentence the gate prints instead of a stack trace.
 *
 * The failure that started this was an uncaught `PDOException` in `release:gates` — exit 255, the
 * absolute paths of the installation, and no gate reported. Catching it is the fix; making the reason
 * readable is the point. A driver message can run to a paragraph and can carry a backtrace, and a
 * message that long is not read during an incident.
 */
final class DatabaseFailureTest extends TestCase
{
    public function testKeepsTheDriversFirstLineAndNothingElse(): void
    {
        $failure = new PDOException(
            "SQLSTATE[HY000] [2002] Connection refused\n"
            . '#0 /home/hakimevx/booking/src/Database/Connection.php(59): PDO->__construct()'
        );

        $summary = DatabaseFailure::summarise($failure);

        self::assertSame('SQLSTATE[HY000] [2002] Connection refused', $summary);
        self::assertStringNotContainsString('/home/hakimevx', $summary, 'a failure must not disclose the filesystem');
        self::assertStringNotContainsString('#0', $summary);
    }

    /** A driver that pads its message with runs of spaces still gets one readable line. */
    public function testCollapsesWhitespaceSoTheLineStaysOneLine(): void
    {
        $summary = DatabaseFailure::summarise(
            new RuntimeException("SQLSTATE[HY000] [2002]   Connection\trefused by host\nfollowed by a second line"),
        );

        self::assertSame('SQLSTATE[HY000] [2002] Connection refused by host', $summary);
    }

    public function testBoundsTheLengthOfAMessageThatIsAParagraph(): void
    {
        $summary = DatabaseFailure::summarise(new RuntimeException(str_repeat('a', 900)));

        self::assertLessThanOrEqual(201, mb_strlen($summary), '200 characters plus the ellipsis');
        self::assertStringEndsWith('…', $summary, 'a truncated message has to look truncated');
    }

    public function testSaysSoWhenTheDriverGivesNoReason(): void
    {
        self::assertSame('the driver reported no reason', DatabaseFailure::summarise(new RuntimeException('')));
        self::assertSame('the driver reported no reason', DatabaseFailure::summarise(new RuntimeException("  \n ")));
    }
}
