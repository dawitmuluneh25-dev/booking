<?php

declare(strict_types=1);

namespace App\Support;

/**
 * Supplies the diagnostics snapshot to `AdminDiagnosticsController`.
 *
 * `Diagnostics::collect()` queries the schema, the outbox, the filesystem and the backup directory,
 * so it must not run for a request that turns out to be unauthorised — the controller authorises
 * first and only then calls this. That ordering was already correct; what was missing was a type,
 * the factory having been a `Closure(): Diagnostics` docblock.
 */
interface DiagnosticsFactory
{
    public function diagnostics(): Diagnostics;
}
