<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\ReleaseGateFactsCollector;
use App\Domain\RestoreDrillRepository;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;

/**
 * The property HI-01 was fixed for, asserted instead of remembered.
 *
 * `release:gates` used to die on an unreachable database with exit 255, a stack trace and the absolute
 * paths of the installation. The fix — catch the connection attempt, report every row as un-assessed —
 * was verified by running it against a stopped MySQL and reading the terminal, which is why it lived in a
 * 310-line free function nobody could test (HI-03).
 *
 * These two tests are what the extraction bought: a dead host is now a constructor argument.
 */
final class ReleaseGateFactsCollectorTest extends TestCase
{
    private const REFUSED = 'SQLSTATE[HY000] [2002] No connection could be made because the target machine'
        . ' actively refused it';

    public function testADeadDatabaseProducesFactsRatherThanACrash(): void
    {
        $facts = $this->collectorWithDeadDatabase()->collect();

        self::assertNotNull(
            $facts->databaseUnavailable,
            'A host that could not connect has to be a fact the report can render, not an exception.',
        );
        self::assertStringContainsString(
            'actively refused it',
            (string) $facts->databaseUnavailable,
            'The driver\'s first line is what tells the operator which failure this is.',
        );
    }

    public function testTheRowsThatWereNeverReadAreNamedRatherThanCountedAsZero(): void
    {
        $facts = $this->collectorWithDeadDatabase()->collect();

        // "0 of 5 routes verified" would be a claim about the routes. The truth is that nobody read them,
        // and `ReleaseGates` turns a schema gap into "cannot be assessed" for exactly that reason.
        self::assertContains('published_content', $facts->schemaGaps);
        self::assertContains('escalation_routes', $facts->schemaGaps);
        self::assertContains('operational_appointments', $facts->schemaGaps);

        self::assertSame(
            0,
            $facts->escalationRoutesVerified,
            'Nothing may be reported as verified when nothing was read.',
        );
        self::assertSame(0, $facts->policyPagesPublished);
    }

    public function testTheGatesThatReadFilesStillAnswer(): void
    {
        $facts = $this->collectorWithDeadDatabase()->collect();

        // The whole point of separating the two: a host with no database can still say what the retention
        // record and the credential register hold, because those are files on disk.
        self::assertNotSame(
            '',
            $facts->retentionValidationDetail,
            'The retention record is a file, so a dead connection cannot silence it.',
        );
        self::assertNotSame(
            '',
            $facts->stagingAcceptanceDetail,
            'The staging acceptance record is a file too.',
        );
    }

    /**
     * A collector whose every database access fails.
     *
     * The drills repository is a closure for the same reason the connection is: a repository is built from
     * a PDO, so constructing one here would throw on the line that builds it rather than inside the
     * collector's own `try` — which is precisely the mistake this test would then fail to catch.
     */
    private function collectorWithDeadDatabase(): ReleaseGateFactsCollector
    {
        $connection = static function (): PDO {
            throw new PDOException(self::REFUSED);
        };

        $drills = static function (): RestoreDrillRepository {
            throw new PDOException(self::REFUSED);
        };

        return new ReleaseGateFactsCollector($connection, dirname(__DIR__, 2), $drills);
    }
}
