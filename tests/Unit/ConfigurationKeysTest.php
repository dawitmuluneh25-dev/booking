<?php

declare(strict_types=1);

namespace Tests\Unit;

use App\Bootstrap\Config;
use App\Bootstrap\ConfigurationCheck;
use PHPUnit\Framework\TestCase;

/**
 * MD-02: `config:check` validates the keys the file documents, not five of them.
 *
 * The finding behind this test was not a bug in a check — it was the absence of twenty-seven checks
 * while `.env.example` documented thirty-two keys, and the two that mattered most were among the
 * missing: `RETENTION_SCHEDULE_ACTIVE`, which decides whether patient data is purged on a schedule,
 * and `NOTIFY_DRIVER`, which decides whether a message the outbox marks `sent` was sent. A count of
 * "4 of 32" is a maintenance problem dressed as a coverage number, and the fix has to survive the
 * next person adding a key.
 *
 * So the first test here is not about any particular check. It is that `ConfigurationCheck::KEYS` and
 * `.env.example` are the same list, in the same order — the one assertion that stops this drifting
 * back to five.
 */
final class ConfigurationKeysTest extends TestCase
{
    /** @var array<string, string|false> */
    private array $originals = [];

    protected function tearDown(): void
    {
        foreach ($this->originals as $key => $value) {
            // Restored to exactly what it was: the suite sets DB_NAME in phpunit.xml, and clearing an
            // env var here would silently repoint every later test at the database in `.env`.
            if ($value === false) {
                putenv($key);
            } else {
                putenv($key . '=' . $value);
            }
        }

        $this->originals = [];
    }

    private function remember(string $key): void
    {
        if (!array_key_exists($key, $this->originals)) {
            $this->originals[$key] = getenv($key);
        }
    }

    private function set(string $key, string $value): void
    {
        $this->remember($key);
        putenv($key . '=' . $value);
    }

    private function unset(string $key): void
    {
        $this->remember($key);
        putenv($key);
    }

    private function config(): Config
    {
        return new Config(dirname(__DIR__, 2));
    }

    /** @return array{level: string, detail: string} */
    private function finding(string $key): array
    {
        foreach (ConfigurationCheck::inspect($this->config()) as $finding) {
            if ($finding['name'] === $key) {
                return ['level' => $finding['level'], 'detail' => $finding['detail']];
            }
        }

        self::fail('ConfigurationCheck produced no ' . $key . ' finding at all.');
    }

    /** @return list<string> */
    private function documentedInEnvExample(): array
    {
        $contents = file_get_contents(dirname(__DIR__, 2) . '/.env.example');

        if ($contents === false) {
            self::fail('.env.example is missing; it is the documentation this table is checked against.');
        }

        preg_match_all('/^([A-Z][A-Z0-9_]*)=/m', $contents, $matches);

        return $matches[1];
    }

    public function testTheTableIsExactlyTheKeyListTheFileDocuments(): void
    {
        $documented = $this->documentedInEnvExample();
        $inspected = array_column(ConfigurationCheck::KEYS, 'key');

        self::assertSame(
            $documented,
            $inspected,
            'Every documented key must be inspected, in the order the file documents them — and nothing'
            . ' else may be, because a check for a key that does not exist is a check nobody can act on.'
        );
        self::assertCount(32, $documented, 'the documented surface, counted');
    }

    public function testEveryDocumentedKeyProducesExactlyOneFinding(): void
    {
        $findings = ConfigurationCheck::inspect($this->config());
        $names = array_column($findings, 'name');

        self::assertSame(array_column(ConfigurationCheck::KEYS, 'key'), $names, 'one line per key, in order');
        self::assertSame(count($names), count(array_unique($names)), 'no key may be reported twice');

        foreach ($findings as $finding) {
            self::assertContains(
                $finding['level'],
                [ConfigurationCheck::OK, ConfigurationCheck::WARNING, ConfigurationCheck::ERROR],
                $finding['name'] . ' carries a level the report does not understand',
            );
            self::assertNotSame('', trim($finding['detail']), $finding['name'] . ' must say something');
        }
    }

    /** An absent key with no default is the one case that has to stop a boot. */
    public function testARequiredKeyThatIsAbsentIsAnError(): void
    {
        $this->unset('DB_NAME');

        $finding = $this->finding('DB_NAME');

        self::assertSame(ConfigurationCheck::ERROR, $finding['level']);
        self::assertStringContainsString('no default', $finding['detail']);
    }

    /**
     * `APP_URL` has a default, and the default is a development machine. In production that is not a
     * fallback, it is a broken link in every message the system sends.
     */
    public function testAProductionDefaultIsAWarningInProductionAndUnremarkableOutsideIt(): void
    {
        $this->set('APP_ENV', 'production');
        $this->unset('APP_URL');

        $production = $this->finding('APP_URL');
        self::assertSame(ConfigurationCheck::WARNING, $production['level']);
        self::assertStringContainsString('http://localhost:8000', $production['detail']);

        $this->set('APP_ENV', 'local');
        self::assertSame(ConfigurationCheck::OK, $this->finding('APP_URL')['level']);
    }

    /** A near-miss on the environment name is treated as "not production" — the weaker direction. */
    public function testAnEnvironmentNameTypoIsAnErrorBecauseItSilentlyMeansNotProduction(): void
    {
        $this->set('APP_ENV', 'prod');

        $finding = $this->finding('APP_ENV');

        self::assertSame(ConfigurationCheck::ERROR, $finding['level']);
        self::assertStringContainsString('not-production', $finding['detail']);
    }

    public function testAProductionUrlThatPointsAtThisMachineIsRejected(): void
    {
        $this->set('APP_ENV', 'production');
        $this->set('APP_URL', 'http://localhost:8000');

        self::assertSame(ConfigurationCheck::ERROR, $this->finding('APP_URL')['level']);

        $this->set('APP_URL', 'https://booking.hakimerad.com');
        self::assertSame(ConfigurationCheck::OK, $this->finding('APP_URL')['level']);
    }

    public function testATimezonePhpCannotParseIsRejected(): void
    {
        $this->set('APP_TIMEZONE', 'Africa/Addis_Ababa');
        self::assertSame(ConfigurationCheck::OK, $this->finding('APP_TIMEZONE')['level']);

        $this->set('APP_TIMEZONE', 'Mars/Olympus');
        self::assertSame(ConfigurationCheck::ERROR, $this->finding('APP_TIMEZONE')['level']);
    }

    /** `Env::int()` turns a typo into the default without a word; this is where the typo is visible. */
    public function testANonNumericPortIsRejectedRatherThanSilentlyBecoming3306(): void
    {
        $this->set('DB_PORT', '33o6');

        $finding = $this->finding('DB_PORT');

        self::assertSame(ConfigurationCheck::ERROR, $finding['level']);
        self::assertStringContainsString('3306', $finding['detail']);

        $this->set('DB_PORT', '3307');
        self::assertSame(ConfigurationCheck::OK, $this->finding('DB_PORT')['level']);
    }

    public function testACharsetOtherThanUtf8mb4IsRejected(): void
    {
        $this->set('DB_CHARSET', 'latin1');

        self::assertSame(ConfigurationCheck::ERROR, $this->finding('DB_CHARSET')['level']);
    }

    /**
     * The seven-year period is a promise in the privacy notice, and `Config` floors the value at one
     * day — so a short value would redact a record after a week while the report said nothing.
     */
    public function testARetentionPeriodBelowTheDocumentedMinimumIsRejected(): void
    {
        $this->set('RETENTION_DAYS', '7');

        $finding = $this->finding('RETENTION_DAYS');

        self::assertSame(ConfigurationCheck::ERROR, $finding['level']);
        self::assertStringContainsString(
            '2557',
            $finding['detail'],
            'the number Legal directed is the reference point',
        );

        $this->set('RETENTION_DAYS', '2557');
        self::assertSame(ConfigurationCheck::OK, $this->finding('RETENTION_DAYS')['level']);
    }

    /** A flag the application cannot parse is off — the safe direction, but not the written one. */
    public function testAnUnparseableBooleanIsRejectedRatherThanReadAsFalse(): void
    {
        $this->set('RETENTION_SCHEDULE_ACTIVE', 'maybe');

        $finding = $this->finding('RETENTION_SCHEDULE_ACTIVE');

        self::assertSame(ConfigurationCheck::ERROR, $finding['level']);
        self::assertStringContainsString('not what was written', $finding['detail']);

        $this->set('RETENTION_SCHEDULE_ACTIVE', 'true');
        self::assertSame(ConfigurationCheck::OK, $this->finding('RETENTION_SCHEDULE_ACTIVE')['level']);
    }

    /**
     * The notification verdict is asked of `DeliveryReadiness`, not restated here — one rule, two
     * callers, so `config:check` and `notify:preflight` cannot disagree about whether a message would
     * be delivered. It is a warning even in production: a booking system that will not start because
     * e-mail is unconfigured is worse for a patient than one that records the failure per message.
     */
    public function testTheNotificationVerdictComesFromTheTransportReadinessRule(): void
    {
        $this->set('APP_ENV', 'production');
        $this->set('NOTIFY_DRIVER', 'brevo');
        $this->unset('NOTIFY_BREVO_API_KEY');

        $finding = $this->finding('NOTIFY_DRIVER');

        self::assertSame(ConfigurationCheck::WARNING, $finding['level']);
        self::assertStringContainsString('NOTIFY_BREVO_API_KEY', $finding['detail']);

        $this->set('NOTIFY_DRIVER', 'carrier-pigeon');
        self::assertStringContainsString('not one of log, http or brevo', $this->finding('NOTIFY_DRIVER')['detail']);

        $this->set('NOTIFY_DRIVER', 'log');
        $this->set('APP_ENV', 'local');
        self::assertSame(
            ConfigurationCheck::OK,
            $this->finding('NOTIFY_DRIVER')['level'],
            'log is right in development',
        );
    }

    /** A level the logger cannot parse falls back to `debug` — the permissive direction, in production. */
    public function testAnUnknownLogLevelIsAnErrorInProductionOnly(): void
    {
        $this->set('LOG_LEVEL', 'warn');
        $this->set('APP_ENV', 'local');
        self::assertSame(ConfigurationCheck::WARNING, $this->finding('LOG_LEVEL')['level']);

        $this->set('APP_ENV', 'production');
        $finding = $this->finding('LOG_LEVEL');
        self::assertSame(ConfigurationCheck::ERROR, $finding['level']);
        self::assertStringContainsString('debug', $finding['detail']);

        $this->set('LOG_LEVEL', 'warning');
        self::assertSame(ConfigurationCheck::OK, $this->finding('LOG_LEVEL')['level']);
    }

    /** A key of the wrong length decrypts nothing, and the discovery would be the 03:00 dump. */
    public function testABackupKeyThatIsNotALengthTheCipherAcceptsIsRejected(): void
    {
        $this->set('BACKUP_ENCRYPTION_KEY', 'not-a-key');

        self::assertSame(ConfigurationCheck::ERROR, $this->finding('BACKUP_ENCRYPTION_KEY')['level']);

        $this->unset('BACKUP_ENCRYPTION_KEY');
        self::assertSame(
            ConfigurationCheck::OK,
            $this->finding('BACKUP_ENCRYPTION_KEY')['level'],
            'unencrypted dumps are a supported state, and `db:backup --require-encryption` is how it fails closed',
        );
    }

    public function testAnUnsupportedDocumentTypeIsRejectedWithTheCataloguesOwnWords(): void
    {
        $this->set('DOCUMENT_TYPES', 'pdf,exe');

        $finding = $this->finding('DOCUMENT_TYPES');

        self::assertSame(ConfigurationCheck::ERROR, $finding['level']);
        self::assertStringContainsString('exe', $finding['detail']);
    }

    /** `documentMaxBytes()` clamps silently, so the value written and the value in force can differ. */
    public function testADocumentLimitOutsideTheAcceptedRangeIsReportedRatherThanClampedInSilence(): void
    {
        $this->set('DOCUMENT_MAX_BYTES', '99');

        self::assertSame(ConfigurationCheck::WARNING, $this->finding('DOCUMENT_MAX_BYTES')['level']);

        $this->set('DOCUMENT_MAX_BYTES', '15728640');
        self::assertSame(ConfigurationCheck::OK, $this->finding('DOCUMENT_MAX_BYTES')['level']);
    }

    /** The report has to be able to name what would stop a boot, and only that. */
    public function testErrorsCarryOnlyTheErrorLevelFindings(): void
    {
        $this->set('APP_ENV', 'production');
        $this->set('SESSION_SECURE', 'false');

        $errors = ConfigurationCheck::errors(ConfigurationCheck::inspect($this->config()));

        self::assertContains('SESSION_SECURE: false in production — the session cookie would travel over plain'
            . ' HTTP, and the browser would send it back to any http:// link to the same host', $errors);

        foreach ($errors as $error) {
            self::assertStringNotContainsString('absent — the documented default', $error, 'a default is not an error');
        }
    }
}
