<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\Actor;
use App\Domain\AuthorisationException;
use App\Domain\ContentNotFoundException;
use App\Domain\ContentRepository;
use App\Domain\ContentSource;
use App\Domain\ContentStatus;
use App\Domain\PublishContent;
use App\Domain\PublishedContent;
use App\Domain\UserRepository;
use App\Domain\ValidationException;
use App\Security\Auth;

/**
 * `content:publish <content-key> --actor=<email> --yes`
 *
 * Publishes a page that `content:sync` imported as a draft. It exists because four of the seven release
 * gates can only be closed from the administration screens, and the screens only exist once the release
 * is published — a circle the deploy cannot walk, because stage 6 refuses to publish while a gate is
 * unmet (R-18, `deploy-rehearsal.md` §6.3).
 *
 * This command is deliberately **not** a way to supply an approval. It cannot type an approver or a date:
 * those arrive on the draft from `database/content/service-pages.php`, the file Legal approves, and
 * `PublishContent` refuses a draft that is missing any of them. So the keyboard changes, the evidence
 * does not — which is the whole reason this is safe to add.
 *
 * `--yes` is required for the same reason `content:withdraw` requires it: this changes what the public
 * site shows, and the refusal is checked before the actor is even looked up, so nothing is read or
 * written when it fires.
 */
final class PublishContentCommand implements Command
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
        $version = '';
        $confirmed = false;

        foreach ($options as $option) {
            if (str_starts_with($option, '--actor=')) {
                $actorEmail = substr($option, 8);
            }

            if (str_starts_with($option, '--version=')) {
                $version = substr($option, 10);
            }

            if ($option === '--yes') {
                $confirmed = true;
            }
        }

        if ($positional === [] || $actorEmail === '') {
            fwrite(STDERR, "Usage: content:publish <content-key> [--version=<v>] --actor=<email> --yes\n");

            return 1;
        }

        if (!$confirmed) {
            fwrite(STDERR, "Refusing without --yes: this publishes a page to the public site.\n");

            return 1;
        }

        $credentials = $this->users->findCredentialsByEmail(Auth::normalizeEmail($actorEmail));

        if ($credentials === null) {
            fwrite(STDERR, "No such actor: {$actorEmail}\n");

            return 1;
        }

        if (!$credentials['user']->active) {
            fwrite(STDERR, "The actor account is suspended, so it cannot publish anything.\n");

            return 1;
        }

        $draft = $this->draftForKey($positional[0], $version);

        if ($draft === null) {
            return 1;
        }

        // Read before the attempt, so the operator learns what is missing rather than a generic refusal.
        // The list is D-03's own: an approver, an approval date and an effective date are what make a page
        // publishable, and this command cannot invent any of them.
        $missing = $draft->missingForPublication();

        if ($missing !== []) {
            fwrite(
                STDERR,
                'Refusing: "' . $draft->contentKey . '" version ' . $draft->version
                . ' is not publishable yet — no ' . implode(', no ', $missing) . ".\n"
                . "Those values come from database/content/service-pages.php, the file Legal approves.\n"
                . "Supply them there, run content:sync, and run this command again. Nothing was published.\n",
            );

            return 1;
        }

        $actor = new Actor($credentials['user']->id, $credentials['user']->role);

        try {
            $page = (new PublishContent($this->content))->execute($actor, $draft->id);
        } catch (AuthorisationException $exception) {
            fwrite(
                STDERR,
                "{$credentials['user']->email} may not publish content: " . $exception->getMessage() . "\n",
            );

            return 1;
        } catch (ContentNotFoundException $exception) {
            fwrite(STDERR, $exception->getMessage() . "\n");

            return 1;
        } catch (ValidationException $exception) {
            fwrite(STDERR, implode(' ', $exception->errors) . "\n");

            return 1;
        }

        printf(
            "Published: %s version %s (%s), by %s at %s.\n",
            $page->contentKey,
            $page->version,
            $page->language,
            $credentials['user']->email,
            $page->publishedAtUtc ?? 'unknown',
        );
        printf(
            "  approver %s, approved %s, effective %s\n",
            $page->approver ?? 'none',
            $page->approvedOn ?? 'none',
            $page->effectiveOn ?? 'none',
        );
        echo "The page is now answerable on the public site. Check release:gates to see the row move.\n";

        return 0;
    }

    /**
     * The draft this command is allowed to publish.
     *
     * A key may hold more than one draft version — that is how a corrected page reaches a database that
     * already holds the original — so the version is chosen explicitly rather than guessed. Guessing is
     * how the wrong version of a clinical page goes live, and the mistake would be invisible because the
     * command would report success.
     */
    private function draftForKey(string $contentKey, string $version): ?PublishedContent
    {
        $drafts = [];

        foreach ($this->content->all() as $record) {
            if ($record->contentKey !== $contentKey || $record->status !== ContentStatus::Draft) {
                continue;
            }

            if ($version !== '' && $record->version !== $version) {
                continue;
            }

            $drafts[] = $record;
        }

        if (count($drafts) === 1) {
            return $drafts[0];
        }

        if ($drafts === []) {
            $live = $this->content->published($contentKey, ContentSource::LANGUAGE);

            if ($live !== null) {
                fwrite(
                    STDERR,
                    "\"{$contentKey}\" is already published (version {$live->version}). Nothing is held as"
                    . " a draft, so there is nothing to publish.\n",
                );

                return null;
            }

            fwrite(
                STDERR,
                "No draft is held for \"{$contentKey}\"" . ($version === '' ? '' : " version {$version}")
                . ". Run content:sync to import the source, then try again.\n",
            );

            return null;
        }

        $versions = array_map(static fn (PublishedContent $page): string => $page->version, $drafts);
        sort($versions);

        fwrite(
            STDERR,
            "\"{$contentKey}\" holds " . count($drafts) . ' drafts (' . implode(', ', $versions)
            . "). Name the one to publish with --version=<v>.\n",
        );

        return null;
    }
}
