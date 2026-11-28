<?php

declare(strict_types=1);

namespace App\Domain;

/**
 * What every retention class has in common: it can say what it would remove, and it can remove it.
 *
 * Seven classes already had exactly this pair of methods — same names, same parameter list, same
 * `array` return — without declaring it. The shape was real and unwritten, which meant the console
 * had to name each class separately and could not be tested without a database.
 *
 * The counts differ per class, deliberately: bookings are redacted, referrals arrive with document
 * files, uploads are redacted *and* unlinked, and the security class reports a count per table.
 * A single counter object here would either flatten those differences or invent a lowest common
 * denominator nobody prints. So this contract promises the verbs and leaves each return shape as
 * the implementation's own business, declared precisely there.
 *
 * `plan()` is not a dry-run of `purge()` with a flag: it is what an operator reads before deciding,
 * and it is allowed to be expensive, because it runs once per invocation of a person.
 */
interface RetentionSweep
{
    /** @return array<string, mixed> What would be removed, and on which cutoff. */
    public function plan(): array;

    /**
     * @param string $actor     Who asked for it; recorded with the rows.
     * @param int    $batchSize Rows per statement, so a large sweep does not hold one long lock.
     * @param int    $maxBatches Stop after this many, so a sweep cannot run past its cron slot.
     *
     * @return array<string, mixed> What was removed.
     */
    public function purge(string $actor, int $batchSize = 500, int $maxBatches = 20): array;
}
