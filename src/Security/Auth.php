<?php

declare(strict_types=1);

namespace App\Security;

use App\Domain\User;
use App\Domain\UserRepository;
use App\Domain\ValidationException;

/**
 * Session-backed authentication.
 *
 * The session stores only the user id and the last-seen timestamp; identity is
 * re-read from the database on every request so deactivation and role changes
 * take effect immediately.
 */
final class Auth
{
    private const SESSION_USER = '_auth_user_id';
    private const SESSION_SEEN = '_auth_last_activity';
    private const SESSION_VERSION = '_auth_version';

    private const MAX_FAILURES = 5;
    private const LOCK_MINUTES = 15;
    private const RESET_TTL_SECONDS = 3600;

    private ?User $cached = null;

    private bool $resolved = false;

    public function __construct(
        private readonly UserRepository $users,
        private readonly PasswordHasher $hasher,
        private readonly int $idleTimeout = 7200,
    ) {
    }

    /**
     * @throws InvalidCredentialsException|TooManyAttemptsException
     */
    public function attempt(string $email, string $password, string $ip): User
    {
        $email = self::normalizeEmail($email);

        if ($this->users->recentFailures($email, $ip, self::LOCK_MINUTES) >= self::MAX_FAILURES) {
            throw new TooManyAttemptsException(self::LOCK_MINUTES);
        }

        $credentials = $this->users->findCredentialsByEmail($email);

        if ($credentials === null) {
            $this->hasher->verifyAgainstDummy($password);
            $this->users->recordAttempt($email, $ip, false);

            throw new InvalidCredentialsException();
        }

        $valid = $this->hasher->verify($password, $credentials['hash']);
        // A correct password is not enough: a role that may not sign in is refused
        // here, and refused as a bad credential rather than as a distinct state
        // (ADR-016).
        $ok = $valid && $credentials['user']->active && $credentials['user']->role->canSignIn();

        $this->users->recordAttempt($email, $ip, $ok);

        if (!$ok) {
            throw new InvalidCredentialsException();
        }

        $this->users->touchLastLogin($credentials['user']->id);

        // New session id on privilege change: defeats session fixation. The CSRF token is rotated
        // with it — it is stored in the session, so it would otherwise survive the regeneration and
        // a token read before sign-in would still authorise a form after it.
        Session::regenerate();
        Csrf::rotate();
        Session::put(self::SESSION_USER, (string) $credentials['user']->id);
        Session::put(self::SESSION_SEEN, (string) time());
        Session::put(self::SESSION_VERSION, (string) $credentials['user']->authVersion);

        $this->cached = $credentials['user'];
        $this->resolved = true;

        return $credentials['user'];
    }

    public function check(): bool
    {
        return $this->user() !== null;
    }

    public function user(): ?User
    {
        if ($this->resolved) {
            return $this->cached;
        }

        $this->resolved = true;

        $id = Session::get(self::SESSION_USER);
        if ($id === null || !ctype_digit($id)) {
            return $this->cached = null;
        }

        $seen = (int) Session::get(self::SESSION_SEEN, '0');
        if ($seen > 0 && time() - $seen > $this->idleTimeout) {
            $this->logout();

            return null;
        }

        $user = $this->users->findById((int) $id);
        if ($user === null || !$user->active) {
            $this->logout();

            return null;
        }

        // A role change bumps this value, which ends the session on its next
        // request instead of leaving the old authority in place until the cookie
        // expires (SEC 6.7, Phase 3 acceptance 3).
        if (Session::get(self::SESSION_VERSION) !== (string) $user->authVersion) {
            $this->logout();

            return null;
        }

        Session::put(self::SESSION_SEEN, (string) time());

        return $this->cached = $user;
    }

    public function logout(): void
    {
        $this->cached = null;
        $this->resolved = true;

        Session::forget(self::SESSION_USER);
        Session::forget(self::SESSION_SEEN);
        Session::forget(self::SESSION_VERSION);
        Session::regenerate();
        // Same reason as on sign-in: no token from the authenticated session should outlive it.
        Csrf::rotate();
    }

    /**
     * Issue a reset link, or null when the address has no account that may sign in.
     *
     * Null is deliberately the same answer for "no such address" and "an account
     * that cannot sign in". The caller must not be able to tell them apart, because
     * a page that says "no account with that address" is an oracle for who works
     * here.
     *
     * Raw token, returned once; only its SHA-256 is stored.
     */
    public function issueResetToken(string $email): ?ResetLink
    {
        $credentials = $this->users->findCredentialsByEmail(self::normalizeEmail($email));
        if ($credentials === null) {
            return null;
        }

        $user = $credentials['user'];

        // A patient account is a record, not a login (ADR-016). Issuing it a reset
        // link would hand out the credential the model says it must not have, and
        // would do so through the one path nobody watches.
        if (!$user->active || !$user->role->canSignIn()) {
            return null;
        }

        $token = bin2hex(random_bytes(32));
        $expiresAt = gmdate('Y-m-d H:i:s', time() + self::RESET_TTL_SECONDS);

        $this->users->createResetToken(
            $user->id,
            self::hashToken($token),
            $expiresAt,
        );

        return new ResetLink($user->id, $token, $expiresAt);
    }

    public function resetTokenIsValid(string $token): bool
    {
        return $this->users->resetTokenIsValid(self::hashToken($token));
    }

    /**
     * @throws ValidationException|InvalidResetTokenException
     */
    public function resetPassword(string $token, string $password, string $confirmation): void
    {
        $errors = $this->hasher->policyErrors($password, $confirmation);
        if ($errors !== []) {
            throw new ValidationException($errors);
        }

        $userId = $this->users->consumeResetToken(self::hashToken($token));
        if ($userId === null) {
            throw new InvalidResetTokenException();
        }

        $this->users->updatePassword($userId, $this->hasher->hash($password));
    }

    public static function normalizeEmail(string $email): string
    {
        return mb_strtolower(trim($email));
    }

    private static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }
}
