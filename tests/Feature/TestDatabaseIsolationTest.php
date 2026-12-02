<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Bootstrap\Config;
use App\Bootstrap\Env;
use App\Database\Connection;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;

/**
 * TD-EVID-01, asserted rather than described in a comment.
 *
 * The release gates read their evidence from the database `.env` names. The suite used to connect to
 * that same database, so a test fixture built on a key that was also live handed `tearDown()` the id
 * of a real row. Two gates were emptied this way and both then read as unsettled owner decisions:
 * `ContentRepositoryTest` deleted the `policy.privacy` notice, and `OperationalAppointmentRepositoryTest`
 * set every holder and deputy to NULL.
 *
 * `phpunit.xml` now points `DB_NAME` at a schema of the suite's own. This test is what notices if
 * somebody removes that line, or runs the suite with `DB_NAME` exported over the top of it. It
 * deliberately does not assert a particular schema name — only that it is not the evidence one.
 */
final class TestDatabaseIsolationTest extends TestCase
{
    public function testTheSuiteIsNotConnectedToTheDatabaseThatHoldsTheEvidence(): void
    {
        $root = dirname(__DIR__, 2);
        Env::load($root . '/.env');

        $declared = Env::all()['DB_NAME'] ?? '';

        if ($declared === '') {
            self::markTestSkipped('There is no DB_NAME in .env, so there is no evidence database to confuse.');
        }

        $connected = $this->connectedDatabase();

        self::assertNotSame(
            $declared,
            $connected,
            'The suite is connected to the database named in .env. That database holds the release-gate '
            . 'evidence, and a test that deletes its own fixtures has already emptied two gates. Point '
            . 'DB_NAME at the suite\'s own schema in phpunit.xml.',
        );
    }

    public function testTheSchemaTheSuiteUsesHasTheMigrationsApplied(): void
    {
        $tables = $this->query("SHOW TABLES LIKE 'published_content'")->fetchAll(PDO::FETCH_COLUMN);

        self::assertNotSame(
            [],
            $tables,
            'The suite is connected to a schema with no `published_content` table. Run '
            . '`DB_NAME=<test schema> php bin/console migrate` before the suite, or the Feature tests '
            . 'will skip and report as green.',
        );
    }

    private function connectedDatabase(): string
    {
        return (string) $this->query('SELECT DATABASE()')->fetchColumn();
    }

    /**
     * `PDO::query()` returns `false` rather than throwing, and a test that treats that as an empty
     * result would report the thing it is checking as absent instead of as broken.
     */
    private function query(string $sql): PDOStatement
    {
        $statement = $this->connection()->query($sql);

        if ($statement === false) {
            self::fail('The server refused a read-only query: ' . $sql);
        }

        return $statement;
    }

    private function connection(): PDO
    {
        $root = dirname(__DIR__, 2);

        try {
            return Connection::create((new Config($root))->database());
        } catch (PDOException | RuntimeException $exception) {
            self::markTestSkipped('MySQL is not reachable: ' . $exception->getMessage());
        }
    }
}
