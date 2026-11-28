<?php

declare(strict_types=1);

namespace App\Bootstrap;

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
 */
final class ConfigurationCheck
{
    public const ERROR = 'error';

    public const WARNING = 'warning';

    public const OK = 'ok';

    /**
     * @return list<array{name: string, level: string, detail: string}>
     */
    public static function inspect(Config $config): array
    {
        $production = $config->isProduction();
        $findings = [];

        $findings[] = $production && $config->debug()
            ? self::finding(
                'APP_DEBUG',
                self::ERROR,
                'true in production — a stack trace, the SQL and the file paths would be rendered to'
                . ' whoever triggers the error'
            )
            : self::finding('APP_DEBUG', self::OK, $config->debug() ? 'true (not production)' : 'false');

        $findings[] = $production && !$config->sessionSecure()
            ? self::finding(
                'SESSION_SECURE',
                self::ERROR,
                'false in production — the session cookie would travel over plain HTTP, and the'
                . ' browser would send it back to any http:// link to the same host'
            )
            : self::finding('SESSION_SECURE', self::OK, $config->sessionSecure() ? 'true' : 'false (not production)');

        $secret = trim((string) Env::get('APP_SECRET', ''));
        $findings[] = $secret === ''
            ? self::finding(
                'APP_SECRET',
                $production ? self::WARNING : self::OK,
                'not set — the account-request throttle key is derived from the database password'
                . ' and base URL, which is documented but weaker than a generated secret'
            )
            : self::finding('APP_SECRET', self::OK, 'set');

        $findings[] = self::finding(
            'DB_NAME',
            $config->database()['database'] === '' ? self::ERROR : self::OK,
            $config->database()['database'] === '' ? 'empty — there is no database to connect to' : 'set'
        );

        // Private clinical uploads inside the document root would be fetchable by URL, which is the
        // one storage mistake that turns a file-upload feature into a disclosure. `Config` already
        // resolves a relative path against the application root; this checks the result.
        $storage = self::normalise($config->documentStoragePath());
        $publicRoot = rtrim(self::normalise($config->publicRoot()), '/') . '/';
        $insidePublic = str_starts_with($storage, $publicRoot);

        $findings[] = self::finding(
            'DOCUMENT_STORAGE_PATH',
            $insidePublic ? self::ERROR : self::OK,
            $insidePublic
                ? 'resolves inside the document root (' . $storage . ') — uploaded clinical documents'
                . ' would be served to anyone who can guess the URL'
                : $storage
        );

        return $findings;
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

    /** @return array{name: string, level: string, detail: string} */
    private static function finding(string $name, string $level, string $detail): array
    {
        return ['name' => $name, 'level' => $level, 'detail' => $detail];
    }

    private static function normalise(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
