<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;
use InvalidArgumentException;

/**
 * HR-ENG-DEC-R1-003 D-10's credential register, and the arithmetic that makes it a gate.
 *
 * D-10 defers routine rotation as a *blocker* and then requires three things anyway: a named owner for
 * every secret, immediate rotation on any of five named events, and "a maximum 90-day rotation interval
 * for hosting, database, SMTP, and API credentials" in production. A policy that exists only in a
 * decision record is not a control; what this class adds is the part a machine can hold you to.
 *
 * Three properties are deliberate:
 *
 *   - **It never reads a value.** Every question is about the *register* — is there an entry, an owner,
 *     a rotation date — never about the secret. A report that echoed a credential would be the leak it
 *     was written to prevent, so `configured` is a boolean and nothing more.
 *   - **`null` is not "compliant".** A credential with no rotation on record is `unrecorded`, not `ok`.
 *     Every credential in this system is currently unrecorded, and the honest reading of that is a gap
 *     to close, not a green row.
 *   - **Issuance is not rotation, and both are dates.** `issued_on` is the day the current value first
 *     went into service; `rotated_on` is the day it replaced an earlier one. They are separate fields
 *     because a credential on a brand-new production environment has been issued and has never been
 *     rotated, and recording that as a rotation would put a replacement in the history that never
 *     happened. The interval runs from whichever date exists, and the sentence says which it used, so
 *     a five-day-old secret is not a permanent gap and a hundred-day-old one is not quietly compliant.
 *   - **A secret that is not in service has nothing to rotate.** `deferred` records that a named
 *     decision has taken a credential out of production's path — `NOTIFY_BREVO_API_KEY` under D-09 is
 *     the only one — and carries the decision, the reason and a review date. It is not an exemption
 *     from D-10: it expires, and when it does the row returns to being an ordinary rotation gap. A
 *     deferral that could not lapse would be the override flag §3.3 of the decision record forbids,
 *     wearing a different name.
 *   - **The backup key is not on the calendar.** D-10's archive rule outranks the 90 days: a key that
 *     encrypts archives still within retention may not be destroyed to satisfy an interval. The entry
 *     carries a null interval and the archive question is answered separately, from the filenames.
 *
 * What it cannot do is stated here rather than discovered in an audit: it cannot see whether a panel
 * password was changed, whether a value was reused from another system, or whether a custodian exists.
 * Those are attestations. The register records the field, and leaves it empty when nobody has attested.
 */
final class CredentialInventory
{
    /** D-10: "a maximum 90-day rotation interval for hosting, database, SMTP, and API credentials". */
    public const ROTATION_INTERVAL_DAYS = 90;

    /**
     * How close to the due date counts as a warning.
     *
     * A fortnight, because the rotation itself is an act by a person on a hosting panel and the last
     * week is when that act collides with everything else. A warning that arrives on the due date is a
     * warning that arrives when there is nothing left to do with it.
     */
    public const DUE_SOON_DAYS = 14;

    /** @var list<string> */
    public const SOURCES = ['env', 'external'];

    /** @var list<string> */
    public const KINDS = ['application', 'api', 'backup-key', 'database', 'hosting'];

    /**
     * @var list<array{
     *     key: string,
     *     source: string,
     *     kind: string,
     *     function: string,
     *     office: string,
     *     custodian: ?string,
     *     interval_days: ?int,
     *     rotated_on: ?string,
     *     issued_on: ?string,
     *     rotation_requested_on: ?string,
     *     deferred: ?array{
 *         decision: string,
 *         reason: string,
 *         review_by: string,
 *         ends_when: array<string, string>
 *     }
     * }>
     */
    private array $credentials = [];

    /** @var array<string, string> */
    private array $nonSecret = [];

    /**
     * @param list<array<string, mixed>> $credentials the register, normalised and validated here
     * @param array<string, string>      $nonSecret   every other environment key, with the reason it is
     *                                                not a secret
     */
    public function __construct(array $credentials, array $nonSecret)
    {
        $seen = [];

        foreach ($credentials as $entry) {
            $normalised = self::normalise($entry);
            $this->assertEntryIsWellFormed($normalised);

            if (array_key_exists($normalised['key'], $seen)) {
                throw new InvalidArgumentException(
                    'The credential register lists "' . $normalised['key'] . '" twice. One secret, one row.'
                );
            }

            $seen[$normalised['key']] = true;

            if ($normalised['source'] === 'env' && array_key_exists($normalised['key'], $nonSecret)) {
                throw new InvalidArgumentException(
                    '"' . $normalised['key'] . '" is registered as a credential and as a non-secret.'
                    . ' It cannot be both.'
                );
            }

            $this->credentials[] = $normalised;
        }

        foreach ($nonSecret as $key => $reason) {
            if (trim($key) === '' || trim($reason) === '') {
                throw new InvalidArgumentException(
                    'Every non-secret entry needs a key and a reason; one of them is blank.'
                );
            }
        }

        $this->nonSecret = $nonSecret;
    }

    /**
     * Read the register from disk.
     *
     * @throws InvalidArgumentException the file is missing, does not return the documented shape, or
     *                                  carries an entry that fails validation
     */
    public static function fromFile(string $path): self
    {
        if (!is_file($path)) {
            throw new InvalidArgumentException('Credential register not found: ' . $path);
        }

        /** @var mixed $loaded */
        $loaded = require $path;

        if (!is_array($loaded) || !isset($loaded['credentials'], $loaded['non_secret'])) {
            throw new InvalidArgumentException(
                $path . ' must return [\'credentials\' => [...], \'non_secret\' => [...]]'
            );
        }

        $credentials = $loaded['credentials'];
        $nonSecret = $loaded['non_secret'];

        if (!is_array($credentials) || !is_array($nonSecret)) {
            throw new InvalidArgumentException($path . ' must return arrays for both sections.');
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = array_values($credentials);

        /** @var array<string, string> $reasons */
        $reasons = [];

        foreach ($nonSecret as $key => $reason) {
            if (!is_string($key) || !is_string($reason)) {
                throw new InvalidArgumentException('Every non-secret entry must be a string key and reason.');
            }

            $reasons[$key] = $reason;
        }

        return new self($rows, $reasons);
    }

    /**
     * The register, in file order.
     *
     * @return list<array{
     *     key: string,
     *     source: string,
     *     kind: string,
     *     function: string,
     *     office: string,
     *     custodian: ?string,
     *     interval_days: ?int,
     *     rotated_on: ?string,
     *     issued_on: ?string,
     *     rotation_requested_on: ?string,
     *     deferred: ?array{
 *         decision: string,
 *         reason: string,
 *         review_by: string,
 *         ends_when: array<string, string>
 *     }
     * }>
     */
    public function credentials(): array
    {
        return $this->credentials;
    }

    /** @return array<string, string> */
    public function nonSecret(): array
    {
        return $this->nonSecret;
    }

    /**
     * Every environment key the register accounts for, secret or not.
     *
     * This is the other half of the drift guard: the test compares it against the keys the code reads.
     *
     * @return list<string>
     */
    public function classifiedEnvKeys(): array
    {
        $keys = array_keys($this->nonSecret);

        foreach ($this->credentials as $entry) {
            if ($entry['source'] === 'env') {
                $keys[] = $entry['key'];
            }
        }

        sort($keys);

        return $keys;
    }

    /** @return list<string> */
    public function secretEnvKeys(): array
    {
        $keys = [];

        foreach ($this->credentials as $entry) {
            if ($entry['source'] === 'env') {
                $keys[] = $entry['key'];
            }
        }

        sort($keys);

        return $keys;
    }

    /**
     * One row per credential: what state it is in, and the sentence that explains it.
     *
     * `$configured` is the set of environment keys that currently hold a value. Passing it in rather
     * than reading the environment keeps the report testable and keeps every secret value out of this
     * class — it is only ever a membership test.
     *
     * @param list<string> $configured
     *
     * @return list<array{
     *     key: string,
     *     kind: string,
     *     office: string,
     *     custodian: ?string,
     *     state: string,
     *     detail: string,
     *     due_on: ?string,
     *     days_remaining: ?int
     * }>
     */
    public function report(string $today, array $configured): array
    {
        $now = self::today($today);
        $rows = [];

        foreach ($this->credentials as $entry) {
            $rows[] = $this->reportOne($entry, $now, $configured);
        }

        return $rows;
    }

    /**
     * Whether the report contains something that should stop a release.
     *
     * Overdue is always a failure. `unrecorded` and a blank custodian become failures only when
     * `$requireRecorded` is set, because on a development machine they are the true state of a register
     * that has never been through a rotation — a command that failed every time would be a command
     * nobody reads, which is how the last two control gaps in this project survived as long as they did.
     *
     * @param list<array{state: string, custodian: ?string}> $report
     */
    public function hasFailure(array $report, bool $requireRecorded): bool
    {
        foreach ($report as $row) {
            if ($row['state'] === 'overdue' || $row['state'] === 'invalid') {
                return true;
            }

            if ($requireRecorded && ($row['state'] === 'unrecorded' || $row['custodian'] === null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Archives that still depend on the previous backup key.
     *
     * D-10: "Old keys must not be destroyed until the corresponding backup archives have expired or
     * have been securely re-encrypted and verified." Archive names carry a UTC timestamp
     * (`booking-YYYYMMDD-HHMMSS.sql.gz[.enc]`), so the question "which archives predate the rotation" is
     * answerable from the directory listing and nothing else. Anything whose timestamp falls before the
     * rotation date was written under the old key.
     *
     * @param list<string> $archiveNames
     *
     * @return list<string> the names that predate the rotation, oldest first
     */
    public static function archivesPredating(array $archiveNames, string $rotatedOn): array
    {
        $cutoff = self::today($rotatedOn)->format('Ymd');
        $predating = [];

        foreach ($archiveNames as $name) {
            if (preg_match('/\Abooking-(\d{8})-\d{6}(?:-\d+)?\.sql\.gz(?:\.enc)?\z/', $name, $matches) !== 1) {
                continue;
            }

            if ($matches[1] < $cutoff) {
                $predating[] = $name;
            }
        }

        sort($predating);

        return $predating;
    }

    /**
     * @param array{
     *     key: string,
     *     source: string,
     *     kind: string,
     *     function: string,
     *     office: string,
     *     custodian: ?string,
     *     interval_days: ?int,
     *     rotated_on: ?string,
     *     issued_on: ?string,
     *     rotation_requested_on: ?string,
     *     deferred: ?array{
 *         decision: string,
 *         reason: string,
 *         review_by: string,
 *         ends_when: array<string, string>
 *     }
     * } $entry
     * @param list<string> $configured
     *
     * @return array{
     *     key: string,
     *     kind: string,
     *     office: string,
     *     custodian: ?string,
     *     state: string,
     *     detail: string,
     *     due_on: ?string,
     *     days_remaining: ?int
     * }
     */
    private function reportOne(array $entry, DateTimeImmutable $now, array $configured): array
    {
        $base = [
            'key' => $entry['key'],
            'kind' => $entry['kind'],
            'office' => $entry['office'],
            'custodian' => $entry['custodian'],
            'due_on' => null,
            'days_remaining' => null,
        ];

        // A secret the environment it serves does not use. `deferred` is a decision with a date on it,
        // not a flag: when the review date passes, the row goes back to being an ordinary gap.
        if ($entry['deferred'] !== null) {
            $review = self::today($entry['deferred']['review_by']);

            if ($review < $now) {
                return $base + [
                    'state' => 'unrecorded',
                    'detail' => 'deferred under ' . $entry['deferred']['decision'] . ' until '
                        . $entry['deferred']['review_by'] . ', and that date has passed: the deferral has'
                        . ' lapsed, so this is a rotation gap again. Put the secret back into service and'
                        . ' rotate it, or record when it was issued',
                ];
            }

            return $base + [
                'state' => 'deferred',
                'detail' => 'out of service by ' . $entry['deferred']['decision'] . ': '
                    . $entry['deferred']['reason'] . '. Review by '
                    . $entry['deferred']['review_by'] . ', after which this row is a rotation gap again',
            ];
        }

        // An external secret with nothing on record is the case this branch was written for: the value
        // cannot be read from this host, so the register can hold only the request — when it was asked
        // for, and by when it must happen. Without the date the request is a sentence in a chat log,
        // which is how a panel password stays unchanged for a year while everyone believes it was raised.
        //
        // Once a rotation date is on record, though, refusing to look at it is how this report came to
        // describe a gap that had already closed: on the day the htpasswd was actually replaced, the row
        // still said "not observable from here". The date is now assessed like any other, and the fact
        // that the value lives off this host is stated in the detail instead of used as a reason not to
        // evaluate it. An issuance date is a date for this purpose: it is a recorded fact about the
        // value's first day, which is what the interval is measured from.
        if ($entry['source'] === 'external' && $entry['rotated_on'] === null && $entry['issued_on'] === null) {
            if ($entry['rotation_requested_on'] !== null) {
                return $base + [
                    'state' => 'unobservable',
                    'detail' => 'held outside this host; rotation requested '
                        . $entry['rotation_requested_on'] . ', not observable from here',
                ];
            }

            return $base + [
                'state' => 'unobservable',
                'detail' => 'held outside this host; presence and rotation cannot be read from here',
            ];
        }

        $row = $this->rotationState($entry, $now, in_array($entry['key'], $configured, true));

        if ($entry['source'] === 'external') {
            $row['detail'] .= '; the value is held outside this host, so this is a record rather than an'
                . ' observation';
        }

        return $row;
    }

    /**
     * The rotation state of a credential that has a `rotated_on` on record, or none at all.
     *
     * Split out of `reportOne` so the external-secret rule above can be a condition on the date rather
     * than an early return: a hosted credential whose rotation is recorded is assessed exactly like any
     * other, and only the sentence around the verdict mentions that its value lives elsewhere.
     *
     * @param array{
     *     key: string,
     *     source: string,
     *     kind: string,
     *     function: string,
     *     office: string,
     *     custodian: ?string,
     *     interval_days: ?int,
     *     rotated_on: ?string,
     *     issued_on: ?string,
     *     rotation_requested_on: ?string,
     *     deferred: ?array{
 *         decision: string,
 *         reason: string,
 *         review_by: string,
 *         ends_when: array<string, string>
 *     }
     * } $entry
     *
     * @return array{
     *     key: string,
     *     kind: string,
     *     office: string,
     *     custodian: ?string,
     *     state: string,
     *     detail: string,
     *     due_on: ?string,
     *     days_remaining: ?int
     * }
     */
    private function rotationState(array $entry, DateTimeImmutable $now, bool $configuredNow): array
    {
        $base = [
            'key' => $entry['key'],
            'kind' => $entry['kind'],
            'office' => $entry['office'],
            'custodian' => $entry['custodian'],
            'due_on' => null,
            'days_remaining' => null,
        ];

        if ($entry['rotated_on'] === null && $entry['issued_on'] === null) {
            // The interval still applies, so an unset optional credential and an unrecorded one are
            // different problems: the first may be configuration, the second is always provenance.
            return $base + [
                'state' => 'unrecorded',
                'detail' => $configuredNow
                    ? 'set, but no rotation or issue date is on record; D-10 asks for a date, not an assurance'
                    : 'not set here, and no rotation or issue date is on record',
            ];
        }

        // Which date the interval runs from, and the word for it. A value that has never been replaced
        // is dated from the day it went into service; one that has been replaced is dated from the
        // replacement. Both are answers to "how long has this value been in use", which is what 90 days
        // is about — and the sentence has to say which, or a rotation history and an issuance look alike.
        $since = $entry['rotated_on'] ?? $entry['issued_on'];
        $verb = $entry['rotated_on'] !== null ? 'rotated' : 'issued';
        $neverRotated = $entry['rotated_on'] === null ? ', never rotated' : '';

        $rotated = self::today((string) $since);

        if ($rotated > $now) {
            return $base + [
                'state' => 'invalid',
                'detail' => $verb . '_on is in the future (' . $since . '); the register is wrong',
            ];
        }

        if ($entry['interval_days'] === null) {
            return $base + [
                'state' => 'ok',
                'detail' => $verb . ' ' . $since . $neverRotated
                    . '; governed by the archive rule rather than by an interval',
            ];
        }

        $due = $rotated->modify('+' . $entry['interval_days'] . ' days');
        $remaining = (int) $now->diff($due)->format('%r%a');

        if ($remaining < 0) {
            return [
                'key' => $entry['key'],
                'kind' => $entry['kind'],
                'office' => $entry['office'],
                'custodian' => $entry['custodian'],
                'state' => 'overdue',
                'detail' => sprintf(
                    '%s %s%s, due %s: %d day(s) overdue',
                    $verb,
                    $since,
                    $neverRotated,
                    $due->format('Y-m-d'),
                    abs($remaining),
                ),
                'due_on' => $due->format('Y-m-d'),
                'days_remaining' => $remaining,
            ];
        }

        $state = $remaining <= self::DUE_SOON_DAYS ? 'due' : 'ok';

        return [
            'key' => $entry['key'],
            'kind' => $entry['kind'],
            'office' => $entry['office'],
            'custodian' => $entry['custodian'],
            'state' => $state,
            'detail' => sprintf(
                '%s %s%s, due %s (%d day(s))',
                $verb,
                $since,
                $neverRotated,
                $due->format('Y-m-d'),
                $remaining,
            ),
            'due_on' => $due->format('Y-m-d'),
            'days_remaining' => $remaining,
        ];
    }

    /**
     * @param array<string, mixed> $entry
     *
     * @return array{
     *     key: string,
     *     source: string,
     *     kind: string,
     *     function: string,
     *     office: string,
     *     custodian: ?string,
     *     interval_days: ?int,
     *     rotated_on: ?string,
     *     issued_on: ?string,
     *     rotation_requested_on: ?string,
     *     deferred: ?array{
 *         decision: string,
 *         reason: string,
 *         review_by: string,
 *         ends_when: array<string, string>
 *     }
     * }
     */
    private static function normalise(array $entry): array
    {
        $key = $entry['key'] ?? null;
        $source = $entry['source'] ?? null;
        $kind = $entry['kind'] ?? null;
        $function = $entry['function'] ?? null;
        $office = $entry['office'] ?? null;
        $custodian = $entry['custodian'] ?? null;
        $interval = $entry['interval_days'] ?? null;
        $rotatedOn = $entry['rotated_on'] ?? null;
        $issuedOn = $entry['issued_on'] ?? null;
        $requestedOn = $entry['rotation_requested_on'] ?? null;
        $deferred = $entry['deferred'] ?? null;

        return [
            'key' => is_string($key) ? $key : '',
            'source' => is_string($source) ? $source : '',
            'kind' => is_string($kind) ? $kind : '',
            'function' => is_string($function) ? $function : '',
            'office' => is_string($office) ? $office : '',
            'custodian' => is_string($custodian) ? $custodian : null,
            'interval_days' => is_int($interval) ? $interval : null,
            'rotated_on' => is_string($rotatedOn) ? $rotatedOn : null,
            'issued_on' => is_string($issuedOn) ? $issuedOn : null,
            'rotation_requested_on' => is_string($requestedOn) ? $requestedOn : null,
            'deferred' => is_array($deferred) ? self::normaliseDeferred($deferred) : null,
        ];
    }

    /**
     * A deferral, reduced to what it must say.
     *
     * Coerced rather than cast: a heading typo in a register entry should produce a blank that the
     * validator refuses, not a value that reads as a decision somebody made.
     *
     * @param array<mixed> $deferred
     *
     * @return array{decision: string, reason: string, review_by: string, ends_when: array<string, string>}
     */
    private static function normaliseDeferred(array $deferred): array
    {
        $decision = $deferred['decision'] ?? null;
        $reason = $deferred['reason'] ?? null;
        $reviewBy = $deferred['review_by'] ?? null;
        $endsWhen = $deferred['ends_when'] ?? [];

        /** @var array<string, string> $conditions */
        $conditions = [];

        if (is_array($endsWhen)) {
            foreach ($endsWhen as $key => $value) {
                // A malformed condition is kept as a blank rather than dropped: dropping it would
                // silently leave a deferral that can only end on its review date, which is the weaker
                // of the two controls and not what the entry asked for.
                if (is_string($key) && trim($key) !== '') {
                    $conditions[$key] = is_string($value) ? $value : '';
                }
            }
        }

        return [
            'decision' => is_string($decision) ? $decision : '',
            'reason' => is_string($reason) ? $reason : '',
            'review_by' => is_string($reviewBy) ? $reviewBy : '',
            'ends_when' => $conditions,
        ];
    }

    /**
     * Whether a deferral has ended because the setting it depends on now puts the secret back in use.
     *
     * The review date is a calendar promise; this is the mechanical one. A secret deferred because
     * nothing reads it stops being deferred the moment something does, and that is a fact the
     * environment can answer on the day — it should not wait up to three months for somebody to
     * remember. Without this, a deferral could stand while production sent mail through the very
     * provider it deferred, which is the one way an honest register states something false.
     *
     * @param array{decision: string, reason: string, review_by: string, ends_when: array<string, string>} $deferred
     * @param array<string, string> $settings current values, keyed by the settings the deferral names
     */
    public static function deferralEnded(array $deferred, array $settings): bool
    {
        foreach ($deferred['ends_when'] as $key => $value) {
            if (strtolower(trim($settings[$key] ?? '')) === strtolower(trim($value))) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array{
     *     key: string,
     *     source: string,
     *     kind: string,
     *     function: string,
     *     office: string,
     *     custodian: ?string,
     *     interval_days: ?int,
     *     rotated_on: ?string,
     *     issued_on: ?string,
     *     rotation_requested_on: ?string,
     *     deferred: ?array{
 *         decision: string,
 *         reason: string,
 *         review_by: string,
 *         ends_when: array<string, string>
 *     }
     * } $entry
     */
    private function assertEntryIsWellFormed(array $entry): void
    {
        if (preg_match('/\A[A-Za-z0-9.@_-]+\z/', $entry['key']) !== 1) {
            throw new InvalidArgumentException(
                'A credential key is missing or malformed: "' . $entry['key'] . '".'
            );
        }

        if (!in_array($entry['source'], self::SOURCES, true)) {
            throw new InvalidArgumentException(
                $entry['key'] . ': source must be one of ' . implode(', ', self::SOURCES) . '.'
            );
        }

        if (!in_array($entry['kind'], self::KINDS, true)) {
            throw new InvalidArgumentException(
                $entry['key'] . ': kind must be one of ' . implode(', ', self::KINDS) . '.'
            );
        }

        if (trim($entry['function']) === '') {
            throw new InvalidArgumentException($entry['key'] . ': the function it performs is not stated.');
        }

        if (trim($entry['office']) === '') {
            throw new InvalidArgumentException(
                $entry['key'] . ': no accountable office. D-10 requires a named owner for every secret.'
            );
        }

        if ($entry['custodian'] !== null && trim($entry['custodian']) === '') {
            throw new InvalidArgumentException(
                $entry['key'] . ': custodian is blank. Use null when nobody has been named.'
            );
        }

        if ($entry['interval_days'] !== null && $entry['interval_days'] < 1) {
            throw new InvalidArgumentException(
                $entry['key'] . ': an interval of ' . $entry['interval_days'] . ' days cannot be met.'
            );
        }

        if ($entry['rotated_on'] !== null) {
            self::today($entry['rotated_on']);
        }

        if ($entry['issued_on'] !== null) {
            self::today($entry['issued_on']);
        }

        // A value cannot be replaced before it entered service. The two dates are separate on purpose,
        // so the one combination that cannot be true is refused here rather than rendered as an
        // interval computed from a contradiction.
        if (
            $entry['issued_on'] !== null
            && $entry['rotated_on'] !== null
            && self::today($entry['rotated_on']) < self::today($entry['issued_on'])
        ) {
            throw new InvalidArgumentException(
                $entry['key'] . ': rotated_on (' . $entry['rotated_on'] . ') is before issued_on ('
                . $entry['issued_on'] . '). A secret cannot be replaced before it went into service.'
            );
        }

        if ($entry['deferred'] !== null) {
            // "Out of service" and "in service since" cannot both be true. Allowing both would let a
            // real rotation history sit behind a deferral that stops anyone reading it.
            if ($entry['rotated_on'] !== null || $entry['issued_on'] !== null) {
                throw new InvalidArgumentException(
                    $entry['key'] . ': a deferral says the secret is out of service, and issued_on or'
                    . ' rotated_on says it is in service. Record one or the other, not both.'
                );
            }

            if (trim($entry['deferred']['decision']) === '' || trim($entry['deferred']['reason']) === '') {
                throw new InvalidArgumentException(
                    $entry['key'] . ': a deferral needs the decision that authorised it and the reason.'
                    . ' Without both it is an exemption nobody granted.'
                );
            }

            // The review date is the whole control: it is what stops a deferral outliving the reason
            // for it, exactly as `review_by` does for the staging acceptance record.
            if (trim($entry['deferred']['review_by']) === '') {
                throw new InvalidArgumentException(
                    $entry['key'] . ': a deferral with no review date never ends. State the day by which'
                    . ' the decision must be looked at again.'
                );
            }

            self::today($entry['deferred']['review_by']);

            // `ends_when` is the mechanical half of the same control: the setting whose value puts the
            // secret back into service. A condition with no value is a deferral that would never end on
            // the fact it was supposed to watch.
            foreach ($entry['deferred']['ends_when'] as $setting => $value) {
                if (trim($value) === '') {
                    throw new InvalidArgumentException(
                        $entry['key'] . ': deferred until ' . $setting . ' is blank, which is not a state'
                        . ' the setting can be in. Name the value that puts the secret back into service,'
                        . ' or drop the condition and let the review date be the only expiry.'
                    );
                }
            }
        }

        // A request is a date, not a promise: the same parse, so an impossible one is refused here
        // rather than printed as though it meant something.
        if ($entry['rotation_requested_on'] !== null) {
            self::today($entry['rotation_requested_on']);
        }
    }

    /**
     * Parse a `Y-m-d` string, refusing a date that does not exist.
     *
     * `createFromFormat` alone accepts 2026-02-30 and rolls it into March; the round-trip check is what
     * turns that into an error. A register with an impossible date is a register nobody can compute an
     * interval from.
     */
    private static function today(string $value): DateTimeImmutable
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($date === false || $date->format('Y-m-d') !== $value) {
            throw new InvalidArgumentException('"' . $value . '" is not a date in Y-m-d form.');
        }

        return $date;
    }
}
