<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\Actor;
use App\Domain\AuditTrail;
use App\Domain\AuthorisationException;
use App\Domain\EscalationRoute;
use App\Domain\EscalationRouteKind;
use App\Domain\EscalationRouteNotFoundException;
use App\Domain\EscalationRouteRepository;
use App\Domain\Transaction;
use App\Domain\UserRepository;
use App\Domain\ValidationException;
use App\Domain\VerifyEscalationRoute;
use App\Security\Auth;

/**
 * `escalation:verify <kind> --note="…" --actor=<email> --yes`
 *
 * The second half of the pair: it records that a named person confirmed the number is answered. This is
 * the fact the release gate counts, so the note is required and cannot be empty — "verified" with no
 * statement of what was done is the shape of evidence this project has refused three times.
 *
 * The note is the evidence, and it is the operator's to write honestly: the CLI cannot check that a call
 * was made. What it can do is make the record say who claimed it, and refuse to leave the claim blank.
 */
final class VerifyEscalationRouteCommand implements Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EscalationRouteRepository $routes,
        private readonly Transaction $transaction,
        private readonly AuditTrail $audit,
    ) {
    }

    public function execute(array $options): int
    {
        $positional = array_values(array_filter(
            $options,
            static fn (string $option): bool => !str_starts_with($option, '--'),
        ));

        $actorEmail = '';
        $note = '';
        $id = 0;
        $confirmed = false;

        foreach ($options as $option) {
            if (str_starts_with($option, '--actor=')) {
                $actorEmail = substr($option, 8);
            }

            if (str_starts_with($option, '--note=')) {
                $note = substr($option, 7);
            }

            if (str_starts_with($option, '--id=')) {
                $id = (int) substr($option, 5);
            }

            if ($option === '--yes') {
                $confirmed = true;
            }
        }

        if ($positional === [] || $actorEmail === '') {
            fwrite(
                STDERR,
                "Usage: escalation:verify <kind> [--id=<n>] --note=\"…\" --actor=<email> --yes\n",
            );

            return 1;
        }

        if (!$confirmed) {
            fwrite(STDERR, "Refusing without --yes: this makes a route count toward escalation.\n");

            return 1;
        }

        if (trim($note) === '') {
            fwrite(
                STDERR,
                "Refusing: --note is the evidence. Say who confirmed the route, how, and when — for\n"
                . "example --note=\"Dr A. Bekele rang 09… on 6 Dec and reached the on-call registrar\".\n",
            );

            return 1;
        }

        $kind = EscalationRouteKind::tryFrom($positional[0]);

        if ($kind === null) {
            fwrite(STDERR, "Unknown route kind: {$positional[0]}. The five are:\n");

            foreach (EscalationRouteKind::cases() as $case) {
                fwrite(STDERR, '  ' . $case->value . "\n");
            }

            return 1;
        }

        $route = $this->routeFor($kind, $id);

        if ($route === null) {
            return 1;
        }

        $credentials = $this->users->findCredentialsByEmail(Auth::normalizeEmail($actorEmail));

        if ($credentials === null) {
            fwrite(STDERR, "No such actor: {$actorEmail}\n");

            return 1;
        }

        if (!$credentials['user']->active) {
            fwrite(STDERR, "The actor account is suspended, so it cannot verify anything.\n");

            return 1;
        }

        $actor = new Actor($credentials['user']->id, $credentials['user']->role);
        $verify = new VerifyEscalationRoute($this->routes, $this->transaction, $this->audit);

        try {
            $verified = $verify->execute($actor, $route->id, $note);
        } catch (AuthorisationException $exception) {
            fwrite(
                STDERR,
                "{$credentials['user']->email} may not verify a route: " . $exception->getMessage() . "\n",
            );

            return 1;
        } catch (EscalationRouteNotFoundException $exception) {
            fwrite(STDERR, $exception->getMessage() . "\n");

            return 1;
        } catch (ValidationException $exception) {
            fwrite(STDERR, implode(' ', $exception->errors) . "\n");

            return 1;
        }

        printf(
            "Verified: %s (%s), by %s at %s.\n",
            $verified->label,
            $kind->value,
            $credentials['user']->email,
            $verified->verifiedAtUtc ?? 'unknown',
        );
        echo "It now counts toward escalation. Check release:gates to see the row move.\n";

        return 0;
    }

    /**
     * One route of this kind, or a refusal that says which.
     *
     * A kind may hold more than one route — the roster is a list, not a fixed set of five slots — so an
     * ambiguous kind is refused with the candidates printed rather than resolved by taking the first.
     * Verifying the wrong clinic's telephone number is a patient-safety error that would report success.
     */
    private function routeFor(EscalationRouteKind $kind, int $id): ?EscalationRoute
    {
        if ($id > 0) {
            $named = $this->routes->find($id);

            if ($named === null) {
                fwrite(STDERR, "No route with id {$id}. Nothing was verified.\n");

                return null;
            }

            if ($named->kind !== $kind) {
                fwrite(
                    STDERR,
                    "Route #{$id} is a \"{$named->kind->value}\" route, not a \"{$kind->value}\""
                    . " one. Nothing was verified.\n",
                );

                return null;
            }

            return $named;
        }

        $matches = array_values(array_filter(
            $this->routes->all(),
            static fn (EscalationRoute $route): bool => $route->kind === $kind,
        ));

        if (count($matches) === 1) {
            return $matches[0];
        }

        if ($matches === []) {
            fwrite(
                STDERR,
                "No route of kind \"{$kind->value}\" exists yet. Record it first:\n"
                . "  escalation:record {$kind->value} --label=<x> --contact-name=<x>"
                . " --contact-phone=<x> --actor=<email> --yes\n",
            );

            return null;
        }

        fwrite(STDERR, "Several routes of kind \"{$kind->value}\" exist. Nothing was verified:\n");

        foreach ($matches as $match) {
            fwrite(STDERR, "  #{$match->id}  {$match->label}\n");
        }

        fwrite(
            STDERR,
            "Name the one you mean with --id=<n>. The gate counts rows, so verifying the wrong one\n"
            . "moves it while leaving the real number unverified.\n",
        );

        return null;
    }
}
