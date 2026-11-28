<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\Actor;
use App\Domain\AuthorisationException;
use App\Domain\ContentRepository;
use App\Domain\UserRepository;
use App\Domain\ValidationException;
use App\Domain\WithdrawContent;
use App\Security\Auth;

/**
 * `content:withdraw <content-key> --actor=<email> --yes`
 *
 * Takes a published page down. The record is kept — withdrawal sets a timestamp, it does not
 * delete — and the public route then answers as though the page never existed.
 *
 * `--yes` is required because this changes what the public site shows, and a command that can be
 * run by a stray arrow-key in a shell history is a command that will be. The refusal is the first
 * thing checked after the usage line, before the actor is even looked up, so nothing is read or
 * written when it fires.
 */
final class WithdrawContentCommand implements Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly ContentRepository $content,
    ) {
    }

    public function execute(array $options): int
    {
        $positional = array_values(array_filter(
            $options,
            static fn (string $option): bool => !str_starts_with($option, '--'),
        ));

        $actorEmail = '';
        $confirmed = false;

        foreach ($options as $option) {
            if (str_starts_with($option, '--actor=')) {
                $actorEmail = substr($option, 8);
            }

            if ($option === '--yes') {
                $confirmed = true;
            }
        }

        if ($positional === [] || $actorEmail === '') {
            fwrite(STDERR, "Usage: content:withdraw <content-key> --actor=<email> --yes\n");

            return 1;
        }

        if (!$confirmed) {
            fwrite(STDERR, "Refusing without --yes: this changes what the public site shows.\n");

            return 1;
        }

        $credentials = $this->users->findCredentialsByEmail(Auth::normalizeEmail($actorEmail));

        if ($credentials === null) {
            fwrite(STDERR, "No such actor: {$actorEmail}\n");

            return 1;
        }

        if (!$credentials['user']->active) {
            fwrite(STDERR, "The actor account is suspended, so it cannot withdraw anything.\n");

            return 1;
        }

        $actor = new Actor($credentials['user']->id, $credentials['user']->role);
        $withdraw = new WithdrawContent($this->content);

        try {
            $page = $withdraw->executeByKey($actor, $positional[0]);
        } catch (AuthorisationException $exception) {
            fwrite(
                STDERR,
                "{$credentials['user']->email} may not withdraw content: " . $exception->getMessage() . "\n",
            );

            return 1;
        } catch (ValidationException $exception) {
            fwrite(STDERR, implode(' ', $exception->errors) . "\n");

            return 1;
        }

        printf(
            "Withdrawn: %s version %s (%s), by %s at %s.\n",
            $page->contentKey,
            $page->version,
            $page->language,
            $credentials['user']->email,
            $page->withdrawnAtUtc ?? 'unknown',
        );
        echo "The record is kept. The public route now answers as though the page does not exist.\n";

        return 0;
    }
}
