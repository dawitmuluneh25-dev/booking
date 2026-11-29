<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\UserRepository;
use Throwable;

/**
 * `user:list` — every account, its role, and whether it can still sign in.
 *
 * The empty case prints how to create the first administrator instead of nothing: on a fresh
 * installation this is the command an operator runs to find out why they cannot log in, and an
 * empty table would leave them exactly where they started.
 */
final class ListUsersCommand implements Command
{
    public function __construct(private readonly UserRepository $users)
    {
    }

    public function execute(array $options): int
    {
        try {
            $users = $this->users->all();
        } catch (Throwable $exception) {
            fwrite(STDERR, 'Cannot read users: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if ($users === []) {
            echo "No users yet. Create one with: php bin/console user:create <email> <name> admin\n";

            return 0;
        }

        printf("%-4s %-32s %-8s %-7s %s\n", 'ID', 'EMAIL', 'ROLE', 'STATE', 'LAST LOGIN');

        foreach ($users as $user) {
            printf(
                "%-4d %-32s %-8s %-7s %s\n",
                $user->id,
                $user->email,
                $user->role->value,
                $user->active ? 'active' : 'disabled',
                $user->lastLoginAt ?? 'never',
            );
        }

        return 0;
    }
}
