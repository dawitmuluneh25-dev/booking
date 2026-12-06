<?php

declare(strict_types=1);

/**
 * Escape a value for HTML text and attribute contexts.
 *
 * Accepts mixed so templates can call it on any value without a cast; anything
 * that is not a string, number, boolean or Stringable renders as an empty
 * string rather than "Array" or a fatal error.
 */
function e(mixed $value): string
{
    $string = match (true) {
        is_string($value) => $value,
        is_int($value), is_float($value) => (string) $value,
        $value instanceof \Stringable => (string) $value,
        is_bool($value) => $value ? '1' : '',
        default => '',
    };

    return htmlspecialchars($string, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * A static file's URL, carrying its modification time as `?v=`.
 *
 * Exists so templates do not each have to remember the query, and so the version is
 * derived from the file on disk rather than typed by hand. See `AssetVersions`.
 */
function asset(string $path): string
{
    return \App\Support\AssetVersions::url($path);
}
