<?php

declare(strict_types=1);

namespace App\Database;

/**
 * What the console needs from a demo seed: given a password, either write the dataset or say it is
 * already there.
 *
 * `DemoSeeder` takes the whole `Application`, which is the right shape for a seeder that has to
 * write users, resources, referrals and appointments in one transaction — but it means the command
 * that calls it cannot be constructed without a live container. A one-method interface is the
 * smallest honest seam: it lets `DemoSeedCommand` be tested with a recorder instead of a database,
 * while leaving the seeder's internals and its transaction untouched.
 */
interface DemoDataset
{
    public function seed(string $password): DemoSeedReport;
}
