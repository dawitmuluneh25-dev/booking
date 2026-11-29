<?php

declare(strict_types=1);

namespace App\Console;

/**
 * Reading the one positional argument a console command takes.
 *
 * `--actor=` and `--reason=` are flags with values; anything else is the subject of the command.
 * Keeping the rule in one place matters because the alternative is what the console did for years:
 * every command opened with its own loop, and a command that forgot to skip a `--flag` treated the
 * flag's value as a booking reference.
 */
final class Arguments
{
    /**
     * @param array<int, string> $options Arguments after the command name.
     */
    public static function first(array $options): string
    {
        foreach ($options as $option) {
            if (!str_starts_with($option, '--')) {
                return trim($option);
            }
        }

        return '';
    }
}
