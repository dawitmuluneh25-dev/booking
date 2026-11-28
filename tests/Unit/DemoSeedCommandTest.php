<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\DemoSeedCommand;
use App\Database\DemoDataset;
use App\Database\DemoSeedGuard;
use App\Database\DemoSeedReport;
use Tests\Support\RecordingDemoDataset;
use PHPUnit\Framework\TestCase;

/**
 * `demo:seed` writes fictional patients. The refusals are the only thing standing between a
 * mistyped shell command and a demonstration dataset inside somebody's real records, so they are
 * what this asserts — and it asserts them by proving the seeder was **never called**, not by
 * reading a message that a broken guard could still print.
 */
final class DemoSeedCommandTest extends TestCase
{
    public function testItRefusesInProductionAndNeverReachesTheSeeder(): void
    {
        $recorder = new RecordingDemoDataset();

        [$code] = $this->invoke($recorder, 'production', interactive: true, options: ['--yes']);

        self::assertSame(1, $code);
        self::assertSame([], $recorder->passwords, 'A production refusal must not touch the dataset.');
    }

    public function testItRefusesAnEnvironmentItDoesNotRecognise(): void
    {
        $recorder = new RecordingDemoDataset();

        [$code] = $this->invoke($recorder, 'live', interactive: false, options: ['--yes']);

        self::assertSame(1, $code, 'An unknown APP_ENV is not a licence to seed.');
        self::assertSame([], $recorder->passwords);
    }

    public function testItRefusesWithoutConfirmationWhenThereIsNoTerminal(): void
    {
        $recorder = new RecordingDemoDataset();

        [$code] = $this->invoke($recorder, 'local', interactive: false, options: []);

        self::assertSame(1, $code, '--yes is required when nobody can be asked.');
        self::assertSame([], $recorder->passwords, 'An unconfirmed run must write nothing.');
        self::assertSame(0, $recorder->calls, 'A refusal must not reach the seeder at all.');
    }

    public function testItSeedsWithThePasswordItWasGivenAndDoesNotPrintItBack(): void
    {
        $recorder = new RecordingDemoDataset();
        $recorder->report = new DemoSeedReport(DemoSeedReport::SEEDED, 5, 4, 3, 2, 1);

        [$code, $output] = $this->invoke(
            $recorder,
            'local',
            interactive: false,
            options: ['--yes', '--password=s3cret-value'],
        );

        self::assertSame(0, $code);
        self::assertSame(['s3cret-value'], $recorder->passwords);
        self::assertStringContainsString('seeded 5 user(s)', $output);
        self::assertStringNotContainsString(
            's3cret-value',
            $output,
            'A supplied password is already known to the operator; echoing it writes it to a log.',
        );
    }

    public function testItPrintsAGeneratedPasswordExactlyOnce(): void
    {
        $recorder = new RecordingDemoDataset();
        $recorder->report = new DemoSeedReport(DemoSeedReport::SEEDED, 5, 4, 3, 2, 1);

        [$code, $output] = $this->invoke($recorder, 'local', interactive: false, options: ['--yes']);

        self::assertSame(0, $code);
        self::assertCount(1, $recorder->passwords);

        $generated = $recorder->passwords[0];
        self::assertSame(20, strlen($generated), 'The shared demo password is 20 characters.');
        self::assertStringContainsString("password: {$generated}", $output);
        self::assertSame(
            1,
            substr_count($output, $generated),
            'It is shown once: a second copy in the output is a second copy in the cron mail.',
        );
    }

    public function testAnAlreadySeededDatabaseIsSuccessNotFailure(): void
    {
        $recorder = new RecordingDemoDataset();
        $recorder->report = DemoSeedReport::alreadySeeded();

        [$code, $output] = $this->invoke($recorder, 'local', interactive: false, options: ['--yes']);

        self::assertSame(0, $code, 'Running it twice is not an error; it is a no-op.');
        self::assertStringContainsString('already present', $output);
    }

    /**
     * @param list<string> $options
     *
     * @return array{0: int, 1: string}
     */
    private function invoke(
        DemoDataset $dataset,
        string $environment,
        bool $interactive,
        array $options,
    ): array {
        $command = new DemoSeedCommand(new DemoSeedGuard($environment), $dataset, $interactive);

        ob_start();

        try {
            $code = $command->execute($options);
            $output = (string) ob_get_contents();
        } finally {
            ob_end_clean();
        }

        return [$code, $output];
    }
}
