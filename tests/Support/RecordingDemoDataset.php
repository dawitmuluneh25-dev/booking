<?php

declare(strict_types=1);

namespace Tests\Support;

use App\Database\DemoDataset;
use App\Database\DemoSeedReport;

/**
 * Records what it was asked to write, and returns whatever the test told it to.
 *
 * `calls` is separate from `passwords` on purpose: the assertion that matters is "the seeder was
 * never called", and a test that only inspected the password list would pass just as happily
 * against a guard that ran the seed and then discarded the argument.
 */
final class RecordingDemoDataset implements DemoDataset
{
    /** @var list<string> */
    public array $passwords = [];

    public int $calls = 0;

    public DemoSeedReport $report;

    public function __construct()
    {
        $this->report = DemoSeedReport::alreadySeeded();
    }

    public function seed(string $password): DemoSeedReport
    {
        $this->calls++;
        $this->passwords[] = $password;

        return $this->report;
    }
}
