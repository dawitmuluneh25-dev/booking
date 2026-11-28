<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\Actor;
use App\Domain\AuditTrail;
use App\Domain\AuthorisationException;
use App\Domain\ChangeUserAccess;
use App\Domain\Transaction;
use App\Domain\UserNotFoundException;
use App\Domain\UserRepository;
use App\Security\Auth;

/**
 * `user:deactivate <email> --actor=<email>` and `user:reactivate <email> --actor=<email>`.
 *
 * One class for both verbs, because suspending and restoring are the same act with a different
 * value, and two classes would be two places to forget the `--actor` rule. The verb is the only
 * thing the constructor carries.
 *
 * `--actor` is required rather than defaulted: a suspension has to name the person who decided it,
 * and "cli" is not a name an auditor can follow up. The refusals happen before `ChangeUserAccess`
 * is constructed, so a refused run writes no audit row and touches no account.
 */
final class ChangeUserAccessCommand implements Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly AuditTrail $audit,
        private readonly Transaction $transaction,
        private readonly bool $active,
    ) {
    }

    public function execute(array $options): int
    {
        $verb = $this->active ? 'reactivate' : 'deactivate';
        $positional = array_values(array_filter(
            $options,
            static fn (string $option): bool => !str_starts_with($option, '--'),
        ));

        if ($positional === []) {
            fwrite(STDERR, "Usage: user:{$verb} <email> --actor=<email>\n");

            return 1;
        }

        $actorEmail = '';

        foreach ($options as $option) {
            if (str_starts_with($option, '--actor=')) {
                $actorEmail = substr($option, 8);
            }
        }

        if ($actorEmail === '') {
            fwrite(STDERR, "--actor=<email> is required: a suspension has to name who decided it.\n");

            return 1;
        }

        $actorCredentials = $this->users->findCredentialsByEmail(Auth::normalizeEmail($actorEmail));

        if ($actorCredentials === null) {
            fwrite(STDERR, "No such actor: {$actorEmail}\n");

            return 1;
        }

        if (!$actorCredentials['user']->active) {
            // A suspended account cannot suspend anybody; that is the point of suspending it.
            fwrite(STDERR, "The actor account is suspended.\n");

            return 1;
        }

        $targetCredentials = $this->users->findCredentialsByEmail(Auth::normalizeEmail($positional[0]));

        if ($targetCredentials === null) {
            fwrite(STDERR, "No such user: {$positional[0]}\n");

            return 1;
        }

        $actor = new Actor($actorCredentials['user']->id, $actorCredentials['user']->role);
        $command = new ChangeUserAccess($this->users, $this->audit, $this->transaction);

        try {
            $user = $command->execute($actor, $targetCredentials['user']->id, $this->active);
        } catch (AuthorisationException | UserNotFoundException $exception) {
            fwrite(STDERR, $exception->getMessage() . "\n");

            return 1;
        }

        printf(
            "%s  #%d  %s  (%s)\n",
            $this->active ? 'restored' : 'suspended',
            $user->id,
            $user->email,
            $user->role->value,
        );

        return 0;
    }
}
