-- A dump shaped like the ones this application writes, with the three things a hand-written
-- statement splitter gets wrong:
--
--   1. a semicolon inside a quoted value, which must not end the statement;
--   2. an escaped quote before it, so the splitter has to track escapes rather than count quotes;
--   3. a comment marker and a hash inside values, which must not start a comment.
--
-- `__TABLE__` is replaced with a per-run table name before the file is executed. Nothing here
-- creates a schema of its own: the restore runs inside the suite's schema, which is what makes the
-- test runnable on a host that cannot CREATE DATABASE.
--
-- Restored by RestoreSplitterFixtureTest; the row count and the stored values are asserted
-- afterwards, because a splitter that drops half a statement can still produce the right count.

-- No COLLATE, deliberately. This dump is restored against whatever engine the suite runs on, and
-- `utf8mb4_0900_ai_ci` is a MySQL 8 collation that MariaDB does not implement: naming it made this
-- file unexecutable on the engine the clinic actually serves from, which is the drift CI's
-- `database-parity` job exists to catch — and did, from `23b24dd` onward (TD-CICD-01). The server
-- default is correct on both engines, and the splitter under test does not care about collation.
-- `.tools/bootstrap.sql` still names it on purpose: that file is development-only and CI bypasses it
-- when provisioning schemas (see the comment on that step in ci.yml).
CREATE TABLE `__TABLE__` (
    `id` INT NOT NULL,
    `note` VARCHAR(255) NOT NULL,
    `body` TEXT NOT NULL,
    PRIMARY KEY (`id`)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

-- A semicolon inside a single-quoted value, twice, and an escaped quote before each.
INSERT INTO `__TABLE__` (`id`, `note`, `body`) VALUES
(1, 'call back; after lunch', 'O\'Brien; then review'),
(2, 'then review; then discharge', 'two; of them');

-- A hash and a double dash inside values: neither is a comment here.
INSERT INTO `__TABLE__` (`id`, `note`, `body`) VALUES
(3, '# not a comment; really', '-- also not a comment; really');

/* a block comment between statements; with a semicolon in it */
INSERT INTO `__TABLE__` (`id`, `note`, `body`) VALUES
(4, 'Amharic: ሳራ', 'multi
line; value');

-- A doubled quote instead of a backslash escape: MySQL accepts both spellings.
INSERT INTO `__TABLE__` (`id`, `note`, `body`) VALUES
(5, 'O''Brien; doubled', 'backslash \\ and quote '' inside');
