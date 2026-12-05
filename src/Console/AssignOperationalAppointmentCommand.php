<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\Actor;
use App\Domain\AuditTrail;
use App\Domain\AuthorisationException;
use App\Domain\OperationalAppointment;
use App\Domain\OperationalAppointmentRepository;
use App\Domain\SaveOperationalAppointment;
use App\Domain\Transaction;
use App\Domain\UserRepository;
use App\Domain\ValidationException;
use App\Security\Auth;
use App\Validation\Validator;

/**
 * `appointments:assign <role> --holder=<name> --deputy=<name> --actor=<email> --yes`
 *
 * Names the holder and the deputy for one of D-07's five appointments. The console twin of the
 * /admin/operations form, and the last of the four commands R-18 adds (the release gate that counts
 * coverage needs the site to be published, and the site will not publish while that gate is open).
 *
 * A name typed here is a real person's name. That is why the command records the acting account and the
 * before/after pair in the audit trail — `SaveOperationalAppointment` does that itself — and why it prints
 * both names back: an operator who mistypes a colleague's name should see the mistake in the same second,
 * not in a gate report a week later.
 *
 * Omitting either name is allowed, because a vacancy is a fact and refusing to record it would leave the
 * register describing a coverage that does not exist. It is not silent, though: the command says which
 * half is missing and that the coverage gate cannot close until it is filled.
 */
final class AssignOperationalAppointmentCommand implements Command
{
    public function __construct(
        private readonly UserRepository $users,
        private readonly OperationalAppointmentRepository $appointments,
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
        $holder = '';
        $deputy = '';
        $confirmed = false;

        foreach ($options as $option) {
            if (str_starts_with($option, '--actor=')) {
                $actorEmail = substr($option, 8);
            }

            if (str_starts_with($option, '--holder=')) {
                $holder = substr($option, 9);
            }

            if (str_starts_with($option, '--deputy=')) {
                $deputy = substr($option, 9);
            }

            if ($option === '--yes') {
                $confirmed = true;
            }
        }

        if ($positional === [] || $actorEmail === '') {
            fwrite(
                STDERR,
                "Usage: appointments:assign <role> [--holder=<name>] [--deputy=<name>]"
                . " --actor=<email> --yes\n",
            );

            return 1;
        }

        if (!$confirmed) {
            fwrite(STDERR, "Refusing without --yes: this records a real person's name as accountable.\n");

            return 1;
        }

        $appointment = OperationalAppointment::tryFrom($positional[0]);

        if ($appointment === null) {
            fwrite(STDERR, "Unknown appointment: {$positional[0]}. The five are:\n");

            foreach (OperationalAppointment::cases() as $case) {
                fwrite(STDERR, '  ' . $case->value . '  (' . $case->title() . ")\n");
            }

            return 1;
        }

        $credentials = $this->users->findCredentialsByEmail(Auth::normalizeEmail($actorEmail));

        if ($credentials === null) {
            fwrite(STDERR, "No such actor: {$actorEmail}\n");

            return 1;
        }

        if (!$credentials['user']->active) {
            fwrite(STDERR, "The actor account is suspended, so it cannot assign anything.\n");

            return 1;
        }

        $actor = new Actor($credentials['user']->id, $credentials['user']->role);
        $save = new SaveOperationalAppointment(
            $this->appointments,
            $this->validator,
            $this->transaction,
            $this->audit,
        );

        try {
            $saved = $save->execute($actor, [
                'role' => $appointment->value,
                'holder' => $holder,
                'deputy' => $deputy,
            ]);
        } catch (AuthorisationException $exception) {
            fwrite(
                STDERR,
                "{$credentials['user']->email} may not assign an appointment: "
                . $exception->getMessage() . "\n",
            );

            return 1;
        } catch (ValidationException $exception) {
            fwrite(STDERR, implode(' ', $exception->errors) . "\n");

            return 1;
        }

        $now = $this->appointments->all()[$saved->value] ?? ['holder' => null, 'deputy' => null];

        printf("Assigned: %s (%s).\n", $saved->title(), $saved->value);
        printf("  holder %s\n", $now['holder'] ?? 'vacant');
        printf("  deputy %s\n", $now['deputy'] ?? 'vacant');

        if (($now['holder'] ?? null) === null || ($now['deputy'] ?? null) === null) {
            echo "\nThis appointment is not covered yet: D-07 counts coverage as a holder AND a deputy.\n";
            echo "Run this command again with the missing name when it is known.\n";
        } else {
            echo "\nIt is covered. Check release:gates to see the coverage row move.\n";
        }

        return 0;
    }
}
