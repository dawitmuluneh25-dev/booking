<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Database\SqlScript;
use PHPUnit\Framework\TestCase;

final class SqlScriptTest extends TestCase
{
    public function testSplitsStatementsOnSemicolons(): void
    {
        $statements = SqlScript::split("SELECT 1;\nSELECT 2;\n");

        self::assertSame(['SELECT 1', 'SELECT 2'], $statements);
    }

    public function testKeepsSemicolonsInsideQuotedValues(): void
    {
        $sql = "INSERT INTO bookings (notes) VALUES ('call back; after lunch');";

        self::assertSame(
            ["INSERT INTO bookings (notes) VALUES ('call back; after lunch')"],
            SqlScript::split($sql),
        );
    }

    public function testHandlesEscapedQuotesInsideValues(): void
    {
        $sql = "INSERT INTO bookings (patient_name) VALUES ('O\\'Brien; Jr');";

        self::assertSame(
            ["INSERT INTO bookings (patient_name) VALUES ('O\\'Brien; Jr')"],
            SqlScript::split($sql),
        );
    }

    public function testIgnoresLineAndBlockComments(): void
    {
        $sql = "-- header; not a statement\n/* also; not one */\nSELECT 1;\n";

        self::assertSame(['SELECT 1'], SqlScript::split($sql));
    }

    public function testKeepsBacktickedIdentifiersIntact(): void
    {
        $sql = 'CREATE TABLE `weird;name` (`id` INT);';

        self::assertSame(['CREATE TABLE `weird;name` (`id` INT)'], SqlScript::split($sql));
    }

    public function testReturnsNothingForCommentsOnly(): void
    {
        self::assertSame([], SqlScript::split("-- nothing here\n"));
    }

    /**
     * The documented limitation, made detectable.
     *
     * `SqlScript` says it does not support stored procedures or `DELIMITER`. Saying so is not enough on
     * a restore path: a dump exported by another tool carries both, the splitter cuts the body at the
     * first semicolon inside it, and the restore fails *after* replaying part of the schema. Detection
     * is what lets `DatabaseBackup` refuse before it executes anything.
     */
    public function testDetectsTheMysqlClientDelimiterCommand(): void
    {
        self::assertTrue(SqlScript::containsUnsupportedRoutines(
            "DELIMITER ;;\nCREATE PROCEDURE p() BEGIN SELECT 1; END;;",
        ));
        self::assertTrue(SqlScript::containsUnsupportedRoutines("delimiter //\n"));
        self::assertTrue(
            SqlScript::containsUnsupportedRoutines("  DELIMITER $$\n"),
            'leading whitespace is still the client command',
        );
    }

    /** A routine can also arrive without `DELIMITER`, and its body carries its own semicolons. */
    public function testDetectsStoredProgramsWhateverTheCaseAndDefiner(): void
    {
        self::assertTrue(SqlScript::containsUnsupportedRoutines('CREATE PROCEDURE p() BEGIN SELECT 1; END;'));
        self::assertTrue(SqlScript::containsUnsupportedRoutines('create function f() returns int return 1;'));
        self::assertTrue(SqlScript::containsUnsupportedRoutines(
            'CREATE TRIGGER `t` BEFORE INSERT ON `x` FOR EACH ROW SET @a = 1;',
        ));
        self::assertTrue(SqlScript::containsUnsupportedRoutines(
            'CREATE EVENT `e` ON SCHEDULE EVERY 1 DAY DO SELECT 1;',
        ));
        self::assertTrue(SqlScript::containsUnsupportedRoutines(
            'CREATE DEFINER=`root`@`localhost` PROCEDURE p() BEGIN SELECT 1; END;',
        ));
    }

    /** The whole point: an ordinary dump does not trip it, or the refusal would fire on every restore. */
    public function testAnOrdinaryDumpIsNotMistakenForOneWithRoutines(): void
    {
        $ordinary = <<<'SQL'
        -- Logical backup written by bin/console db:backup
        CREATE TABLE `bookings` (`id` INT, `note` VARCHAR(255));
        INSERT INTO `bookings` VALUES (1, 'call back; after lunch');
        INSERT INTO `bookings` VALUES (2, 'CREATE TRIGGER is a note here; not a statement');
        /* CREATE PROCEDURE inside a block comment is still a comment */
        SQL;

        self::assertFalse(SqlScript::containsUnsupportedRoutines($ordinary));
        self::assertFalse(SqlScript::containsUnsupportedRoutines(''));
    }

    /** A commented-out delimiter is prose, not a client command. */
    public function testACommentedDelimiterIsNotADefinition(): void
    {
        self::assertFalse(SqlScript::containsUnsupportedRoutines("-- DELIMITER ;;\nSELECT 1;"));
        self::assertFalse(SqlScript::containsUnsupportedRoutines("# DELIMITER ;;\nSELECT 1;"));
    }
}
