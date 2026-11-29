<?php

declare(strict_types=1);

namespace App\Console;

use App\Support\KeyCustody;

/**
 * `backup:key-check` — report whether the backup key is held the way D-08 requires (custody, not
 * cryptography).
 *
 * Exit 1 on any failed check so a cron entry or a release script can act on it, 0 when the only
 * findings are warnings — a missing recovery copy is a warning because it cannot be created from this
 * host, and pretending otherwise would make the command always fail and therefore never be read.
 *
 * `KeyCustody` is built once, where every other service dependency is built, rather than here from
 * `dirname(__DIR__)`: the command used to compute the application root itself, which is a second
 * opinion about where the project lives.
 */
final class BackupKeyCheckCommand implements Command
{
    public function __construct(private readonly KeyCustody $custody)
    {
    }

    public function execute(array $options): int
    {
        foreach ($this->custody->checks() as $check) {
            printf("[%-4s] %-26s %s\n", strtoupper($check['state']), $check['check'], $check['detail']);
        }

        if ($this->custody->hasFailure()) {
            echo PHP_EOL
                . 'At least one D-08 custody control fails; see docs/operations/backup-key-custody.md.'
                . PHP_EOL;

            return 1;
        }

        echo PHP_EOL
            . 'No D-08 custody control fails. Warnings still need a person: see the custody record.'
            . PHP_EOL;

        return 0;
    }
}
