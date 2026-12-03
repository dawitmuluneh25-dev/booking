<?php

declare(strict_types=1);

namespace App\Console;

use App\Bootstrap\Config;
use App\Database\Connection;
use PDO;
use Throwable;

/**
 * `db:provision-test-schemas`.
 *
 * The suite runs against its own schema (TD-EVID-01, named in `phpunit.xml`), and the seed and
 * migration tests rebuild a second one from nothing because a migration proven on a ready-made
 * database proves nothing. Neither schema was created by anything in this repository. CI carried
 * the same `CREATE DATABASE` statement twice per job, in three jobs, and a developer relied on
 * `.tools/bootstrap.sql` — which is deliberately not in version control, because it carries the
 * local passwords. A fresh clone therefore had no in-repo way to create the schema the suite
 * requires. The tests failed loudly rather than skipping, which is the right failure, but the only
 * remedy was to copy SQL out of a workflow file.
 *
 * This command is the missing step. It is idempotent, it takes the server, user and password from
 * the same configuration the application uses rather than from a second copy, and it stops after
 * creating the schemas: creating one and migrating one are different operations that fail
 * differently, and the second already has a command. It prints that command instead of guessing
 * whether now is a good time to run it.
 *
 * It is answered before the application boots. Booting connects to `DB_NAME`, and on a fresh clone
 * that database is precisely what may not exist yet — a provisioning command behind the boot would
 * die on the only host that needs it.
 */
final class ProvisionTestSchemaCommand implements Command
{
    /**
     * The schema `phpunit.xml` points the whole suite at.
     *
     * The XML cannot reference a PHP constant, so this value exists in two places by necessity.
     * `SuiteSchemaProvisioningTest` asserts the two still agree, because a rename in either
     * alone would otherwise be silent: the suite would provision one schema and test another.
     */
    public const SUITE_DATABASE = 'booking_app_test';

    /**
     * The schema `DemoSeedTest` and `MigrationIntegrityTest` drop and rebuild.
     *
     * Deliberately not the suite schema. Those tests drop every table in the schema they use, so
     * sharing one would drop the tables out from under every other test in the run.
     */
    public const SCRATCH_DATABASE = 'booking_app_migration_test';

    public function __construct(private readonly Config $config)
    {
    }

    public function execute(array $options): int
    {
        $settings = $this->config->database();
        $server = sprintf('%s:%d', $settings['host'], $settings['port']);

        try {
            // No database name: creating one is the point, so the connection cannot name one.
            $admin = Connection::create(['database' => ''] + $settings, true);
        } catch (Throwable $exception) {
            fwrite(STDERR, sprintf(
                'Cannot reach the database server at %s as %s: %s%s',
                $server,
                $settings['username'],
                $exception->getMessage(),
                PHP_EOL,
            ));

            return 1;
        }

        foreach ([self::SUITE_DATABASE, self::SCRATCH_DATABASE] as $database) {
            if (!$this->create($admin, $database, $server)) {
                return 1;
            }
        }

        echo PHP_EOL . 'Both schemas exist. They are empty until migrated:' . PHP_EOL;
        echo '  DB_NAME=' . self::SUITE_DATABASE . ' php bin/console migrate' . PHP_EOL;
        echo '  composer test' . PHP_EOL;

        return 0;
    }

    /**
     * @param PDO $admin An administrative connection carrying no database name.
     */
    private function create(PDO $admin, string $database, string $server): bool
    {
        try {
            // `CREATE DATABASE` takes no placeholder, so the name is interpolated. Both names are
            // constants in this file and never reach here from an argument.
            $admin->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4', $database));
        } catch (Throwable $exception) {
            fwrite(STDERR, sprintf('Cannot create `%s`: %s%s', $database, $exception->getMessage(), PHP_EOL));
            fwrite(STDERR, sprintf(
                'The configured user needs the CREATE privilege on `%s`. Where it does not have one,'
                . ' that is a grant on the server, not a setting this command can add.%s',
                $database,
                PHP_EOL,
            ));

            return false;
        }

        echo sprintf('`%s` exists on %s.%s', $database, $server, PHP_EOL);

        // Creating a schema and having the rights to fill it are different things: MySQL grants no
        // table privileges by virtue of having created a database. Connecting to it proves the
        // grant covers this name at all, so `migrate` is not the first thing to discover it is not.
        try {
            Connection::create(['database' => $database] + $this->config->database(), true)->query('SELECT 1');
        } catch (Throwable $exception) {
            fwrite(STDERR, sprintf(
                'The schema exists but `%s` cannot use it: %s%s',
                $database,
                $exception->getMessage(),
                PHP_EOL,
            ));

            return false;
        }

        return true;
    }
}
