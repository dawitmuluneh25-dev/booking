<?php

declare(strict_types=1);

namespace App\Console;

/**
 * One operator command.
 *
 * The console was a single 2,769-line file with a 37-arm `switch` and ~40 free functions. A free
 * function reached its dependencies through `Application`, so a command could touch anything the
 * container held, and the only way to test the refusal path of a destructive command was to run it
 * against a real database and read the output by eye.
 *
 * A command class takes exactly the collaborators it needs and returns an exit code. That makes the
 * safety property — "this does nothing without --yes" — an assertion instead of a procedure.
 *
 * Output goes straight to STDOUT/STDERR as it did before. These are operator commands run from a
 * terminal or a cron wrapper, and the exit code plus the message *is* the interface; capturing it
 * into a buffer would need a writer injected into every command to prove the same thing the exit
 * code already proves.
 */
interface Command
{
    /**
     * @param array<int, string> $options The raw arguments after the command name.
     *
     * @return int The process exit code: 0 succeeded, non-zero refused or failed.
     */
    public function execute(array $options): int;
}
