<?php

declare(strict_types=1);

namespace App\Bootstrap;

use RuntimeException;

/**
 * Minimal .env loader.
 *
 * Deliberately dependency-free: the application must run on a host where
 * `composer install --no-dev` has produced nothing but the autoloader.
 */
final class Env
{
    /** @var array<string, string> */
    private static array $values = [];

    public static function load(string $file): void
    {
        if (!is_file($file)) {
            return;
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            throw new RuntimeException('Unable to read environment file.');
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }
            if (!str_contains($line, '=')) {
                continue;
            }

            [$key, $value] = explode('=', $line, 2);
            $key = trim($key);
            $value = trim($value);

            if ($key === '') {
                continue;
            }

            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            self::$values[$key] = $value;
            $_ENV[$key] = $value;
        }
    }

    /**
     * A real environment variable wins over the parsed file.
     *
     * It used to be the other way round, which made the file authoritative and the process
     * environment decorative. That is backwards for the one case that matters: a host, a container
     * or a systemd unit that sets `APP_ENV=production` expects that to be what the application runs
     * as, and a stale `.env` left behind by an earlier deployment would silently win instead —
     * including for `APP_DEBUG` and `SESSION_SECURE`. The file is a convenience for workstations;
     * the environment is what an operator sets deliberately.
     *
     * An empty value counts as unset, so `DB_NAME=` exported by an incomplete script does not blank
     * out a working file.
     */
    public static function get(string $key, ?string $default = null): ?string
    {
        $fromEnv = getenv($key);

        if ($fromEnv !== false && $fromEnv !== '') {
            return $fromEnv;
        }

        if (array_key_exists($key, self::$values)) {
            return self::$values[$key];
        }

        return $default;
    }

    public static function bool(string $key, bool $default = false): bool
    {
        $value = self::get($key);
        if ($value === null) {
            return $default;
        }

        return filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? $default;
    }

    public static function int(string $key, int $default): int
    {
        $value = self::get($key);
        if ($value === null || $value === '' || !is_numeric($value)) {
            return $default;
        }

        return (int) $value;
    }

    /** @return array<string, string> */
    public static function all(): array
    {
        return self::$values;
    }
}
