<?php

declare(strict_types=1);

namespace App\Console;

use App\Bootstrap\Config;
use App\Database\Connection;
use Throwable;

/**
 * `db:provision-test-schemas`.
 *
 * The suite runs against its own schema (TD-EVID-01, named in `phpunit.xml`), and the seed and
 * migration tests rebuild a second one from nothing because a migration proven on a ready-made
 * database proves nothing. Nothing in this repository created either of them. CI carried the same
 * `CREATE DATABASE` statement twice per job, in three jobs, and a developer relied on
 * `.tools/bootstrap.sql` — deliberately not in version control, because it carries the local
 * passwords. A fresh clone therefore had no in-repo way to create the schema the suite requires.
 *
 * It is answered before the application boots. Booting connects to `DB_NAME`, and on a fresh clone
 * that database is precisely what may not exist yet — a provisioning command behind the boot would
 * die on the only host that needs it.
 *
 * Creating a schema and migrating one fail differently, and the second already has a command, so this
 * stops after creating them and prints that command rather than deciding when to run it.
 *
 * The whole body sits in one `try` on purpose. Which of the two schemas failed is already in the
 * driver's message, so three separate handlers would have bought a second copy of the same sentence
 * and put the failure paths — checkable only against a server that refuses privileges — beyond the
 * reach of any test. One handler is provable: an unreachable port exercises it exactly as a refused
 * grant does.
 */
final class ProvisionTestSchemaCommand implements Command
{
    /**
     * The schema `phpunit.xml` points the whole suite at.
     *
     * The XML cannot reference a PHP constant, so this value exists in two places by necessity.
     * `SuiteSchemaProvisioningTest` asserts the two still agree: a rename in either alone would have
     * the command provision one schema while the suite tested against another.
     */
    public const SUITE_DATABASE = 'booking_app_test';

    /**
     * The schema `DemoSeedTest` and `MigrationIntegrityTest` drop and rebuild.
     *
     * Deliberately not the suite schema: those tests drop every table they find.
     */
    public const SCRATCH_DATABASE = 'booking_app_migration_test';

    public function __construct(private readonly Config $config)
    {
    }

    public function execute(array $options): int
    {
        $settings = $this->config->database();
        $server = $settings['host'] . ':' . $settings['port'];

        try {
            // No database name: creating one is the point, so this connection cannot name one.
            $admin = Connection::create(['database' => ''] + $settings, true);

            foreach ([self::SUITE_DATABASE, self::SCRATCH_DATABASE] as $database) {
                // `CREATE DATABASE` takes no placeholder, so the name is interpolated. Both names
                // arrive here as constants, never from an argument.
                $admin->exec(sprintf('CREATE DATABASE IF NOT EXISTS `%s` CHARACTER SET utf8mb4', $database));

                // Creating a schema and having the rights to fill it are different things: MySQL
                // grants no table privileges by virtue of having created a database. Connecting to it
                // proves the grant covers the name at all, so `migrate` is not the first thing to find
                // out that it does not.
                Connection::create(['database' => $database] + $settings, true)->query('SELECT 1');

                echo '`' . $database . '` exists on ' . $server . '.' . PHP_EOL;
            }
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Cannot provision on ' . $server . ': ' . $exception->getMessage() . PHP_EOL);
            fwrite(STDERR, 'The user needs CREATE on both schemas, which is a grant on the server.' . PHP_EOL);

            return 1;
        }

        echo PHP_EOL . 'Both schemas exist. They are empty until migrated:' . PHP_EOL;
        echo '  DB_NAME=' . self::SUITE_DATABASE . ' php bin/console migrate' . PHP_EOL . '  composer test' . PHP_EOL;

        return 0;
    }
}
