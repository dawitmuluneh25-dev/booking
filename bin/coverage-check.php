#!/usr/bin/env php
<?php

/**
 * Fails when line coverage has fallen below the recorded floor.
 *
 *     php bin/coverage-check.php                       # build/coverage.xml
 *     php bin/coverage-check.php var/coverage.xml      # a report somewhere else
 *
 * Exit codes: 0 at or above the floor · 1 below it · 2 the report or the floor could not be read.
 *
 * The distinction between 1 and 2 is the same one `bin/ci-status` makes, for the same reason.
 * A gate that cannot read its input must not answer "fine": a missing clover file would
 * otherwise be indistinguishable from a healthy run, and the first time the coverage step
 * silently stopped producing a report the build would stay green and nobody would notice.
 *
 * The floor is `tests/coverage-floor.txt`. Raising it is a normal commit; lowering it needs a
 * reason in the message, because a ratchet that can be relaxed silently is not a ratchet.
 *
 * This is a script, not a class, for the reason given in `bin/ci-status.php`: it runs once and
 * exits, and the exit code is its return value.
 *
 * phpcs:disable PSR1.Files.SideEffects
 */

declare(strict_types=1);

use App\Support\CoverageThreshold;

$root = dirname(__DIR__);
$autoload = $root . '/vendor/autoload.php';

if (!is_file($autoload)) {
    fwrite(STDERR, "Dependencies are not installed. Run: composer install\n");
    exit(2);
}

require $autoload;

$report = $argv[1] ?? $root . '/build/coverage.xml';
$floorFile = $root . '/tests/coverage-floor.txt';

try {
    $actual = CoverageThreshold::readClover($report);
    $floor = CoverageThreshold::readFloor($floorFile);
} catch (RuntimeException $exception) {
    fwrite(STDERR, $exception->getMessage() . "\n");
    exit(2);
}

printf(
    "Line coverage %.2f%% against a floor of %.2f%%%s",
    $actual,
    $floor,
    PHP_EOL,
);

if (CoverageThreshold::meets($actual, $floor)) {
    exit(0);
}

fwrite(
    STDERR,
    sprintf(
        "Coverage fell below the floor by %.2f percentage points.%s" .
        "Either restore the tests, or lower tests/coverage-floor.txt in a commit that says why.%s",
        $floor - $actual,
        PHP_EOL,
        PHP_EOL,
    ),
);

exit(1);
