<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Console\BackupKeyCheckCommand;
use App\Console\Command;
use App\Console\SeedEscalationRegisterCommand;
use App\Domain\SeedEscalationRegister;
use App\Support\KeyCustody;
use PHPUnit\Framework\TestCase;
use Tests\Support\InMemoryEscalationRouteRepository;

/**
 * `escalation:seed-register` and `backup:key-check`.
 *
 * Both report rather than act, and both exist to be run twice: the register must not duplicate its
 * five categories, and the custody report must fail on a missing key rather than reassure. The
 * assertions are therefore about the second run and the unhappy state, not the first run's output.
 */
final class SeedAndKeyCommandsTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        $this->root = sys_get_temp_dir() . '/custody-' . bin2hex(random_bytes(6));
        mkdir($this->root . '/public', 0777, true);
        mkdir($this->root . '/storage/backups', 0777, true);
    }

    protected function tearDown(): void
    {
        // The key-file case writes a `.env` under public/, so the directories are emptied before they
        // are removed. `rmdir` on a non-empty directory is a warning, and this suite fails on warnings.
        // `scandir` rather than `glob`, because glob does not match dotfiles and the leftover was
        // exactly the `.env`.
        foreach ([$this->root . '/public', $this->root . '/storage/backups'] as $dir) {
            foreach (scandir($dir) ?: [] as $entry) {
                if ($entry !== '.' && $entry !== '..' && is_file($dir . '/' . $entry)) {
                    unlink($dir . '/' . $entry);
                }
            }
        }

        $directories = [
            $this->root . '/public',
            $this->root . '/storage/backups',
            $this->root . '/storage',
            $this->root,
        ];

        foreach ($directories as $dir) {
            if (is_dir($dir)) {
                rmdir($dir);
            }
        }
    }

    public function testTheRegisterIsFilledOnceAndLeftAloneAfterwards(): void
    {
        $routes = new InMemoryEscalationRouteRepository();
        $command = new SeedEscalationRegisterCommand(new SeedEscalationRegister($routes));

        [$firstCode, $first] = $this->invoke($command);

        self::assertSame(0, $firstCode);
        self::assertStringContainsString('5 created, 0 already present', $first);
        self::assertCount(5, $routes->all());

        [$secondCode, $second] = $this->invoke($command);

        self::assertSame(0, $secondCode);
        self::assertStringContainsString(
            '0 created, 5 already present',
            $second,
            'The second run must report what it found, which is the whole point of the command.',
        );
        self::assertCount(5, $routes->all(), 'Running it twice must not duplicate the register.');
    }

    public function testTheRegisterIsSeededInactiveWithNoContact(): void
    {
        $routes = new InMemoryEscalationRouteRepository();
        $this->invoke(new SeedEscalationRegisterCommand(new SeedEscalationRegister($routes)));

        self::assertSame(
            [],
            $routes->active(),
            'Seeding categories must not switch urgent escalation on.',
        );
    }

    public function testAMissingBackupKeyFailsTheCheck(): void
    {
        $command = new BackupKeyCheckCommand(
            new KeyCustody($this->root . '/public', $this->root . '/storage/backups', null, null, false),
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(1, $code);
        self::assertStringContainsString('BACKUP_ENCRYPTION_KEY is not set', $output);
        self::assertStringContainsString('[FAIL]', $output);
    }

    public function testAKeyHeldInTheEnvironmentOnlyIsWarnedAboutNotFailed(): void
    {
        $command = new BackupKeyCheckCommand(
            new KeyCustody($this->root . '/public', $this->root . '/storage/backups', null, null, true),
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(
            0,
            $code,
            'A missing recovery copy cannot be created from this host; failing on it would make the '
            . 'command permanently red and therefore ignored.',
        );
        self::assertStringContainsString('No D-08 custody control fails', $output);
        self::assertStringContainsString('[WARN]', $output);
        self::assertStringContainsString('set (value not shown)', $output);
    }

    public function testAKeyFileInsideTheDocumentRootFails(): void
    {
        $envFile = $this->root . '/public/.env';
        file_put_contents($envFile, "BACKUP_ENCRYPTION_KEY=secret\n");

        $command = new BackupKeyCheckCommand(
            new KeyCustody($this->root . '/public', $this->root . '/storage/backups', $envFile, null, true),
        );

        [$code, $output] = $this->invoke($command);

        self::assertSame(1, $code);
        self::assertStringContainsString('is inside the document root', $output);
        self::assertStringNotContainsString(
            'BACKUP_ENCRYPTION_KEY=secret',
            $output,
            'The key itself must never be printed, only the path that holds it.',
        );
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
