<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\Role;
use App\Domain\User;
use App\Domain\UserRepository;
use LogicException;
use PDOException;

/**
 * A user repository whose `create()` fails the way the database fails.
 *
 * Only two paths reach a `PDOException` from this command in production: a duplicate email (1062) and
 * anything else. Both are reproduced here, because the command inspects `errorInfo[1]` to tell them
 * apart, and an index that is wrong turns "that address is taken" into a driver message on screen.
 *
 * Every other method is declared and throws: this double exists for one call, and a test that drifts
 * into reading users through it should fail loudly rather than silently get an empty list.
 */
final class ThrowingCreateUserRepository implements UserRepository
{
    /** How many times `create()` was asked. A refusal before the call is a different failure. */
    public int $attempts = 0;

    public function __construct(private readonly PDOException $failure)
    {
    }

    public static function duplicate(): self
    {
        $exception = new PDOException('SQLSTATE[23000]: Integrity constraint violation: 1062');
        $exception->errorInfo = ['23000', 1062, 'Duplicate entry'];

        return new self($exception);
    }

    public static function other(string $message): self
    {
        $exception = new PDOException($message);
        $exception->errorInfo = ['HY000', 2006, $message];

        return new self($exception);
    }

    public function create(string $email, string $name, Role $role, string $passwordHash): int
    {
        $this->attempts++;

        throw $this->failure;
    }

    public function findCredentialsByEmail(string $email): ?array
    {
        throw new LogicException('Not used by this command.');
    }

    public function findById(int $id): ?User
    {
        throw new LogicException('Not used by this command.');
    }

    /** @return list<User> */
    public function all(): array
    {
        throw new LogicException('Not used by this command.');
    }

    public function updatePassword(int $userId, string $passwordHash): void
    {
        throw new LogicException('Not used by this command.');
    }

    public function changeRole(int $userId, Role $role): void
    {
        throw new LogicException('Not used by this command.');
    }

    public function setActive(int $userId, bool $active): void
    {
        throw new LogicException('Not used by this command.');
    }

    public function touchLastLogin(int $userId): void
    {
        throw new LogicException('Not used by this command.');
    }

    public function recordAttempt(string $email, string $ip, bool $succeeded): void
    {
        throw new LogicException('Not used by this command.');
    }

    public function recentFailures(string $email, string $ip, int $minutes): int
    {
        throw new LogicException('Not used by this command.');
    }

    public function createResetToken(int $userId, string $tokenHash, string $expiresAtUtc): void
    {
        throw new LogicException('Not used by this command.');
    }

    public function consumeResetToken(string $tokenHash): ?int
    {
        throw new LogicException('Not used by this command.');
    }

    public function resetTokenIsValid(string $tokenHash): bool
    {
        throw new LogicException('Not used by this command.');
    }
}
