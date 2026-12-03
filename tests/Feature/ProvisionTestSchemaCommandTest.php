<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Bootstrap\Config;
use App\Bootstrap\Env;
use App\Console\ProvisionTestSchemaCommand;
use App\Database\Connection;
use PDOException;
use PHPUnit\Framework\Attributes\Medium;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Throwable;

/**
 * Exercises the provisioning command against a real server.
 *
 * The command's whole value is that it works on a host where the database it creates does not exist
 * yet, which is a claim no unit test can make: it is a claim about connecting, creating and granting.
 * So this test runs it for real, twice, and checks the schemas exist afterwards.
 *
 * Twice, because idempotence is the property a setup step needs most. A provisioning command that
 * succeeds once and fails on the second run is worse than one that never ran: the developer who
 * re-runs it after a partial failure is told the environment is broken when it is fine.
 *
 * It skips rather than fails when MySQL is unreachable, for the same reason `MigrationIntegrityTest`
 * does — the unit run has to work on a host with no server — and CI's `--fail-on-skipped` turns a
 * skip there back into a failure, so the skip cannot hide a real regression where a server exists.
 */
#[Medium]
final class ProvisionTestSchemaCommandTest extends TestCase
{
    public function testItProvisionsBothSchemasAndReportsWhatRemains(): void
    {
        $root = dirname(__DIR__, 2);
        Env::load($root . '/.env');

        $config = new Config($root);
        self::assertServerReachable($config);

        $output = self::runCapturingOutput(new ProvisionTestSchemaCommand($config));

        self::assertStringContainsString(
            ProvisionTestSchemaCommand::SUITE_DATABASE,
            $output,
            'The command did not report the suite schema it provisioned.',
        );
        self::assertStringContainsString(
            ProvisionTestSchemaCommand::SCRATCH_DATABASE,
            $output,
            'The command did not report the scratch schema it provisioned.',
        );
        // The next step is printed rather than taken: creating a schema and migrating one fail
        // differently, and an operator needs to see which one they are being handed.
        self::assertStringContainsString('DB_NAME=' . ProvisionTestSchemaCommand::SUITE_DATABASE, $output);
        self::assertStringContainsString('php bin/console migrate', $output);

        $provisioned = [
            ProvisionTestSchemaCommand::SUITE_DATABASE,
            ProvisionTestSchemaCommand::SCRATCH_DATABASE,
        ];

        foreach ($provisioned as $database) {
            self::assertTrue(self::schemaExists($config, $database), $database . ' does not exist.');
        }
    }

    public function testRunningItTwiceIsNotAnError(): void
    {
        $root = dirname(__DIR__, 2);
        Env::load($root . '/.env');

        $config = new Config($root);
        self::assertServerReachable($config);

        $command = new ProvisionTestSchemaCommand($config);

        self::runCapturingOutput($command);
        $second = self::runCapturingOutput($command);

        self::assertStringContainsString(
            '`' . ProvisionTestSchemaCommand::SUITE_DATABASE . '` exists',
            $second,
            'A second run should report the schemas present, not fail and not claim to have created them.',
        );
    }

    public function testItNamesAnUnreachableServerInsteadOfDying(): void
    {
        $root = dirname(__DIR__, 2);
        Env::load($root . '/.env');

        // A port nothing listens on. `Env::get()` prefers the process environment over the parsed
        // file, so this reaches `Config::database()` without editing `.env`. It is restored in
        // `finally` because a leaked DB_PORT would silently point every later test at a closed port,
        // turning this into a failure that appears in an unrelated class.
        $original = getenv('DB_PORT');
        putenv('DB_PORT=1');

        try {
            ob_start();
            $code = (new ProvisionTestSchemaCommand(new Config($root)))->execute([]);
            $stdout = (string) ob_get_clean();
        } finally {
            if ($original === false) {
                putenv('DB_PORT');
            } else {
                putenv('DB_PORT=' . $original);
            }
        }

        // The operator gets a sentence and an exit code, not an uncaught PDOException with a stack
        // trace and the installation's absolute paths — which is what boot-time failures used to do.
        self::assertSame(1, $code, 'An unreachable server must report failure, not throw.');
        self::assertSame('', $stdout, 'Nothing should be printed as success when the server is unreachable.');
    }

    /**
     * Runs the command with its output captured.
     *
     * Captured rather than echoed because the suite runs with `beStrictAboutOutputDuringTests`, and
     * because the message is part of what this asserts: the exit code says it worked, the text says
     * what the operator does next.
     */
    private static function runCapturingOutput(ProvisionTestSchemaCommand $command): string
    {
        ob_start();
        $code = $command->execute([]);
        $output = (string) ob_get_clean();

        self::assertSame(0, $code, 'The command exited non-zero: ' . PHP_EOL . $output);

        return $output;
    }

    private static function assertServerReachable(Config $config): void
    {
        try {
            Connection::create(['database' => ''] + $config->database(), true);
        } catch (Throwable $exception) {
            self::markTestSkipped('MySQL is not reachable: ' . $exception->getMessage());
        }
    }

    private static function schemaExists(Config $config, string $database): bool
    {
        try {
            $admin = Connection::create(['database' => ''] + $config->database(), true);

            // `query()` returns false rather than throwing only when the error mode has been changed;
            // Connection pins it to exceptions, so a false here would mean the statement was not
            // executed at all. Treating that as "absent" would report the guard working while blind.
            $statement = $admin->query(
                'SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME = ' . $admin->quote($database)
            );

            if ($statement === false) {
                throw new RuntimeException('information_schema query did not execute.');
            }

            return (int) $statement->fetchColumn() === 1;
        } catch (PDOException | RuntimeException $exception) {
            self::fail('Could not confirm ' . $database . ': ' . $exception->getMessage());
        }
    }
}
