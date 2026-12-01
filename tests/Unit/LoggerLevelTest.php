<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Support\Logger;
use PHPUnit\Framework\TestCase;

/**
 * `LOG_LEVEL` decides what reaches the log, and a typo must not decide otherwise.
 *
 * `Config::logLevel()` was read by nothing: `Logger` wrote every record at every setting, so the
 * documented control was decorative. These assertions are what makes the setting a control rather
 * than a claim — and the two permissive cases matter as much as the filtering one, because the
 * failure worth avoiding is a lost error record, not a retained info record.
 */
final class LoggerLevelTest extends TestCase
{
    private string $directory;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'booking-log-' . bin2hex(random_bytes(6));
    }

    protected function tearDown(): void
    {
        // One level deeper than the root, because each threshold gets its own directory.
        foreach (glob($this->directory . DIRECTORY_SEPARATOR . '*', GLOB_ONLYDIR) ?: [] as $directory) {
            $this->removeLogs($directory);
            rmdir($directory);
        }

        $this->removeLogs($this->directory);

        if (is_dir($this->directory)) {
            rmdir($this->directory);
        }
    }

    private function removeLogs(string $directory): void
    {
        foreach (glob($directory . DIRECTORY_SEPARATOR . '*.log') ?: [] as $file) {
            unlink($file);
        }
    }

    /** @return list<string> */
    private function messagesIn(string $directory): array
    {
        $file = $directory . DIRECTORY_SEPARATOR . 'app-' . gmdate('Y-m-d') . '.log';

        if (!is_file($file)) {
            return [];
        }

        $lines = file($file, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);

        if ($lines === false) {
            return [];
        }

        $messages = [];
        foreach ($lines as $line) {
            $decoded = json_decode($line, true);

            if (!is_array($decoded)) {
                continue;
            }

            $message = $decoded['message'] ?? null;

            if (is_string($message)) {
                $messages[] = $message;
            }
        }

        return $messages;
    }

    /**
     * The messages one logger writes at one threshold.
     *
     * Each call gets its own directory, and that is not tidiness. The first version of this test
     * reused one directory — and therefore one `app-<date>.log` — so the second assertion of
     * `testARaisedThresholdDropsInfoAndKeepsErrors` saw the record the first assertion had already
     * written, and the test failed on a duplicate rather than on the filter. Sharing an append-only
     * log between two independent measurements is how a test starts asserting on its own history.
     *
     * @return list<string>
     */
    private function messagesAt(string $minimumLevel): array
    {
        $directory = $this->directory . DIRECTORY_SEPARATOR . $minimumLevel;

        $logger = new Logger($directory, $minimumLevel);
        $logger->info('the-info-record');
        $logger->error('the-error-record');

        return $this->messagesIn($directory);
    }

    public function testARaisedThresholdDropsInfoAndKeepsErrors(): void
    {
        self::assertSame(
            ['the-error-record'],
            $this->messagesAt('warning'),
            'warning must drop info and keep error.',
        );

        self::assertSame(
            ['the-error-record'],
            $this->messagesAt('error'),
            'error must drop info and keep error.',
        );
    }

    public function testTheDefaultKeepsEverything(): void
    {
        self::assertSame(
            ['the-info-record', 'the-error-record'],
            $this->messagesAt('debug'),
            'debug must keep both records, in the order they were written.',
        );
    }

    /**
     * An unrecognised setting is the permissive direction. `LOG_LEVEL=verbose` is a typo; the
     * consequence of honouring it literally would be an empty log on the host that needed one.
     */
    public function testAnUnrecognisedThresholdKeepsEverything(): void
    {
        self::assertSame(
            ['the-info-record', 'the-error-record'],
            $this->messagesAt('verbose'),
            'An unknown level must fall back to debug, not to silence.',
        );
    }

    /**
     * The constructor's second argument is optional so the four existing `new Logger($dir)` calls
     * keep their old behaviour. This pins that.
     */
    public function testTheSingleArgumentConstructionKeepsEverything(): void
    {
        $logger = new Logger($this->directory);
        $logger->info('the-info-record');
        $logger->error('the-error-record');

        self::assertCount(
            2,
            $this->messagesIn($this->directory),
            'A one-argument Logger must keep both records.',
        );
    }
}
