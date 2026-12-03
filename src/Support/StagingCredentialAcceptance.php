<?php

declare(strict_types=1);

namespace App\Support;

use DateTimeImmutable;

/**
 * The documented partial state that staging may run on, and the four rules that keep it honest.
 *
 * The credential gate could previously say only "some rotations are on record" or "they are not". That
 * made it unusable for staging, where the last few rotations wait on a hosting panel and a provider
 * console rather than on anything in this repository — so a staging release was blocked by a gap that
 * nobody in engineering could close inside it, and the pressure that creates is to quietly relax the
 * gate for everywhere. This class is the alternative: staging may run on a *named, dated, scoped and
 * expiring* acceptance of the specific gaps that remain, and production may not.
 *
 * Four rules, each closing a way the acceptance could become a rubber stamp:
 *
 *   - **It says which environment.** A record claiming anything other than `staging` authorises
 *     nothing. That is what stops a staging acceptance being copied into a production host later and
 *     read as approval there — the commonest way a temporary exception becomes permanent.
 *   - **It names a person and a date.** An acceptance with no approver, or no `accepted_on`, is
 *     `incomplete`; it is a sentence nobody signed. A program cannot fill this in either: the file is
 *     committed by whoever holds the approval, and the diff is the provenance.
 *   - **It expires.** `review_by` is required, must be after `accepted_on`, and after it passes the
 *     record is `expired` and the gate drops back. An acceptance without an end date is a decision to
 *     stop asking.
 *   - **It enumerates.** Coverage is a list of credential keys, each with its own reason. There is no
 *     "accept all" flag and no wildcard, so the record states exactly which gaps were looked at.
 *
 * What it deliberately cannot do: it cannot forgive a credential whose rotation date is `overdue` or
 * `invalid`. Those are not gaps in provenance, they are wrong data or a lapsed interval, and accepting
 * them would mean accepting a register nobody can compute from. The gate refuses them for both targets.
 *
 * What it also cannot do is verify the approver exists or holds the office they claim. Like every
 * attestation in this project it records an assertion; the signature stays a human act.
 */
final class StagingCredentialAcceptance
{
    /** No file. Staging runs on the full production rule. */
    public const ABSENT = 'absent';

    /** A file that asserts something, but not enough to act on. */
    public const INCOMPLETE = 'incomplete';

    /** A record that claims an environment other than staging, and therefore authorises nothing. */
    public const WRONG_ENVIRONMENT = 'wrong-environment';

    /** A complete record whose review date has passed. */
    public const EXPIRED = 'expired';

    /** A complete record, for staging, inside its review window. */
    public const VALID = 'valid';

    /** The only environment this record may describe. */
    public const ENVIRONMENT = 'staging';

    /**
     * @param list<string> $covered credential keys this record accepts as unrotated for staging
     */
    private function __construct(
        public readonly string $state,
        public readonly ?string $acceptedBy,
        public readonly ?string $acceptedOn,
        public readonly ?string $reviewBy,
        public readonly array $covered,
        public readonly bool $recoveryCopyAccepted,
        public readonly string $explanation,
    ) {
    }

    public static function fromFile(string $path, string $today): self
    {
        if (!is_file($path)) {
            return self::absent(
                'No staging acceptance record exists at ' . basename($path)
                . ', so staging is held to the production rule.'
            );
        }

        /** @var mixed $loaded */
        $loaded = require $path;

        if (!is_array($loaded)) {
            return self::absent(basename($path) . ' does not return an array, so it asserts nothing.');
        }

        /** @var array<string, mixed> $loaded */
        return self::fromArray($loaded, $today);
    }

    /** @param array<string, mixed> $record */
    public static function fromArray(array $record, string $today): self
    {
        $environment = self::text($record['environment'] ?? null);

        if ($environment !== self::ENVIRONMENT) {
            return new self(
                state: self::WRONG_ENVIRONMENT,
                acceptedBy: self::text($record['accepted_by'] ?? null),
                acceptedOn: self::text($record['accepted_on'] ?? null),
                reviewBy: self::text($record['review_by'] ?? null),
                covered: [],
                recoveryCopyAccepted: false,
                explanation: 'The record is written for "'
                    . ($environment ?? 'no environment') . '"; a staging acceptance authorises staging and'
                    . ' nothing else, so this one authorises nothing.',
            );
        }

        $acceptedBy = self::text($record['accepted_by'] ?? null);
        $acceptedOn = self::text($record['accepted_on'] ?? null);
        $reviewBy = self::text($record['review_by'] ?? null);
        $covered = self::coveredKeys($record['credentials'] ?? null);
        $recovery = self::text($record['recovery_copy'] ?? null);

        if ($acceptedBy === null) {
            return new self(
                state: self::INCOMPLETE,
                acceptedBy: null,
                acceptedOn: $acceptedOn,
                reviewBy: $reviewBy,
                covered: $covered,
                recoveryCopyAccepted: false,
                explanation: 'The record names no approver. An acceptance nobody signed is the sentence'
                    . ' this file exists to replace.',
            );
        }

        $accepted = $acceptedOn === null ? false : self::parse($acceptedOn);
        $review = $reviewBy === null ? false : self::parse($reviewBy);

        if ($accepted === false || $review === false) {
            return new self(
                state: self::INCOMPLETE,
                acceptedBy: $acceptedBy,
                acceptedOn: $acceptedOn,
                reviewBy: $reviewBy,
                covered: $covered,
                recoveryCopyAccepted: false,
                explanation: 'The record names ' . $acceptedBy . ' but needs accepted_on and review_by as'
                    . ' real YYYY-MM-DD dates, so there is a window to judge it inside.',
            );
        }

        if ($review <= $accepted) {
            return new self(
                state: self::INCOMPLETE,
                acceptedBy: $acceptedBy,
                acceptedOn: $acceptedOn,
                reviewBy: $reviewBy,
                covered: $covered,
                recoveryCopyAccepted: false,
                explanation: 'review_by (' . $reviewBy . ') is not after accepted_on (' . $acceptedOn
                    . '), so the record states a window it already occupies.',
            );
        }

        if ($covered === []) {
            return new self(
                state: self::INCOMPLETE,
                acceptedBy: $acceptedBy,
                acceptedOn: $acceptedOn,
                reviewBy: $reviewBy,
                covered: [],
                recoveryCopyAccepted: false,
                explanation: 'The record accepts no specific credential, so it accepts nothing. Coverage is'
                    . ' a list of keys with a reason each, deliberately without a wildcard.',
            );
        }

        $expired = self::parse($today) > $review;

        return new self(
            state: $expired ? self::EXPIRED : self::VALID,
            acceptedBy: $acceptedBy,
            acceptedOn: $acceptedOn,
            reviewBy: $reviewBy,
            covered: $covered,
            recoveryCopyAccepted: $recovery !== null,
            explanation: $expired
                ? 'Accepted by ' . $acceptedBy . ' on ' . $acceptedOn . ' for review by ' . $reviewBy
                    . ', which has passed. The acceptance lapsed; staging is held to the production rule'
                    . ' until it is reviewed and re-dated.'
                : 'Accepted by ' . $acceptedBy . ' on ' . $acceptedOn . ', review by ' . $reviewBy
                    . ', covering ' . count($covered) . ' credential(s).',
        );
    }

    public static function absent(string $because): self
    {
        return new self(
            state: self::ABSENT,
            acceptedBy: null,
            acceptedOn: null,
            reviewBy: null,
            covered: [],
            recoveryCopyAccepted: false,
            explanation: $because,
        );
    }

    public function isCurrent(): bool
    {
        return $this->state === self::VALID;
    }

    /** Whether this record names a specific credential. Never a wildcard. */
    public function covers(string $key): bool
    {
        return in_array($key, $this->covered, true);
    }

    public function summary(): string
    {
        return '[' . strtoupper($this->state) . '] ' . $this->explanation;
    }

    /**
     * The accepted keys, rejecting the shapes that would make coverage meaningless.
     *
     * A blank reason is refused because it would let the list grow without anyone stating why a
     * particular secret may stay unrotated — and the reason is the only part a reviewer can disagree
     * with.
     *
     * @return list<string>
     */
    private static function coveredKeys(mixed $credentials): array
    {
        if (!is_array($credentials)) {
            return [];
        }

        $keys = [];

        foreach ($credentials as $key => $reason) {
            if (!is_string($key) || !is_string($reason) || trim($reason) === '') {
                continue;
            }

            $keys[] = $key;
        }

        sort($keys);

        return $keys;
    }

    private static function text(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed === '' ? null : $trimmed;
    }

    /** `false` for a date that does not exist, including one `createFromFormat` would roll over. */
    private static function parse(string $value): DateTimeImmutable|false
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        if ($date === false || $date->format('Y-m-d') !== $value) {
            return false;
        }

        return $date;
    }
}
