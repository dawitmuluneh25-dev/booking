<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Bootstrap\Config;
use App\Console\Command;
use App\Console\NotificationDispatchCheckCommand;
use App\Console\NotificationPreflightCommand;
use App\Console\NotificationQueueHealthCommand;
use App\Domain\DispatchRun;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedDispatchRuns;
use Tests\Support\FixedNotificationQueue;

/**
 * `notify:preflight`, `notify:dispatch-check` and `notify:queue-health`.
 *
 * These three are the checks an operator runs after a deployment, and each one exists to contradict a
 * reassuring answer. So the assertions are about the unhappy paths: the exit code has to be non-zero
 * when delivery is not configured, when the dispatcher has never run, and when the outbox is not
 * draining. A check that reports fine in all three conditions is the failure it was written to catch.
 */
final class NotificationCommandsTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $original = [];

    protected function tearDown(): void
    {
        foreach ($this->original as $key => $value) {
            if ($value === false) {
                putenv($key);
                unset($_ENV[$key]);

                continue;
            }

            putenv($key . '=' . $value);
            $_ENV[$key] = $value;
        }

        $this->original = [];
    }

    public function testTheHttpDriverIsReadyWhenTheBridgeIsFullyConfigured(): void
    {
        $this->setEnv('APP_ENV', 'local');
        $this->setEnv('NOTIFY_DRIVER', 'http');
        $this->setEnv('NOTIFY_HTTP_URL', 'https://bridge.example/send');
        $this->setEnv('NOTIFY_HTTP_TOKEN', 'a-real-token-value');
        $this->setEnv('NOTIFY_HTTP_TIMEOUT', '7');

        [$code, $output] = $this->invoke($this->preflight());

        self::assertSame(0, $code, 'A fully configured bridge is ready.');
        self::assertStringContainsString('READY', $output);
        self::assertStringContainsString('https://bridge.example/send', $output);
        self::assertStringContainsString('timeout     : 7s', $output);
    }

    public function testTheBridgeTokenIsNeverPrinted(): void
    {
        $this->setEnv('APP_ENV', 'local');
        $this->setEnv('NOTIFY_DRIVER', 'http');
        $this->setEnv('NOTIFY_HTTP_URL', 'https://bridge.example/send');
        $this->setEnv('NOTIFY_HTTP_TOKEN', 'a-real-token-value');

        [, $output] = $this->invoke($this->preflight());

        self::assertStringNotContainsString(
            'a-real-token-value',
            $output,
            'The token is a credential; preflight is run in terminals and pasted into tickets.',
        );
        self::assertStringContainsString('set (value not shown)', $output);
    }

    public function testABridgeWithoutATokenIsNotReady(): void
    {
        $this->setEnv('APP_ENV', 'local');
        $this->setEnv('NOTIFY_DRIVER', 'http');
        $this->setEnv('NOTIFY_HTTP_URL', 'https://bridge.example/send');
        $this->setEnv('NOTIFY_HTTP_TOKEN', '');

        [$code, $output] = $this->invoke($this->preflight());

        self::assertSame(1, $code);
        self::assertStringContainsString('NOT READY', $output);
        self::assertStringContainsString('NOTIFY_HTTP_TOKEN', $output);
    }

    public function testTheLogDriverIsNotReadyInProduction(): void
    {
        $this->setEnv('APP_ENV', 'production');
        $this->setEnv('NOTIFY_DRIVER', 'log');

        [$code, $output] = $this->invoke($this->preflight());

        self::assertSame(1, $code, 'The log driver in production marks rows sent and delivers nothing.');
        self::assertStringContainsString('NOT READY', $output);
    }

    /**
     * …and outside production, where `DeliveryReadiness` deliberately allows it.
     *
     * That allowance is right for the transport factory — a laptop writing to a file is correct
     * behaviour — and wrong for this command. An operator runs preflight to find out whether
     * patients are being reached. It used to exit 0 in exactly this state while printing that
     * nothing arrived anywhere, which is how the release check came to certify a transport that
     * drops messages.
     */
    public function testTheLogDriverIsNotReadyOutsideProductionEither(): void
    {
        $this->setEnv('APP_ENV', 'local');
        $this->setEnv('NOTIFY_DRIVER', 'log');

        [$code, $output] = $this->invoke($this->preflight());

        self::assertSame(1, $code, 'The log driver delivers to nobody in any environment.');
        self::assertStringContainsString('NOT READY', $output);
        self::assertStringNotContainsString(
            'READY: messages will be handed to the driver.',
            $output,
            'No environment may report the log driver as handing messages to a driver.',
        );
    }

    public function testOnlyTheChosenDriversFieldsArePrinted(): void
    {
        $this->setEnv('APP_ENV', 'local');
        $this->setEnv('NOTIFY_DRIVER', 'brevo');
        $this->setEnv('NOTIFY_BREVO_API_KEY', 'xkeysib-secret');
        $this->setEnv('NOTIFY_BREVO_SENDER', 'notifications@example.test');
        $this->setEnv('NOTIFY_HTTP_URL', 'https://bridge.example/send');

        [, $output] = $this->invoke($this->preflight());

        self::assertStringContainsString('notifications@example.test', $output);
        self::assertStringContainsString('set (value not shown)', $output);
        self::assertStringNotContainsString(
            'https://bridge.example/send',
            $output,
            'Showing the http bridge on a brevo deployment invites a check of a path nothing reads.',
        );
        self::assertStringNotContainsString('xkeysib-secret', $output);
    }

    public function testADispatcherThatNeverRanIsLateRatherThanQuiet(): void
    {
        $command = new NotificationDispatchCheckCommand(
            new FixedDispatchRuns(null),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(1, $code, 'An absent schedule is a failure, not an empty queue.');
        self::assertStringContainsString('(never)', $output);
        self::assertStringContainsString('NEVER', $output);
    }

    public function testARecentRunIsOK(): void
    {
        $command = new NotificationDispatchCheckCommand(
            new FixedDispatchRuns($this->completedRun('2026-11-29 09:58:00')),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(0, $code);
        self::assertStringContainsString('OK: the dispatcher is running.', $output);
        self::assertStringContainsString('every 5 minutes', $output);
        self::assertStringContainsString('2.0 minutes', $output);
    }

    public function testARunOlderThanTwoIntervalsIsLate(): void
    {
        $command = new NotificationDispatchCheckCommand(
            new FixedDispatchRuns($this->completedRun('2026-11-29 09:00:00')),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [$code, $output] = $this->invoke($command, ['--interval=5']);

        self::assertSame(1, $code);
        self::assertStringContainsString('LATE', $output);
        self::assertStringContainsString('60.0 minutes', $output);
    }

    public function testTheIntervalIsClampedRatherThanTrusted(): void
    {
        $command = new NotificationDispatchCheckCommand(
            new FixedDispatchRuns($this->completedRun('2026-11-29 09:59:00')),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [, $high] = $this->invoke($command, ['--interval=999999']);
        self::assertStringContainsString('every 1440 minutes', $high, 'The upper bound holds.');

        [, $low] = $this->invoke($command, ['--interval=0']);
        self::assertStringContainsString('every 1 minutes', $low, 'The lower bound holds.');
    }

    public function testAnUnreadableLedgerIsUnknownRatherThanHealthy(): void
    {
        $command = new NotificationDispatchCheckCommand(
            new FixedDispatchRuns(null, 'the ledger table is missing'),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(1, $code);
        self::assertStringContainsString('UNKNOWN', $output);
        self::assertStringContainsString('the ledger table is missing', $output);
    }

    public function testADrainedQueueIsOK(): void
    {
        $command = new NotificationQueueHealthCommand(
            new FixedNotificationQueue([
                'pending' => 0,
                'oldestPending' => null,
                'failed' => 0,
                'lastSent' => '2026-11-29 09:45:00',
            ]),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(0, $code);
        self::assertStringContainsString('state       : OK', $output);
        self::assertStringContainsString('(nothing queued)', $output);
    }

    public function testAQueueNobodyDrainsIsStale(): void
    {
        $command = new NotificationQueueHealthCommand(
            new FixedNotificationQueue([
                'pending' => 4,
                'oldestPending' => '2026-11-27 09:00:00',
                'failed' => 0,
                'lastSent' => '2026-11-27 08:00:00',
            ]),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(1, $code, 'A pending row two days old is a schedule, not a busy afternoon.');
        self::assertStringContainsString('STALE', $output);
        self::assertStringContainsString('49.0 hours', $output);
    }

    public function testAnOutboxWithRowsAndNoDispatchAtAllIsStale(): void
    {
        $command = new NotificationQueueHealthCommand(
            new FixedNotificationQueue([
                'pending' => 1,
                'oldestPending' => '2026-11-29 09:59:00',
                'failed' => 0,
                'lastSent' => null,
            ]),
            static fn (): string => '2026-11-29 10:00:00',
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(
            1,
            $code,
            'A minute-old row with no dispatch history is unattended, not young.',
        );
        self::assertStringContainsString('STALE', $output);
        self::assertStringContainsString('nothing has ever been dispatched', $output);
    }

    private function preflight(): NotificationPreflightCommand
    {
        return new NotificationPreflightCommand(new Config(sys_get_temp_dir()));
    }

    private function completedRun(string $finishedAtUtc): DispatchRun
    {
        return new DispatchRun(
            startedAtUtc: $finishedAtUtc,
            finishedAtUtc: $finishedAtUtc,
            claimed: 3,
            sent: 2,
            retrying: 1,
            dead: 0,
            host: 'test-host',
        );
    }

    private function setEnv(string $key, string $value): void
    {
        if (!array_key_exists($key, $this->original)) {
            $this->original[$key] = getenv($key);
        }

        putenv($key . '=' . $value);
        $_ENV[$key] = $value;
    }

    /**
     * @param array<int, string> $options
     * @return array{0: int, 1: string}
     */
    private function invoke(Command $command, array $options = []): array
    {
        ob_start();

        try {
            $code = $command->execute($options);
        } finally {
            $output = (string) ob_get_clean();
        }

        return [$code, $output];
    }
}
