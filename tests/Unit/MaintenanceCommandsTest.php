<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\Command;
use App\Console\ListAccountRequestsCommand;
use App\Console\PruneLogsCommand;
use App\Domain\AccountRequest;
use App\Domain\AccountRequestStatus;
use App\Domain\AuditAction;
use App\Support\LogReader;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryAccountRequestRepository;
use Tests\Support\RecordingAuditTrail;

/**
 * `logs:prune` and `accounts:requests`.
 *
 * Both delete or close records on a schedule, so the interesting assertions are about restraint:
 * a dry run deletes nothing, `--days=0` does not delete today's log, and a quiet night writes no
 * audit row.
 */
final class MaintenanceCommandsTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/prune-' . bin2hex(random_bytes(6));
        mkdir($this->directory, 0777, true);

        // Old enough to prune, and one file the command must keep.
        $old = $this->directory . '/app-2026-01-01.log';
        file_put_contents($old, "old\n");
        touch($old, time() - (100 * 86400));

        file_put_contents($this->directory . '/app-today.log', "new\n");
    }

    protected function tearDown(): void
    {
        foreach (glob($this->directory . '/*') ?: [] as $file) {
            unlink($file);
        }

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    public function testTheDryRunNamesWhatItWouldRemoveAndRemovesNothing(): void
    {
        [$code, $output] = $this->invoke($this->prune(), ['--dry-run']);

        self::assertSame(0, $code);
        self::assertStringContainsString('would remove', $output);
        self::assertStringContainsString('app-2026-01-01.log', $output);
        self::assertFileExists($this->directory . '/app-2026-01-01.log', 'A dry run deleted a file.');
    }

    public function testTheRealRunRemovesTheOldFileAndKeepsTheNewOne(): void
    {
        [$code, $output] = $this->invoke($this->prune(), ['--days=30']);

        self::assertSame(0, $code);
        self::assertStringContainsString('removed 1 file(s)', $output);
        self::assertFileDoesNotExist($this->directory . '/app-2026-01-01.log');
        self::assertFileExists($this->directory . '/app-today.log');
    }

    public function testZeroDaysIsClampedSoTodaysLogSurvives(): void
    {
        [, $output] = $this->invoke($this->prune(), ['--dry-run', '--days=0']);

        self::assertStringContainsString('older than 1 days', $output);
        self::assertStringNotContainsString('would remove ' . $this->directory . '/app-today.log', $output);
    }

    public function testAnEmptyQueueSaysSo(): void
    {
        [$code, $output] = $this->invoke(
            new ListAccountRequestsCommand(new InMemoryAccountRequestRepository(), new RecordingAuditTrail()),
            [],
        );

        self::assertSame(0, $code);
        self::assertStringContainsString('No account request is waiting', $output);
    }

    public function testExpiryClosesTheRequestAndRecordsIt(): void
    {
        $requests = new InMemoryAccountRequestRepository();
        $audit = new RecordingAuditTrail();

        $requests->create(
            new AccountRequest(
                id: 0,
                reference: 'RQ-0001',
                fullName: 'Test Requester',
                email: 'requester@example.test',
                practiceName: 'Test Practice',
                practiceCity: 'Addis Ababa',
                registrationNo: null,
                note: null,
                status: AccountRequestStatus::Pending,
                createdAtUtc: gmdate('Y-m-d H:i:s', time() - (90 * 86400)),
            ),
            gmdate('Y-m-d H:i:s', time() - (90 * 86400)),
        );

        [$code, $output] = $this->invoke(new ListAccountRequestsCommand($requests, $audit), ['--expire']);

        self::assertSame(0, $code);
        self::assertStringContainsString('expired 1 request(s)', $output);

        $entries = $audit->entries();
        self::assertCount(1, $entries, 'An expiry happened without a record of it.');
        self::assertSame(AuditAction::AccountRequestExpired, $entries[0]->action);
    }

    public function testANightWithNothingToExpireWritesNoAuditRow(): void
    {
        $requests = new InMemoryAccountRequestRepository();
        $audit = new RecordingAuditTrail();

        [$code] = $this->invoke(new ListAccountRequestsCommand($requests, $audit), ['--expire']);

        self::assertSame(0, $code);
        self::assertSame(
            [],
            $audit->entries(),
            'A nightly cron that logs "0 expired" would bury the nights that mattered.',
        );
    }

    private function prune(): PruneLogsCommand
    {
        return new PruneLogsCommand(new LogReader($this->directory), $this->directory);
    }

    /**
     * @param array<int, string> $options
     * @return array{0: int, 1: string}
     */
    private function invoke(Command $command, array $options): array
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
