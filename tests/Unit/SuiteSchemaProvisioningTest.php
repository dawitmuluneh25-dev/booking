<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\ProvisionTestSchemaCommand;
use PHPUnit\Framework\TestCase;

/**
 * The suite's schema name has to exist in two places that cannot reference each other.
 *
 * `phpunit.xml` points the suite at `booking_app_test`, and `db:provision-test-schemas` creates it.
 * PHPUnit reads the XML at startup and no XML file can hold a PHP constant, so the name is written
 * twice. Renaming one and not the other is silent and expensive: the command would create an empty
 * schema nobody uses while the suite kept failing against one that does not exist — with the failure
 * appearing in whichever test first needs a connection, not in the command that was edited.
 *
 * This test is the link. It fails on the rename rather than leaving it to be discovered later.
 *
 * It reads the file rather than the process environment on purpose. `DB_NAME` in the environment is
 * whatever the caller chose, including a developer overriding it for one run; the committed XML is
 * the artefact that decides what CI does.
 */
final class SuiteSchemaProvisioningTest extends TestCase
{
    public function testPhpunitPointsTheSuiteAtTheSchemaTheCommandCreates(): void
    {
        $config = (string) file_get_contents(dirname(__DIR__, 2) . '/phpunit.xml');

        self::assertMatchesRegularExpression(
            '/<env\s+name="DB_NAME"\s+value="' . preg_quote(ProvisionTestSchemaCommand::SUITE_DATABASE, '/') . '"/',
            $config,
            'phpunit.xml no longer sets DB_NAME to the schema db:provision-test-schemas creates '
            . '(expected ' . ProvisionTestSchemaCommand::SUITE_DATABASE . '). Rename both together, or the '
            . 'command provisions one schema and the suite tests against another.',
        );
    }

    public function testTheScratchSchemaIsNotTheSchemaTheRestOfTheSuiteUses(): void
    {
        // DemoSeedTest and MigrationIntegrityTest drop every table in the schema they use, because a
        // migration proven on a ready-made database proves nothing. If the two constants were ever
        // set to the same name, those tests would drop the tables out from under every other test in
        // the run — passing alone and failing in company.
        self::assertNotSame(
            ProvisionTestSchemaCommand::SUITE_DATABASE,
            ProvisionTestSchemaCommand::SCRATCH_DATABASE,
            'The scratch schema must not be the suite schema: the tests that rebuild it drop every table.',
        );
    }
}
