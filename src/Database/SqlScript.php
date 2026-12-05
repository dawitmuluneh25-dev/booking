<?php

declare(strict_types=1);

namespace App\Database;

/**
 * Splits a SQL script into individual statements.
 *
 * Semicolons inside quoted strings and comments are ignored, which matters for
 * both migrations and logical backups: a patient name may legitimately contain
 * a quote or a semicolon.
 *
 * Deliberately unsupported: stored procedures and the mysql DELIMITER command.
 *
 * That limitation used to be documented and nothing else, which is the wrong shape for a limitation
 * on a restore path: a dump exported from another tool carries its routines with `DELIMITER ;;`, the
 * splitter cuts the body at the first `;` inside it, and the restore fails *partway through* — after
 * some tables have been replayed. `containsUnsupportedRoutines()` turns that into a refusal before
 * anything is executed, so the failure is a sentence instead of a half-restored schema.
 */
final class SqlScript
{
    /**
     * Whether this script defines a stored routine, trigger or event, or drives the mysql client with
     * `DELIMITER`.
     *
     * Both matter and for different reasons. `DELIMITER` is a client command, not SQL — it is only in
     * a dump because a routine followed it. A `CREATE PROCEDURE`/`FUNCTION`/`TRIGGER`/`EVENT` body is
     * full of semicolons that belong to the body, and there is no way to tell them from statement
     * terminators without parsing the body's dialect.
     *
     * Detection is line-based and case-insensitive, which is a deliberate trade. The cost of being
     * wrong in one direction is a refusal of a dump that would have restored, and the message says how
     * to restore it by hand; the cost in the other direction is a restore that stops half-way and looks
     * like corruption. A value whose line happens to begin with `DELIMITER` is the only way to trigger
     * the first, and the dumper writes values on one line with newlines escaped, so an archive this
     * application produced cannot trigger it at all.
     */
    public static function containsUnsupportedRoutines(string $sql): bool
    {
        foreach (preg_split('/\R/', $sql) ?: [] as $line) {
            $trimmed = ltrim($line);

            if ($trimmed === '' || str_starts_with($trimmed, '--') || str_starts_with($trimmed, '#')) {
                continue;
            }

            if (preg_match('/^DELIMITER\b/i', $trimmed) === 1) {
                return true;
            }

            $definition = '/^CREATE\s+(?:DEFINER\s*=\s*\S+\s+)?(?:PROCEDURE|FUNCTION|TRIGGER|EVENT)\b/i';

            if (preg_match($definition, $trimmed) === 1) {
                return true;
            }
        }

        return false;
    }

    /** @return list<string> */
    public static function split(string $sql): array
    {
        $statements = [];
        $buffer = '';
        $length = strlen($sql);
        $quote = null;

        for ($i = 0; $i < $length; $i++) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if ($quote !== null) {
                $buffer .= $char;
                if ($char === '\\' && $quote !== '`') {
                    $buffer .= $next;
                    $i++;
                    continue;
                }
                if ($char === $quote) {
                    $quote = null;
                }
                continue;
            }

            if ($char === '-' && $next === '-') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                continue;
            }

            if ($char === '#' && $buffer === '') {
                $end = strpos($sql, "\n", $i);
                $i = $end === false ? $length : $end;
                continue;
            }

            if ($char === '/' && $next === '*') {
                $end = strpos($sql, '*/', $i);
                $i = $end === false ? $length : $end + 1;
                continue;
            }

            if ($char === "'" || $char === '"' || $char === '`') {
                $quote = $char;
                $buffer .= $char;
                continue;
            }

            if ($char === ';') {
                $trimmed = trim($buffer);
                if ($trimmed !== '') {
                    $statements[] = $trimmed;
                }
                $buffer = '';
                continue;
            }

            $buffer .= $char;
        }

        $trimmed = trim($buffer);
        if ($trimmed !== '') {
            $statements[] = $trimmed;
        }

        return $statements;
    }
}
