<?php

declare(strict_types=1);

namespace App\Support;

use InvalidArgumentException;

/**
 * The one place a password is invented.
 *
 * The alphabet has no `l`, `I`, `O`, `0` or `1`: these passwords are read off a terminal and typed
 * by a person, and a password that gets mistyped twice is a support ticket, not a control.
 *
 * `random_int()` rather than `rand()` or `uniqid()` — this string is a credential, and the
 * difference between a CSPRNG and a seedable PRNG is the whole of its security.
 *
 * Length is a parameter rather than a constant because the two callers deliberately differ: an
 * administrator's temporary password is `MIN_LENGTH + 4` (a policy margin over the minimum the
 * login form enforces), while the demo dataset's shared password is a fixed 20. Making them one
 * number would quietly weaken whichever was longer.
 */
final class GeneratedPassword
{
    private const ALPHABET = 'abcdefghijkmnpqrstuvwxyzABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public static function make(int $length): string
    {
        if ($length < 1) {
            throw new InvalidArgumentException('A generated password needs at least one character.');
        }

        $max = strlen(self::ALPHABET) - 1;
        $password = '';

        for ($i = 0; $i < $length; $i++) {
            $password .= self::ALPHABET[random_int(0, $max)];
        }

        return $password;
    }
}
