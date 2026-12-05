<?php

declare(strict_types=1);

namespace App\Bootstrap;

use App\Notifications\DeliveryReadiness;
use App\Support\BackupCipher;
use InvalidArgumentException;

/**
 * The configuration facts that decide whether this installation may serve traffic.
 *
 * These were warnings in a checklist and assertions nowhere. That gap had a cost: `.env` carried
 * `APP_DEBUG=true` on a machine that was being treated as production-like, and the only thing that
 * would have noticed is a person reading the file. A debug error page on this application prints a
 * stack trace, the SQL, and the file paths of a clinical system — it is not a cosmetic setting.
 *
 * Two callers share this class, and they must agree:
 *   - `Application::boot()` refuses to start when there is an error, so a misconfigured host fails
 *     at the first request rather than at the first patient.
 *   - `bin/console config:check` prints the same findings and exits non-zero, which is what makes
 *     the deploy gate in `deploy.sh` meaningful and what lets an operator see the problem on a host
 *     that is not booting.
 *
 * A finding is an `error` only when the answer is unambiguous. `APP_SECRET` missing in production is
 * a warning: `Config::appSecret()` derives a documented fallback from values the installation already
 * holds, so the application works and is weaker, and calling that fatal would train people to set a
 * fake value to silence it. Everything here is a fact about the environment, never a guess about
 * intent.
 *
 * **Every documented key, not five of them (MD-02).** This class used to inspect five names —
 * `APP_DEBUG`, `SESSION_SECURE`, `APP_SECRET`, `DB_NAME`, `DOCUMENT_STORAGE_PATH` — while
 * `.env.example` documents thirty-two. The other twenty-seven were checked by nobody, and the two
 * that mattered most were among them: `RETENTION_SCHEDULE_ACTIVE`, the flag that decides whether
 * patient data is purged on a schedule, and `NOTIFY_DRIVER`, which decides whether a message that the
 * outbox marks `sent` was sent. `KEYS` below is that missing list, one entry per documented key, each
 * with a policy that says what its absence means. `ConfigurationKeysTest` fails if the table and
 * `.env.example` ever disagree, so this cannot rot back to five.
 *
 * The policies are deliberately not uniform, because "missing" means different things:
 *   - `REQUIRED` — the application cannot connect without it, so absence is an error.
 *   - `PRODUCTION` — has a working default, but a default that is wrong the moment the host is not a
 *     development machine. Absence is a finding in production and unremarkable everywhere else.
 *   - `DEFAULTED` — absent means the documented default applies. Reported as OK **with the default
 *     named**, because "OK" on an unset key is only honest if the output says what is in force.
 */
final class ConfigurationCheck
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const OK = 'ok';

    /** Absence is an error: no usable default exists. */
    public const REQUIRED = 'required';

    /** Absence is a warning in production and unremarkable elsewhere. */
    public const PRODUCTION = 'production';

    /** Absence is fine: a documented default applies, and the report names it. */
    public const DEFAULTED = 'defaulted';

    /**
     * `.env.example`, transcribed — every key the file documents, in its order.
     *
     * `fallback` is what the code uses when the key is absent, quoted as an operator would read it.
     * It is stated here rather than derived from `Config` because the point of the report is to say
     * what is in force even when the getter that would tell us also has to be trusted; where a getter
     * clamps or overrides, the comment on that key says so.
     *
     * @var list<array{key: string, policy: string, fallback: string}>
     */
    public const KEYS = [
        ['key' => 'APP_NAME', 'policy' => self::DEFAULTED, 'fallback' => '"Booking"'],
        ['key' => 'APP_ENV', 'policy' => self::DEFAULTED, 'fallback' => 'production'],
        ['key' => 'APP_DEBUG', 'policy' => self::DEFAULTED, 'fallback' => 'false'],
        ['key' => 'APP_URL', 'policy' => self::PRODUCTION, 'fallback' => 'http://localhost:8000'],
        ['key' => 'APP_SECRET', 'policy' => self::DEFAULTED, 'fallback' => 'derived from the database credentials'],
        ['key' => 'APP_TIMEZONE', 'policy' => self::DEFAULTED, 'fallback' => 'UTC'],
        ['key' => 'DB_HOST', 'policy' => self::PRODUCTION, 'fallback' => '127.0.0.1'],
        ['key' => 'DB_PORT', 'policy' => self::PRODUCTION, 'fallback' => '3306'],
        ['key' => 'DB_NAME', 'policy' => self::REQUIRED, 'fallback' => '(none — the connection is refused)'],
        ['key' => 'DB_USER', 'policy' => self::REQUIRED, 'fallback' => '(none — the connection is refused)'],
        ['key' => 'DB_PASSWORD', 'policy' => self::PRODUCTION, 'fallback' => '(empty)'],
        ['key' => 'DB_CHARSET', 'policy' => self::PRODUCTION, 'fallback' => 'utf8mb4'],
        ['key' => 'SESSION_NAME', 'policy' => self::DEFAULTED, 'fallback' => 'booking_session'],
        ['key' => 'SESSION_LIFETIME', 'policy' => self::DEFAULTED, 'fallback' => '7200 seconds'],
        ['key' => 'SESSION_SECURE', 'policy' => self::DEFAULTED, 'fallback' => 'false'],
        ['key' => 'LOG_LEVEL', 'policy' => self::DEFAULTED, 'fallback' => 'warning in production, debug elsewhere'],
        ['key' => 'NOTIFY_DRIVER', 'policy' => self::DEFAULTED, 'fallback' => 'log'],
        ['key' => 'NOTIFY_HTTP_URL', 'policy' => self::DEFAULTED, 'fallback' => '(empty — the http driver needs it)'],
        ['key' => 'NOTIFY_HTTP_TOKEN', 'policy' => self::DEFAULTED, 'fallback' => '(empty — the http driver needs it)'],
        ['key' => 'NOTIFY_HTTP_TIMEOUT', 'policy' => self::DEFAULTED, 'fallback' => '5 seconds'],
        ['key' => 'NOTIFY_BREVO_API_KEY', 'policy' => self::DEFAULTED, 'fallback' => '(empty — brevo needs it)'],
        ['key' => 'NOTIFY_BREVO_SENDER', 'policy' => self::DEFAULTED, 'fallback' => 'notifications@hakimerad.com'],
        ['key' => 'NOTIFY_BREVO_SENDER_NAME', 'policy' => self::DEFAULTED, 'fallback' => 'HakimeRAD'],
        ['key' => 'NOTIFY_PRODUCTION_APPROVED', 'policy' => self::DEFAULTED, 'fallback' => 'false (nothing is sent)'],
        ['key' => 'RETENTION_DAYS', 'policy' => self::DEFAULTED, 'fallback' => '2557 days'],
        ['key' => 'BACKUP_ENCRYPTION_KEY', 'policy' => self::DEFAULTED, 'fallback' => '(empty — unencrypted dumps)'],
        ['key' => 'BACKUP_RECOVERY_KEY_FILE', 'policy' => self::DEFAULTED, 'fallback' => '(empty — no copy, D-08)'],
        ['key' => 'RETENTION_SCHEDULE_ACTIVE', 'policy' => self::DEFAULTED, 'fallback' => 'false (no schedule runs)'],
        ['key' => 'DOCUMENT_STORAGE_PATH', 'policy' => self::DEFAULTED, 'fallback' => 'var/private-uploads'],
        ['key' => 'DOCUMENT_MAX_BYTES', 'policy' => self::DEFAULTED, 'fallback' => '15728640 (15 MiB)'],
        ['key' => 'DOCUMENT_TYPES', 'policy' => self::DEFAULTED, 'fallback' => 'pdf, jpg, jpeg, png'],
        ['key' => 'TRACKING_LINK_TTL_MINUTES', 'policy' => self::DEFAULTED, 'fallback' => '1440 minutes'],
    ];

    /**
     * Keys whose own check answers the empty case, because "absent" there is not a fallback but a
     * different sentence: a secret that is set but empty is weaker in production, and three
     * notification keys are legitimately empty until the driver that needs them is chosen. Every
     * other key falls through to `absent()`, which states the policy and the value in force.
     *
     * @var list<string>
     */
    private const ABSENCE_IS_ITS_OWN_ANSWER = [
        'APP_SECRET',
        'NOTIFY_HTTP_URL',
        'NOTIFY_HTTP_TOKEN',
        'NOTIFY_BREVO_API_KEY',
    ];

    /**
     * @return list<array{name: string, level: string, detail: string}>
     */
    public static function inspect(Config $config): array
    {
        $findings = [];

        foreach (self::KEYS as $entry) {
            $verdict = self::inspectKey($config, $entry['key'], $entry['policy'], $entry['fallback']);

            $findings[] = self::finding($entry['key'], $verdict['level'], $verdict['detail']);
        }

        return $findings;
    }

    /**
     * @return array{level: string, detail: string}
     */
    private static function inspectKey(Config $config, string $key, string $policy, string $fallback): array
    {
        $production = $config->isProduction();
        $raw = trim((string) Env::get($key, ''));

        if ($raw === '' && !in_array($key, self::ABSENCE_IS_ITS_OWN_ANSWER, true)) {
            return self::absent($policy, $production, $fallback);
        }

        $verdict = match ($key) {
            'APP_ENV' => self::environmentName($raw),
            'APP_DEBUG' => $production && $config->debug()
                ? self::error(
                    'true in production — a stack trace, the SQL and the file paths would be rendered to'
                    . ' whoever triggers the error'
                )
                : self::ok($config->debug() ? 'true (not production)' : 'false'),
            'APP_URL' => self::appUrl($raw, $production),
            'APP_SECRET' => $raw !== ''
                ? self::ok('set')
                : ($production
                    ? self::warning(
                        'not set — the account-request throttle key is derived from the database password'
                        . ' and base URL, which is documented but weaker than a generated secret'
                    )
                    : self::ok('not set (not production)')),
            'APP_TIMEZONE' => self::timezone($raw),
            'DB_HOST' => str_contains($raw, '://')
                ? self::error('"' . $raw . '" looks like a DSN — this key takes a host name, not a URL')
                : self::ok($raw),
            'DB_PORT' => self::port($raw),
            'DB_NAME', 'DB_USER' => self::ok('set'),
            'DB_PASSWORD' => $raw !== ''
                ? self::ok('set')
                : ($production
                    ? self::warning(
                        'empty in production — the connection would rely on the server accepting an'
                        . ' unauthenticated user, which no managed host does'
                    )
                    : self::ok('empty (not production)')),
            'DB_CHARSET' => strtolower($raw) === 'utf8mb4'
                ? self::ok('utf8mb4')
                : self::error(
                    '"' . $raw . '" — the schema is utf8mb4 throughout, and a connection in another'
                    . ' charset mangles every patient name outside ASCII'
                ),
            'SESSION_NAME' => preg_match('/^[A-Za-z0-9_]+$/', $raw) === 1
                ? self::ok($raw)
                : self::error('"' . $raw . '" — PHP accepts only letters, digits and underscore in a session name'),
            'SESSION_LIFETIME' => self::positive($raw, 60, 'sessions would expire almost immediately'),
            'SESSION_SECURE' => $production && !$config->sessionSecure()
                ? self::error(
                    'false in production — the session cookie would travel over plain HTTP, and the'
                    . ' browser would send it back to any http:// link to the same host'
                )
                : self::ok($config->sessionSecure() ? 'true' : 'false (not production)'),
            'LOG_LEVEL' => self::logLevel($raw, $production),
            'NOTIFY_DRIVER' => self::notificationPath($config, $production, $raw),
            'NOTIFY_HTTP_URL' => self::optionalUrl($raw, 'the http driver would have nowhere to post'),
            // The three notification keys are reported as empty rather than absent: until a driver is
            // chosen, empty is the correct value, and the driver row is where the verdict belongs.
            'NOTIFY_HTTP_TOKEN' => self::ok($raw === '' ? 'empty — the driver row says whether it is required' : 'set'),
            'NOTIFY_HTTP_TIMEOUT' => self::positive($raw, 1, 'a zero timeout aborts every send'),
            'NOTIFY_BREVO_API_KEY' => self::ok($raw === '' ? 'empty — the driver row says if it is required' : 'set'),
            'NOTIFY_BREVO_SENDER' => $raw === ''
                ? self::ok('empty (the brevo driver is not in use)')
                : self::email($raw),
            'NOTIFY_BREVO_SENDER_NAME' => self::ok($raw),
            'NOTIFY_PRODUCTION_APPROVED' => self::boolean($raw, 'false — nothing leaves the host'),
            'RETENTION_DAYS' => self::retentionDays($raw),
            'BACKUP_ENCRYPTION_KEY' => self::backupKey($raw),
            'BACKUP_RECOVERY_KEY_FILE' => self::recoveryCopy($raw),
            'RETENTION_SCHEDULE_ACTIVE' => self::boolean($raw, 'false — the schedule does not run'),
            'DOCUMENT_STORAGE_PATH' => self::storagePath($config),
            'DOCUMENT_MAX_BYTES' => self::maxBytes($raw),
            'DOCUMENT_TYPES' => self::documentTypes($config),
            'TRACKING_LINK_TTL_MINUTES' => self::positive($raw, 1, 'a status link would expire before it is read'),
            default => self::ok('set'),
        };

        return $verdict;
    }

    /**
     * What an absent key means, per its policy.
     *
     * `DEFAULTED` is reported as OK rather than omitted, because a report that only lists problems
     * cannot be read as "these thirty-two were checked". The default is named so the line is a fact
     * rather than a reassurance.
     *
     * @return array{level: string, detail: string}
     */
    private static function absent(string $policy, bool $production, string $fallback): array
    {
        return match ($policy) {
            self::REQUIRED => self::error(
                'absent, and there is no default: ' . $fallback . '. Set it in `.env` — this is the'
                . ' difference between a connection and a crash on the first query.'
            ),
            self::PRODUCTION => $production
                ? self::warning(
                    'absent in production — the documented default is ' . $fallback . ', which is a'
                    . ' development value. Set it explicitly so a host change is a decision rather than'
                    . ' an inheritance.'
                )
                : self::ok('absent — the documented default is ' . $fallback),
            default => self::ok('absent — the documented default is ' . $fallback),
        };
    }

    /** `APP_ENV` is compared for the exact string, so a near-miss is treated as "not production". */
        /** @return array{level: string, detail: string} */
    private static function environmentName(string $raw): array
    {
        if (in_array($raw, ['local', 'staging', 'production'], true)) {
            return self::ok($raw);
        }

        return self::error(
            '"' . $raw . '" is not one of local, staging or production. `isProduction()` compares for the'
            . ' exact string, so this spelling is treated as not-production — which permits a debug error'
            . ' page and an insecure session cookie on a host that believes it is production.'
        );
    }

        /** @return array{level: string, detail: string} */
    private static function appUrl(string $raw, bool $production): array
    {
        if (filter_var($raw, FILTER_VALIDATE_URL) === false) {
            return self::error('"' . $raw . '" is not a URL — status links and notification bodies are built from it');
        }

        if (!$production) {
            return self::ok($raw);
        }

        $host = strtolower((string) parse_url($raw, PHP_URL_HOST));

        if (in_array($host, ['localhost', '127.0.0.1', '::1', ''], true)) {
            return self::error(
                '"' . $raw . '" points at this machine. Every status link sent to a patient would open'
                . ' nothing — and the account-request throttle keys on this value, so changing it later'
                . ' resets that counter.'
            );
        }

        return self::ok($raw);
    }

        /** @return array{level: string, detail: string} */
    private static function timezone(string $raw): array
    {
        try {
            new \DateTimeZone($raw);
        } catch (\Exception) {
            return self::error(
                '"' . $raw . '" is not a timezone PHP knows. An accidental offset shifts every appointment'
                . ' time and every audit timestamp, silently and consistently.'
            );
        }

        return self::ok($raw);
    }

    /**
     * `Env::int()` falls back to the default on anything that is not numeric, so a typo is not an
     * error the application can see — it is a value that disappears. This is where it is visible.
     */
        /** @return array{level: string, detail: string} */
    private static function port(string $raw): array
    {
        if (preg_match('/^\d{1,5}$/', $raw) !== 1) {
            return self::error('"' . $raw . '" is not a port number — the connection would fall back to 3306 silently');
        }

        $port = (int) $raw;

        return $port >= 1 && $port <= 65535
            ? self::ok($raw)
            : self::error('"' . $raw . '" is outside 1–65535, so nothing can listen on it');
    }

        /** @return array{level: string, detail: string} */
    private static function positive(string $raw, int $minimum, string $why): array
    {
        if (preg_match('/^-?\d+$/', $raw) !== 1) {
            return self::error('"' . $raw . '" is not a whole number — the documented default would be used instead');
        }

        $value = (int) $raw;

        return $value >= $minimum
            ? self::ok($raw)
            : self::error('"' . $raw . '" is below the minimum of ' . $minimum . ': ' . $why);
    }

        /** @return array{level: string, detail: string} */
    private static function boolean(string $raw, string $whenFalse): array
    {
        $parsed = filter_var($raw, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE);

        if ($parsed === null) {
            return self::error(
                '"' . $raw . '" is not a boolean. The application reads this as ' . $whenFalse . ', which'
                . ' is not what was written — use true or false.'
            );
        }

        return self::ok($parsed ? 'true' : 'false');
    }

        /** @return array{level: string, detail: string} */
    private static function email(string $raw): array
    {
        return filter_var($raw, FILTER_VALIDATE_EMAIL) === false
            ? self::error('"' . $raw . '" is not an address — Brevo rejects a send with an'
                . ' unverified or malformed sender')
            : self::ok($raw);
    }

        /** @return array{level: string, detail: string} */
    private static function optionalUrl(string $raw, string $consequence): array
    {
        if ($raw === '') {
            return self::ok('empty (the http driver is not in use)');
        }

        return filter_var($raw, FILTER_VALIDATE_URL) === false
            ? self::error('"' . $raw . '" is not a URL — ' . $consequence)
            : self::ok($raw);
    }

    /**
     * An unrecognised level is not ignored — `Logger` falls back to `debug`, the permissive direction,
     * which is the opposite of what somebody typing `warn` intended and writes records carrying a
     * patient reference. In production that is the same class of mistake as `APP_DEBUG=true`; outside
     * it, it is only noise.
     */
        /** @return array{level: string, detail: string} */
    private static function logLevel(string $raw, bool $production): array
    {
        $levels = ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'];
        $normalised = strtolower($raw);

        if (in_array($normalised, $levels, true)) {
            return self::ok($normalised);
        }

        $detail = '"' . $raw . '" is not one of ' . implode(', ', $levels) . '. An unrecognised level falls'
            . ' back to debug — everything, including records that carry a patient reference.';

        return $production ? self::error($detail) : self::warning($detail);
    }

    /**
     * Whether the configured notification path could put a message in front of a person — asked of
     * `DeliveryReadiness`, the same class the transport factory and `notify:preflight` use. Repeating
     * its rules here would create a second opinion about whether a message would be delivered, and the
     * two would disagree the first time a driver was added.
     *
     * It is a warning rather than an error even in production: a booking system that refuses to start
     * because e-mail is unconfigured is worse for a patient than one that records the failure per
     * message. `notify:preflight` is the command that refuses.
     */
        /** @return array{level: string, detail: string} */
    private static function notificationPath(Config $config, bool $production, string $raw): array
    {
        // The raw value, not `Config::notificationDriver()`, because that getter normalises an unknown
        // name to `log` — so asking it would make a typo look like a deliberate choice of the driver
        // that writes messages to a file and lets the outbox mark them sent.
        $known = [DeliveryReadiness::DRIVER_LOG, DeliveryReadiness::DRIVER_HTTP, DeliveryReadiness::DRIVER_BREVO];

        if (!in_array(strtolower($raw), $known, true)) {
            return self::warning(
                '"' . $raw . '" is not one of log, http or brevo, so the application silently uses log:'
                . ' messages are written to var/logs/notifications.log and the outbox marks them sent.'
            );
        }

        $readiness = DeliveryReadiness::assess(
            $config->notificationDriver(),
            $production,
            $config->mailActivationApproved(),
            $config->brevoApiKey() !== '',
            $config->brevoSender() !== '',
            $config->notificationUrl() !== '',
            $config->notificationToken() !== '',
        );

        if (!$readiness['ok']) {
            return self::warning((string) $readiness['reason']);
        }

        $driver = $config->notificationDriver();

        return $readiness['warnings'] === []
            ? self::ok($driver)
            : self::ok($driver . ' — ' . $readiness['warnings'][0]);
    }

    /**
     * The seven-year period is a promise to the patient as well as a Legal instruction, and the code
     * floors it at one day — so `RETENTION_DAYS=7` would redact a medical record after a week while
     * `config:check` said nothing. Thirty days is the documented minimum.
     */
        /** @return array{level: string, detail: string} */
    private static function retentionDays(string $raw): array
    {
        if (preg_match('/^\d+$/', $raw) !== 1) {
            return self::error('"' . $raw . '" is not a number of days — the documented default of 2557 would apply');
        }

        $days = (int) $raw;

        if ($days < 30) {
            return self::error(
                $raw . ' days is below the documented minimum of 30, and far below the 2557 days (seven years)'
                . ' Legal directed on 20 November 2026. Personal data would be redacted long before the'
                . ' period the privacy notice promises, and the notice names the value in force.'
            );
        }

        return self::ok($raw . ' days');
    }

    /**
     * Checked by shape rather than by trying to open an archive: `BackupCipher` refuses a key of the
     * wrong length at the point of use, and the point of use is a scheduled dump at 03:00. A key that
     * is not what `db:backup --key` prints is a key that will not decrypt the archive somebody needed.
     */
        /** @return array{level: string, detail: string} */
    private static function backupKey(string $raw): array
    {
        if ($raw === '') {
            return self::ok('empty — dumps are written unencrypted, and `db:backup --require-encryption` refuses');
        }

        $decoded = base64_decode($raw, true);

        if ($decoded === false || strlen($decoded) !== BackupCipher::KEY_BYTES) {
            return self::error(
                'not a ' . BackupCipher::KEY_BYTES . '-byte base64 key — `php bin/console db:backup --key`'
                . ' prints one, and `BackupCipher` refuses any other length when a dump runs'
            );
        }

        return self::ok('set (' . BackupCipher::KEY_BYTES . ' bytes)');
    }

    /**
     * D-08 wants the independent copy to exist. Its absence is a warning on every run rather than an
     * error, which is the same rule `backup:key-check` applies: losing the host loses the archives,
     * and that is a risk to state, not a reason to refuse to boot.
     */
        /** @return array{level: string, detail: string} */
    private static function recoveryCopy(string $raw): array
    {
        if ($raw === '') {
            return self::warning(
                'absent — the backup key has no independent copy (D-08), so losing this host loses every'
                . ' archive with it. Point it at storage this host does not own.'
            );
        }

        // Used exactly as written, like `KeyCustody` uses it: the value is a path on a host that is
        // deliberately not this one, so resolving it against this root would invent a file name and
        // then report the invention as missing.
        return is_file($raw)
            ? self::ok($raw)
            : self::warning('"' . $raw . '" is not a file this host can read — D-08 asks for a copy it can');
    }

    /**
     * Private clinical uploads inside the document root would be fetchable by URL, which is the one
     * storage mistake that turns a file-upload feature into a disclosure. `Config` already resolves a
     * relative path against the application root; this checks the result.
     *
     * Both sides are normalised before they are compared. They used to be compared as raw strings, so
     * `var/../public/clinical` — which is `public/clinical` — did not look like it started with
     * `public/`, and the guard reported OK on exactly the configuration it exists to reject. A guard a
     * typo can step around is not a guard.
     */
        /** @return array{level: string, detail: string} */
    private static function storagePath(Config $config): array
    {
        $storage = self::normalise($config->documentStoragePath());
        $publicRoot = self::normalise($config->publicRoot());
        $insidePublic = self::inside($storage, $publicRoot);

        // A symlinked storage directory can sit outside the root under one name and inside it under
        // another. Where both paths exist, the resolved forms are the answer.
        if (!$insidePublic && is_dir($storage) && is_dir($publicRoot)) {
            $realStorage = realpath($storage);
            $realPublic = realpath($publicRoot);

            if ($realStorage !== false && $realPublic !== false) {
                $insidePublic = self::inside(self::normalise($realStorage), self::normalise($realPublic));
            }
        }

        if ($insidePublic) {
            return self::error(
                'resolves inside the document root (' . $storage . ') — uploaded clinical documents would'
                . ' be served to anyone who can guess the URL'
            );
        }

        return self::ok($storage);
    }

    /** `documentMaxBytes()` clamps silently, so the written value and the value in force can differ. */
        /** @return array{level: string, detail: string} */
    private static function maxBytes(string $raw): array
    {
        if (preg_match('/^\d+$/', $raw) !== 1) {
            return self::error('"' . $raw . '" is not a byte count — the 15 MiB default would apply');
        }

        $bytes = (int) $raw;

        if ($bytes < 1024) {
            return self::warning($raw . ' bytes is below the 1024-byte floor, so it is clamped up —'
                . ' no upload would be accepted');
        }

        if ($bytes > 64 * 1024 * 1024) {
            return self::warning(
                $raw . ' bytes exceeds the 64 MiB ceiling and is clamped down — the reviewed cap is 15 MiB'
            );
        }

        return self::ok($raw . ' bytes');
    }

        /** @return array{level: string, detail: string} */
    private static function documentTypes(Config $config): array
    {
        try {
            $types = $config->documentTypes();
        } catch (InvalidArgumentException $exception) {
            return self::error($exception->getMessage()
                . ' — it fails at boot rather than widening what may be stored');
        }

        return self::ok(implode(', ', $types->extensions()));
    }

    /** Whether $path is $root or sits beneath it. Both must already be normalised. */
    private static function inside(string $path, string $root): bool
    {
        return $path === $root || str_starts_with($path, $root . '/');
    }

    /**
     * @param list<array{name: string, level: string, detail: string}> $findings
     *
     * @return list<string>
     */
    public static function errors(array $findings): array
    {
        $errors = [];

        foreach ($findings as $finding) {
            if ($finding['level'] === self::ERROR) {
                $errors[] = $finding['name'] . ': ' . $finding['detail'];
            }
        }

        return $errors;
    }

    /** @return array{level: string, detail: string} */
    private static function ok(string $detail): array
    {
        return ['level' => self::OK, 'detail' => $detail];
    }

    /** @return array{level: string, detail: string} */
    private static function warning(string $detail): array
    {
        return ['level' => self::WARNING, 'detail' => $detail];
    }

    /** @return array{level: string, detail: string} */
    private static function error(string $detail): array
    {
        return ['level' => self::ERROR, 'detail' => $detail];
    }

    /** @return array{name: string, level: string, detail: string} */
    private static function finding(string $name, string $level, string $detail): array
    {
        return ['name' => $name, 'level' => $level, 'detail' => $detail];
    }

    /**
     * A path with `.`, `..` and repeated separators resolved, so two spellings of one directory
     * compare equal.
     *
     * A Windows drive (`C:`) and a leading `/` are carried through: dropping either would turn an
     * absolute path into a relative one and compare it against the wrong root. `..` above a rooted
     * path stays at the root; above a relative path it is kept, because `../x` and `x` are not the
     * same directory.
     */
    private static function normalise(string $path): string
    {
        $path = str_replace('\\', '/', $path);

        $prefix = '';
        if (preg_match('#\A[A-Za-z]:#', $path) === 1) {
            $prefix = substr($path, 0, 2);
            $path = substr($path, 2);
        }

        $rooted = str_starts_with($path, '/');

        $segments = [];
        foreach (explode('/', $path) as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }

            if ($segment === '..') {
                if ($segments !== [] && end($segments) !== '..') {
                    array_pop($segments);
                } elseif (!$rooted) {
                    $segments[] = '..';
                }

                continue;
            }

            $segments[] = $segment;
        }

        $normalised = $prefix . ($rooted ? '/' : '') . implode('/', $segments);

        return $normalised === '' ? '.' : $normalised;
    }
}
