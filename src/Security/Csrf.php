<?php

declare(strict_types=1);

namespace App\Security;

/**
 * Session-bound synchroniser token.
 *
 * Every state-changing form must include csrf_field() and the handler must
 * call Csrf::validate() before touching persisted state.
 */
final class Csrf
{
    public const FIELD = '_token';
    private const SESSION_KEY = '_csrf_token';

    public static function token(): string
    {
        $existing = Session::get(self::SESSION_KEY);
        if ($existing !== null && strlen($existing) === 64) {
            return $existing;
        }

        $token = bin2hex(random_bytes(32));
        Session::put(self::SESSION_KEY, $token);

        return $token;
    }

    public static function field(): string
    {
        return '<input type="hidden" name="' . self::FIELD . '" value="' . e(self::token()) . '">';
    }

    /**
     * Discards the current token so the next `token()` call mints a new one.
     *
     * Called on sign-in and sign-out. The session id is regenerated at both points to defeat
     * fixation, but the CSRF token lives in the session and survived that regeneration — so a token
     * obtained before authentication stayed valid after it, and the value is rendered into every
     * form on every page. Rotating closes the window between "an attacker saw a pre-auth token" and
     * "that token now authorises an authenticated action".
     */
    public static function rotate(): void
    {
        Session::forget(self::SESSION_KEY);
    }

    public static function validate(?string $submitted): bool
    {
        $stored = Session::get(self::SESSION_KEY);
        if ($stored === null || $submitted === null || $submitted === '') {
            return false;
        }

        return hash_equals($stored, $submitted);
    }
}
