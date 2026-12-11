<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\Actor;
use App\Domain\AuditTrail;
use App\Domain\AuthorisationException;
use App\Domain\EscalationRouteKind;
use App\Domain\EscalationRouteRepository;
use App\Domain\RecordEscalationRoute;
use App\Domain\Transaction;
use App\Domain\UserRepository;
use App\Domain\ValidationException;
use App\Security\Auth;
use App\Validation\Validator;

/**
 * `escalation:record <kind> --label=<x> --contact-name=<x> --contact-phone=<x> [--unstaffed] --actor=<email> --yes`
 *
 * Creates one of D-06's five route categories, with its contact. It is the console twin of the "record a
 * contact" form on /admin/escalation-routes, and it exists for the same reason `content:publish` does: the
 * form lives behind a published site, and the release gate that counts verified routes has to be closable
 * before the site publishes (R-18).
 *
 * There used to be an `escalation:seed-register` in front of this, creating the five categories empty and
 * inactive. It was removed on 11 December by owner decision: its docblock said this command filled in rows
 * it had created, and this command inserts, so the pair described two different behaviours. `routes->create`
 * is the only way a category comes into existence now, and it cannot create one without a contact.
 *
 * Recording is still not verifying. A row written here has no verifier and no date, so it counts toward
 * nothing until somebody runs `escalation:verify`. Keeping the two acts apart is the point of the pair,
 * and it is why this command cannot take a `--verified` flag: the rules are `RecordEscalationRoute`'s,
 * not this file's, and they are the same rules the screen applies.
 */
final class RecordEscalationRouteCommand implements Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly EscalationRouteRepository $routes,
        private readonly Validator $validator,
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
        $label = '';
        $contactName = '';
        $contactPhone = '';
        $staffed = '1';
        $confirmed = false;

        foreach ($options as $option) {
            if (str_starts_with($option, '--actor=')) {
                $actorEmail = substr($option, 8);
            }

            if (str_starts_with($option, '--label=')) {
                $label = substr($option, 8);
            }

            if (str_starts_with($option, '--contact-name=')) {
                $contactName = substr($option, 15);
            }

            if (str_starts_with($option, '--contact-phone=')) {
                $contactPhone = substr($option, 16);
            }

            if ($option === '--unstaffed') {
                $staffed = '0';
            }

            if ($option === '--yes') {
                $confirmed = true;
            }
        }

        if ($positional === [] || $actorEmail === '') {
            fwrite(
                STDERR,
                "Usage: escalation:record <kind> --label=<x> --contact-name=<x> --contact-phone=<x>"
                . " [--unstaffed] --actor=<email> --yes\n",
            );

            return 1;
        }

        if (!$confirmed) {
            fwrite(STDERR, "Refusing without --yes: this writes a contact into the escalation roster.\n");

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

        $credentials = $this->users->findCredentialsByEmail(Auth::normalizeEmail($actorEmail));

        if ($credentials === null) {
            fwrite(STDERR, "No such actor: {$actorEmail}\n");

            return 1;
        }

        if (!$credentials['user']->active) {
            fwrite(STDERR, "The actor account is suspended, so it cannot record a route.\n");

            return 1;
        }

        $actor = new Actor($credentials['user']->id, $credentials['user']->role);
        $record = new RecordEscalationRoute($this->routes, $this->validator, $this->transaction, $this->audit);

        try {
            $route = $record->execute($actor, [
                'kind' => $kind->value,
                'label' => $label,
                'contact_name' => $contactName,
                'contact_phone' => $contactPhone,
                'is_staffed' => $staffed,
            ]);
        } catch (AuthorisationException $exception) {
            fwrite(
                STDERR,
                "{$credentials['user']->email} may not configure a route: " . $exception->getMessage() . "\n",
            );

            return 1;
        } catch (ValidationException $exception) {
            fwrite(STDERR, implode(' ', $exception->errors) . "\n");

            return 1;
        }

        printf(
            "Recorded: %s (%s) for %s, contact %s, %s.\n",
            $route->label,
            $kind->value,
            $kind->receivingRole(),
            $contactName,
            $staffed === '1' ? 'staffed' : 'not staffed',
        );
        echo "It counts toward escalation only once somebody confirms the number is answered:\n";
        echo "  escalation:verify {$kind->value} --note=\"who confirmed what, and when\" --actor=<email> --yes\n";

        return 0;
    }
}
