<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Domain\DispatchRun;
use App\Domain\DispatchRunRepository;
use RuntimeException;

/**
 * A dispatch ledger that answers with one fixed run, or refuses.
 *
 * `null` is the state that matters most here: a deployment where the dispatcher has never run is
 * indistinguishable from a quiet one unless something asks the ledger directly.
 */
final class FixedDispatchRuns implements DispatchRunRepository
{
    public function __construct(
        private readonly ?DispatchRun $run = null,
        private readonly ?string $failure = null,
    ) {
    }

    public function record(DispatchRun $run): void
    {
        throw new RuntimeException('This ledger is read-only in tests.');
    }

    public function lastRun(): ?DispatchRun
    {
        if ($this->failure !== null) {
            throw new RuntimeException($this->failure);
        }

        return $this->run;
    }
}
