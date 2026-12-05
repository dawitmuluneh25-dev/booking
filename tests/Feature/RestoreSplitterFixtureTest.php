<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Bootstrap\Config;
use App\Bootstrap\Env;
use App\Database\Connection;
use App\Database\SqlScript;
use PDO;
use PDOException;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Tests\Support\ReleasesDatabase;

/**
 * MD-03: the restore path rests on a hand-written SQL splitter, so here is the dump that would break
 * it — restored, and compared with what went in.
 *
 * The unit tests next to `SqlScript` assert that the splitter returns the right *statements*. That is
 * necessary and not sufficient: a splitter can cut correctly and still lose data one layer down, and
 * the thing an operator cares about on the worst day is the row count and the value, not the shape
 * of the array. So this test takes a fixture written to look like a real dump — semicolons inside
 * quoted values, escaped quotes, comment markers inside data, a multi-line value, an Amharic name —
 * splits it exactly as `DatabaseBackup::verify()` does, executes it against the server, and reads it
 * back.
 *
 * It runs inside the suite's schema with a per-run table name rather than creating a scratch
 * database. That is deliberate: a restore drill needs `CREATE DATABASE`, most shared hosting grants
 * it from the panel and not from SQL, and a test that needs it would be skipped on exactly the hosts
 * that matter. What this does not cover is the part of `verify()` that creates and drops a target
 * schema; that is evidenced by the recorded drill on the host.
 */
#[Medium]
final class RestoreSplitterFixtureTest extends TestCase
{
    use ReleasesDatabase;

    private ?PDO $pdo = null;

    private string $table = '';

    protected function setUp(): void
    {
        $root = dirname(__DIR__, 2);
        Env::load($root . '/.env');

        try {
            $this->pdo = Connection::create((new Config($root))->database());
        } catch (PDOException | RuntimeException $exception) {
            self::markTestSkipped('MySQL is not reachable: ' . $exception->getMessage());
        }

        // Unique per run, and prefixed so a failed run is identifiable in the schema rather than
        // looking like one of the application's own tables.
        $this->table = 'restore_fixture_' . bin2hex(random_bytes(4));
        $this->dropTable();
    }

    protected function tearDown(): void
    {
        $this->dropTable();

        if ($this->rollBackBeforeRelease($this->pdo)) {
            self::fail('The restore test left a transaction open.');
        }

        $this->pdo = null;
    }

    public function testADumpWithSemicolonsInsideValuesRestoresIntact(): void
    {
        $sql = str_replace('__TABLE__', $this->table, $this->fixture());
        $statements = SqlScript::split($sql);

        // Five statements: the CREATE TABLE and four INSERTs, two of which carry two rows. A splitter
        // that cut inside a value would produce more, and one that swallowed a value fewer — both fail
        // here first, which makes the row-count assertion below a statement about the data rather than
        // about the parser having guessed.
        self::assertCount(5, $statements, 'the fixture is one CREATE and four INSERTs');

        foreach ($statements as $statement) {
            self::assertNotSame('', trim($statement));

            $this->pdo?->exec($statement);
        }

        $pdo = $this->requirePdo();

        self::assertSame(5, $this->restoredRows($pdo), 'every row the dump carried was restored');

        $rows = $this->rows($pdo);

        // The values that the splitter had to preserve, read back from the server rather than from
        // the statements the splitter produced. A semicolon eaten here is a clinical note lost here.
        self::assertSame('call back; after lunch', $rows[1]['note']);
        self::assertSame("O'Brien; then review", $rows[1]['body']);
        self::assertSame('then review; then discharge', $rows[2]['note']);
        self::assertSame('# not a comment; really', $rows[3]['note']);
        self::assertSame('-- also not a comment; really', $rows[3]['body']);
        self::assertSame('Amharic: ሳራ', $rows[4]['note']);
        self::assertSame("multi\nline; value", $rows[4]['body']);
        self::assertSame("O'Brien; doubled", $rows[5]['note']);
        self::assertSame("backslash \\ and quote ' inside", $rows[5]['body']);
    }

    /**
     * The other half of MD-03: a dump this splitter cannot cut is refused *before* it executes
     * anything, so a routine in the dump is a sentence rather than a half-restored schema.
     */
    public function testADumpWithRoutinesIsRefusedRatherThanHalfRestored(): void
    {
        $sql = str_replace('__TABLE__', $this->table, $this->fixture());

        self::assertFalse(
            SqlScript::containsUnsupportedRoutines($sql),
            'the ordinary fixture must not trip the guard',
        );
        self::assertTrue(
            SqlScript::containsUnsupportedRoutines($sql . "\nDELIMITER ;;\n"),
            'a DELIMITER line means a routine follows',
        );
        self::assertTrue(
            SqlScript::containsUnsupportedRoutines(
                $sql . "\nCREATE TRIGGER `t` BEFORE INSERT ON `x` FOR EACH ROW SET @a = 1;\n",
            ),
            'a trigger body carries its own semicolons',
        );

        // Nothing was created by either check: detection is text, and the table does not exist.
        self::assertSame(0, $this->restoredRows($this->requirePdo()));
    }

    private function fixture(): string
    {
        $contents = file_get_contents(__DIR__ . '/Fixtures/restore-splitter.sql');

        if ($contents === false) {
            self::fail('The restore fixture is missing from tests/Feature/Fixtures.');
        }

        return $contents;
    }

    private function requirePdo(): PDO
    {
        if ($this->pdo === null) {
            self::fail('No database handle: the test should have been skipped rather than run.');
        }

        return $this->pdo;
    }

    private function restoredRows(PDO $pdo): int
    {
        $statement = $pdo->query(
            'SELECT COUNT(*) FROM information_schema.tables'
            . " WHERE table_schema = DATABASE() AND table_name = " . $pdo->quote($this->table)
        );
        $exists = $statement === false ? null : $statement->fetchColumn();

        if (!is_numeric($exists) || (int) $exists === 0) {
            return 0;
        }

        $rows = $pdo->query('SELECT COUNT(*) FROM `' . $this->table . '`');

        return $rows === false ? 0 : (int) $rows->fetchColumn();
    }

    /** @return array<int, array{note: string, body: string}> keyed by id */
    private function rows(PDO $pdo): array
    {
        $statement = $pdo->query('SELECT `id`, `note`, `body` FROM `' . $this->table . '` ORDER BY `id`');

        if ($statement === false) {
            self::fail('The restored table could not be read back.');
        }

        $rows = [];

        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $id = is_numeric($row['id'] ?? null) ? (int) $row['id'] : 0;
            $rows[$id] = [
                'note' => is_string($row['note'] ?? null) ? $row['note'] : '',
                'body' => is_string($row['body'] ?? null) ? $row['body'] : '',
            ];
        }

        return $rows;
    }

    private function dropTable(): void
    {
        if ($this->pdo === null || $this->table === '') {
            return;
        }

        $this->pdo->exec('DROP TABLE IF EXISTS `' . $this->table . '`');
    }
}
