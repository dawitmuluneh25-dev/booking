<?php

declare(strict_types=1);

namespace App\Support;

use DOMDocument;
use DOMXPath;
use RuntimeException;

/**
 * Reads PHPUnit's clover report and compares it with the recorded coverage floor.
 *
 * The floor is a file in the repository rather than a constant in a workflow, for two reasons.
 * A number in a diff is reviewable — a reviewer sees the floor move and can ask why — and a
 * ratchet that lives in CI configuration is invisible to the people who are supposed to raise
 * it. `tests/coverage-floor.txt` is that number.
 *
 * The comparison is deliberately one-sided: coverage may rise as far as it likes without
 * anybody editing the floor, and a drop below it fails the build. That is what makes the
 * floor a ratchet instead of a target.
 *
 * ext-dom is not listed in composer.json because only this file and PHPUnit use it, and
 * PHPUnit 11 already requires ext-dom to run at all. Listing it would suggest the application
 * needs it, which would be false.
 */
final class CoverageThreshold
{
    /**
     * Percentage of statements covered, rounded to two decimals.
     *
     * A missing or empty report is an error, not zero percent. The distinction matters: a
     * report that was never produced reads as 0.00%, which looks like a catastrophic regression
     * rather than a broken command line, and the next person debugs the wrong thing.
     */
    public static function readClover(string $path): float
    {
        if (!is_file($path)) {
            throw new RuntimeException('The coverage report does not exist: ' . $path);
        }

        $document = new DOMDocument();

        // libxml prints warnings for anything it does not like straight to the output stream,
        // which would appear inside PHPUnit's own progress output when this runs in CI.
        $previous = libxml_use_internal_errors(true);
        $loaded = $document->load($path);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        if ($loaded === false) {
            throw new RuntimeException('The coverage report is not readable XML: ' . $path);
        }

        $xpath = new DOMXPath($document);

        $blocks = $xpath->evaluate('count(/coverage/project/metrics)');
        if (!is_float($blocks) || $blocks < 1.0) {
            throw new RuntimeException('The coverage report has no project metrics: ' . $path);
        }

        $statements = $xpath->evaluate('string(/coverage/project/metrics/@statements)');
        $covered = $xpath->evaluate('string(/coverage/project/metrics/@coveredstatements)');

        $total = is_string($statements) ? (int) $statements : 0;
        $hit = is_string($covered) ? (int) $covered : 0;

        if ($total === 0) {
            throw new RuntimeException(
                'The coverage report covers no statements, so there is nothing to compare: ' . $path
            );
        }

        if ($hit > $total) {
            throw new RuntimeException(
                'The coverage report claims more covered statements than statements: ' . $path
            );
        }

        return round($hit / $total * 100, 2);
    }

    /** The floor as recorded, or an error — never an implied zero. */
    public static function readFloor(string $path): float
    {
        if (!is_file($path)) {
            throw new RuntimeException('The coverage floor has not been recorded: ' . $path);
        }

        $raw = file_get_contents($path);

        if ($raw === false) {
            throw new RuntimeException('The coverage floor could not be read: ' . $path);
        }

        $value = trim($raw);

        if ($value === '' || !is_numeric($value)) {
            throw new RuntimeException(
                'The coverage floor is not a number: ' . $path . ' contains "' . $value . '"'
            );
        }

        return (float) $value;
    }

    /**
     * Whether the measured coverage still meets the floor.
     *
     * Both sides are rounded to two decimals before comparing, because the floor is recorded
     * with the same rounding: 61.20 against a floor of 61.2 is not a regression, and treating
     * floating-point dust as one would produce a build that fails once a month for no reason.
     */
    public static function meets(float $actual, float $floor): bool
    {
        return round($actual, 2) >= round($floor, 2);
    }
}
