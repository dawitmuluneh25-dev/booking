<?php

declare(strict_types=1);

namespace App\Console;

use App\Security\Auth;

/**
 * `user:reset-token <email>` — the break-glass password reset.
 *
 * It prints the one-time link to the terminal rather than mailing it, deliberately: a person who
 * can run a console command already has the database, so printing adds no exposure their access did
 * not already carry — and it works on the day mail does not.
 *
 * "No active user with that email" is the same answer for an address that never existed and one
 * that belongs to a suspended account. Distinguishing them would turn this into an oracle for
 * which addresses have accounts.
 */
final class IssueResetTokenCommand implements Command
{
    public function __construct(private readonly Auth $auth)
    {
    }

    public function execute(array $options): int
    {
        $email = Arguments::first($options);

        if ($email === '') {
            fwrite(STDERR, "Usage: user:reset-token <email>\n");

            return 1;
        }

        $link = $this->auth->issueResetToken($email);

        if ($link === null) {
            fwrite(STDERR, "No active user with that email.\n");

            return 1;
        }

        echo "One-time reset link, valid for 60 minutes (expires {$link->expiresAtUtc} UTC):\n";
        echo "/password/reset/{$link->token}\n";

        return 0;
    }
}
