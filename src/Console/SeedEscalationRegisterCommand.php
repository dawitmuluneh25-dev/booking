<?php

declare(strict_types=1);

namespace App\Console;

use App\Domain\SeedEscalationRegister;

/**
 * `escalation:seed-register` — put D-06's five route categories into the register, empty and inactive.
 *
 * This is the one console command that writes rows nobody signed, so it is also the most constrained:
 * it creates categories, never contacts, and an existing category is left untouched. Operations fills
 * the rows in through /admin/escalation-routes, where recording a contact and verifying that somebody
 * answers it are two separate acts.
 *
 * It prints what it found rather than what it did, because the interesting case is running it twice:
 * the second run must report five existing and create nothing.
 */
final class SeedEscalationRegisterCommand implements Command
{
    public function __construct(private readonly SeedEscalationRegister $seeder)
    {
    }

    public function execute(array $options): int
    {
        $result = $this->seeder->execute();

        foreach ($result['created'] as $kind) {
            printf("%-18s %-24s created, inactive, no contact\n", $kind->routeKey(), $kind->receivingRole());
        }

        foreach ($result['existing'] as $kind) {
            printf("%-18s %-24s already present, left as it is\n", $kind->routeKey(), $kind->receivingRole());
        }

        printf(
            "\n%d created, %d already present. Urgent escalation stays disabled until the primary,\n"
            . "secondary and receiving-team routes are recorded and verified.\n",
            count($result['created']),
            count($result['existing']),
        );

        return 0;
    }
}
