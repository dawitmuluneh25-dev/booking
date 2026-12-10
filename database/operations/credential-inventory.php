<?php

/**
 * The credential register required by HR-ENG-DEC-R1-003 D-10.
 *
 * This file holds **names and dates, never values.** It is in version control on purpose: D-10 asks
 * for a named owner and a rotation history for every secret, and a rotation recorded as a commit is a
 * rotation with a date, an author and a diff. The alternative — a spreadsheet beside the vault — is the
 * artefact this project has already lost once.
 *
 * `rotated_on` is the date the current value replaced an earlier one. `null` means "no rotation on
 * record", which is the honest state of most credentials here: none of them has a rotation history that
 * can be reconstructed, and inventing one would be worse than the gap. `security:credentials` prints
 * that gap on every run, and `--require-recorded` turns it into a build failure for the release gate.
 *
 * `issued_on` is the date the value first went into service, and it is a different fact. A credential
 * created on a new production environment has been issued and has never been rotated, so recording it
 * as a rotation would invent a replacement that did not happen, and recording nothing would leave it
 * permanently unrecorded until somebody performed a rotation for the sole purpose of having a date.
 * The 90-day interval runs from whichever date exists and the report says which; where both exist,
 * `issued_on` must not be later than `rotated_on`. Production's cutover is the moment this field gets
 * its values, which is why every row still has none.
 *
 * `deferred` takes a credential out of the count without taking it out of the report: it names the
 * decision that did so, the reason, and a review date after which the deferral lapses and the row is an
 * ordinary gap again. Exactly one entry uses it — `NOTIFY_BREVO_API_KEY`, because D-09 adopted the
 * notification bridge rather than Brevo, so nothing in production calls it. A deferral cannot sit
 * beside an `issued_on` or `rotated_on`: those say the secret is in service, and the class refuses the
 * combination rather than picking one.
 *
 * `custodian` is a person. The owner decided on 26 November 2026 that custody is **split by domain**:
 * application secrets belong to Engineering, the hosting surface to Operations, and the application login
 * to the Product Owner. Where an office-holder exists in the operational appointments, the custodian is
 * named from that record — a name that entered the project through an approval, not through engineering
 * filling in a blank. Where the office is vacant or was never appointed, the field stays null, because
 * naming people is an operational act (D-07) and a name typed by engineering would be the invented
 * identity that decision forbids. The `office` field is the accountable role, filled from the approval
 * record that carries D-10, not from assumption.
 *
 * All eight now name a person, after the owner supplied the missing name on 26 November 2026. A named
 * custodian is not a rotation history: `rotated_on` is still null on every row, and the report says so.
 * The concentration is also worth stating plainly — one person is custodian of six secrets and holds
 * both the Engineering Lead and Product Owner offices, while another holds the pair that guards the
 * hosting panel. That is a defensible small-clinic arrangement and a single point of failure, and both
 * of those things are true at once.
 *
 * Editing this file is how a rotation is recorded. See docs/operations/credential-rotation.md, and for
 * production docs/operations/credential-production-checklist.md, which maps each unrotated row to its
 * verification and the exact edit.
 *
 * Staging does not wait for these dates. `database/operations/staging-credential-acceptance.php` is a
 * separate, signed, expiring record of which gaps staging accepts; `release:gates --target=staging`
 * reads it and `release:gates` — the production question, and the default — does not. Nothing in this
 * file changes when staging is accepted, which is the point: an acceptance must never look like a
 * rotation.
 */

return [
    'credentials' => [
        [
            'key' => 'DB_PASSWORD',
            'source' => 'env',
            'kind' => 'database',
            'function' => 'Runtime database user: every application query, every migration',
            'office' => 'Engineering Lead',
            'custodian' => 'Dawit Muluneh',
            'interval_days' => 90,
            // Issued when the production environment was created, not rotated: no earlier value
            // existed to replace.
            'issued_on' => '2026-12-08',
            'rotated_on' => null,
        ],
        [
            'key' => 'APP_SECRET',
            'source' => 'env',
            'kind' => 'application',
            'function' => 'HMAC key behind the account-request throttle; unset falls back to a derived value',
            'office' => 'Engineering Lead',
            'custodian' => 'Dawit Muluneh',
            'interval_days' => 90,
            // Generated and installed on this instance on 26 November 2026. Until then the value was absent
            // and the throttle keyed off a hash of the database password and base URL — a documented
            // fallback, and weaker than a generated secret because it is not independent of the database.
            // This date is the local instance's; a production deployment sets its own value and records its
            // own date, because the two never share a secret.
            'rotated_on' => '2026-11-26',
        ],
        [
            'key' => 'BACKUP_ENCRYPTION_KEY',
            'source' => 'env',
            'kind' => 'backup-key',
            'function' => 'Encrypts every database archive; custody is governed by D-08',
            'office' => 'Engineering Lead',
            'custodian' => 'Dawit Muluneh',
            // Null rather than 90: D-10 governs this key by the archive rule, not by the calendar.
            // Rotating it on a schedule would strand every archive encrypted under the old key.
            'interval_days' => null,
            // Generated on this production host on 10 December 2026; the same 32 bytes are held
            // off-host, and `BACKUP_RECOVERY_KEY_FILE` names the second on-host copy the gate reads.
            'issued_on' => '2026-12-10',
            'rotated_on' => null,
        ],
        [
            'key' => 'NOTIFY_BREVO_API_KEY',
            'source' => 'env',
            'kind' => 'api',
            'function' => 'Brevo transactional email; the alternative to the notification bridge, not'
                . ' the transport D-09 adopted',
            'office' => 'Engineering Lead',
            'custodian' => 'Dawit Muluneh',
            'interval_days' => 90,
            // Deferred by decision, not by omission. D-09's adopted path is NOTIFY_DRIVER=http over the
            // notification bridge, so production sends no mail through this provider and there is no
            // value in service to rotate — a key nothing calls cannot be a rotation gap.
            //
            // What makes that a decision rather than an exemption is the review date. On 2027-03-04 the
            // deferral lapses by itself and the row returns to being an ordinary gap, so it cannot
            // outlive the reason for it. If Brevo is adopted before then, this block is deleted in the
            // same commit that sets NOTIFY_DRIVER=brevo and 'rotated_on' to the day the key was issued.
            //
            // `release:gates` still prints the row by name when it reports the outstanding count; it
            // simply does not add one to it.
            'deferred' => [
                'decision' => 'HR-ENG-DEC-R1-003 D-09',
                'reason' => 'no value is in service: the adopted path is the notification bridge'
                    . ' (NOTIFY_HTTP_TOKEN), and no Brevo key has been issued',
                'review_by' => '2027-03-04',
                // The mechanical half of the same control, and the one that matters if the cutover
                // resolves the driver question the other way: `release:gates` reads this setting on
                // every run, and the day NOTIFY_DRIVER=brevo is in the environment this row is an
                // ordinary rotation gap again — no review date to wait for, no memory required.
                'ends_when' => ['NOTIFY_DRIVER' => 'brevo'],
            ],
            'rotated_on' => null,
        ],
        [
            'key' => 'NOTIFY_HTTP_TOKEN',
            'source' => 'env',
            'kind' => 'api',
            'function' => 'Bearer token for the notification gateway bridge; the adopted driver for D-09',
            'office' => 'Engineering Lead',
            'custodian' => 'Dawit Muluneh',
            'interval_days' => 90,
            // No value is in service: NOTIFY_DRIVER is `log`, so nothing calls this token. Deferred on
            // the same decision that deferred the Brevo key, and the deferral ends by itself the day the
            // driver is switched to http, because that is the day the token becomes required.
            'deferred' => [
                'decision' => 'HR-ENG-DEC-R1-003 D-09',
                'reason' => 'no value is in service: NOTIFY_DRIVER is log',
                'review_by' => '2027-03-04',
                'ends_when' => ['NOTIFY_DRIVER' => 'http'],
            ],
            'rotated_on' => null,
        ],
        [
            // Not an environment variable and not readable from this host. It is in the register
            // because D-10's five events apply to it and because the plan's S1 has been open since
            // 18 November: the same password guards the panel and FTPS.
            'key' => 'PANEL_PASSWORD',
            'source' => 'external',
            'kind' => 'hosting',
            'function' => 'DirectAdmin panel login and the FTPS account (one secret, two surfaces)',
            'office' => 'Operations Lead',
            // Named 26 November 2026, from the approved `operations_lead` appointment rather than from a
            // name typed by engineering. Holding the office is what makes this person the custodian; it is
            // not an attestation that they have taken custody, which is why `security:credentials` still
            // reports the rotation gap for this row.
            'custodian' => 'Bewnet',
            'interval_days' => 90,
            // D-10 treats this as an exposure event that has already happened, not a tidy-up. The owner
            // asked for it on 26 November 2026; `rotated_on` stays null until Bewnet has actually changed
            // it in the panel, because a request recorded as a rotation is the same lie as no record at
            // all — only better hidden.
            // Rotated by the custodian in the panel on 10 December 2026, before the release published.
            // The FTPS password is the same secret, so the artifact was already on the host by then.
            'rotated_on' => '2026-12-10',
            'rotation_requested_on' => '2026-11-26',
        ],
        [
            'key' => 'STAGING_BASIC_AUTH',
            'source' => 'external',
            'kind' => 'hosting',
            'function' => 'htpasswd entry in front of the staging site while it is not public',
            'office' => 'Operations Lead',
            // Same custodian as the panel, and for the same reason: one person holds the hosting surface.
            'custodian' => 'Bewnet',
            'interval_days' => 90,
            // Rotated 3 December 2026, ahead of the deploy rehearsal that needs the credential to smoke.
            // Verified from the host: unauthenticated 401, new password 200 on / and /healthz, wrong
            // password 401, and the pre-rotation hash replaced rather than supplemented.
            //
            // One thing learned and worth not repeating: the file must stay mode 644. At 640 the
            // LiteSpeed worker cannot read it and every credential — including the correct one — is
            // refused, which reads exactly like a wrong password from outside.
            'rotated_on' => '2026-12-03',
            'rotation_requested_on' => '2026-11-26',
        ],
        [
            'key' => 'ADMIN_LOGIN',
            'source' => 'external',
            'kind' => 'application',
            'function' => 'The admin@hakimerad.com application account; a database row, not a variable',
            'office' => 'Product Owner',
            'custodian' => 'Dawit Muluneh',
            'interval_days' => 90,
            // Created with the production schema on 8 December 2026, at the bootstrap.
            'issued_on' => '2026-12-08',
            'rotated_on' => null,
        ],
    ],

    /**
     * Every other environment key this application reads, with why it is not a credential.
     *
     * The point of this list is the test beside it: `CredentialInventoryTest` scans `src/`, `bin/`,
     * `routes/` and `public/` for every `Env::` read and fails if a key appears in neither this list nor
     * `credentials`. A new secret added to the code without a register entry is therefore a red build
     * rather than a second undocumented key in a `.env` file.
     *
     * @var array<string, string>
     */
    'non_secret' => [
        'APP_NAME' => 'display name',
        'APP_ENV' => 'environment selector; drives the production-only refusals',
        'APP_DEBUG' => 'verbosity flag',
        'APP_URL' => 'base URL, used in links and in the throttle fallback',
        'APP_TIMEZONE' => 'clock',
        'BACKUP_RECOVERY_KEY_FILE' => 'a path to the D-08 recovery copy, not the key itself',
        'DB_CHARSET' => 'connection charset',
        'DB_HOST' => 'endpoint',
        'DB_NAME' => 'schema name',
        'DB_PORT' => 'endpoint',
        'DB_USER' => 'account name; the password is DB_PASSWORD',
        'DOCUMENT_MAX_BYTES' => 'upload cap',
        'DOCUMENT_STORAGE_PATH' => 'a path, deliberately outside the document root',
        'DOCUMENT_TYPES' => 'allowlisted extensions',
        'LOG_LEVEL' => 'verbosity',
        'NOTIFY_BREVO_SENDER' => 'verified sender address',
        'NOTIFY_BREVO_SENDER_NAME' => 'display name on outgoing mail',
        'NOTIFY_DRIVER' => 'transport selector',
        'NOTIFY_HTTP_TIMEOUT' => 'timeout in seconds',
        'NOTIFY_HTTP_URL' => 'gateway endpoint',
        'NOTIFY_PRODUCTION_APPROVED' => 'activation flag for production email',
        'RETENTION_DAYS' => 'retention window in days',
        'RETENTION_SCHEDULE_ACTIVE' => 'activation flag for D-02s per-class schedule',
        'SESSION_LIFETIME' => 'session TTL',
        'SESSION_NAME' => 'cookie name',
        'SESSION_SECURE' => 'cookie flag',
        'TRACKING_LINK_TTL_MINUTES' => 'status-link lifetime',
    ],
];
