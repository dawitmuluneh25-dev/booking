<?php

declare(strict_types=1);

namespace App\Console;

use App\Database\DemoDataset;
use App\Database\DemoSeedGuard;
use App\Database\DemoSeedRefused;
use App\Support\GeneratedPassword;
use Throwable;

/**
 * `demo:seed [--yes] [--password=…]`
 *
 * Writes fictional patients into whatever database `.env` points at, so it is the one command in
 * this console whose worst outcome is irreversible by eye: a demo referral sitting beside a real
 * one is not something an operator can sort out later.
 *
 * Three refusals, in this order, before anything is generated or written:
 *
 *  1. the environment — `DemoSeedGuard` refuses production and any unknown value, and no flag
 *     overrides it;
 *  2. confirmation — `--yes`, or the word `seed` typed at a terminal;
 *  3. the database's own contents — `DemoSeeder` refuses a database that already holds records it
 *     did not create.
 *
 * Whether there *is* a terminal is decided by the caller and passed in, because it is an
 * environment fact (`stream_isatty(STDIN)`) rather than a property of this command. That also makes
 * the no-terminal refusal reachable in a test without the test having to pretend to be a tty.
 */
final class DemoSeedCommand implements Command
{
    /**
     * Fixed rather than derived from the policy minimum: one password is shared by every demo
     * account, it is printed once, and the accounts exist to be logged into from a seed script.
     */
    private const PASSWORD_LENGTH = 20;

    public function __construct(
        private readonly DemoSeedGuard $guard,
        private readonly DemoDataset $dataset,
        private readonly bool $interactive,
    ) {
    }

    public function execute(array $options): int
    {
        // The environment is checked before the password is generated and before anything is
        // printed that looks like progress. A refusal here must leave no doubt that nothing ran.
        try {
            $this->guard->requirePermittedEnvironment();
        } catch (DemoSeedRefused $refusal) {
            fwrite(STDERR, $refusal->getMessage() . PHP_EOL);

            return 1;
        }

        $password = null;

        foreach ($options as $option) {
            if (str_starts_with($option, '--password=')) {
                $password = substr($option, 11);
            }
        }

        $confirmed = in_array('--yes', $options, true);

        if (!$confirmed) {
            if (!$this->interactive) {
                fwrite(STDERR, DemoSeedRefused::unconfirmed()->getMessage() . PHP_EOL);

                return 1;
            }

            echo 'This writes fictional patients into the database configured in .env.' . PHP_EOL;
            echo "Type 'seed' to continue: ";

            $answer = fgets(STDIN);
            $confirmed = is_string($answer) && trim($answer) === 'seed';

            if (!$confirmed) {
                echo 'Cancelled. Nothing was written.' . PHP_EOL;

                return 1;
            }
        }

        $generated = $password === null;
        $password ??= GeneratedPassword::make(self::PASSWORD_LENGTH);

        try {
            $report = $this->dataset->seed($password);
        } catch (DemoSeedRefused $refusal) {
            fwrite(STDERR, $refusal->getMessage() . PHP_EOL);

            return 1;
        } catch (Throwable $exception) {
            fwrite(STDERR, 'The demo seed failed and rolled back: ' . $exception->getMessage() . PHP_EOL);

            return 1;
        }

        if (!$report->seeded()) {
            echo 'The demo dataset is already present; nothing was changed.' . PHP_EOL;

            return 0;
        }

        printf(
            "seeded %d user(s), %d resource(s), %d referral(s), %d appointment(s), %d urgent case(s)\n",
            $report->users,
            $report->resources,
            $report->referrals,
            $report->appointments,
            $report->urgentCases,
        );

        echo 'sign in as admin@demo.invalid, staff@demo.invalid, radiologist@demo.invalid,' . PHP_EOL;
        echo 'physician@demo.invalid or coordinator@demo.invalid' . PHP_EOL;

        if ($generated) {
            echo "password: {$password}" . PHP_EOL;
            echo 'Every demo account shares it. It is shown once and stored nowhere.' . PHP_EOL;
        }

        return 0;
    }
}
