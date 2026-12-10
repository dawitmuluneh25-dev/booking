# Production cutover — the first deploy, on the host

**Host:** `uk-shared01.dapanel.net`, account `hakimevx`, domain `booking.hakimerad.com`
**Path:** `/home/hakimevx/domains/booking.hakimerad.com`
**Database:** `hakimevx_booking`
**Status:** prepared, not executed. The release artifact and `deploy.sh` are uploaded; nothing has run.

This is the operator procedure for P3 of the 4 December assessment. It exists as a versioned document
because the general instructions are not: `deployment to production instruction.md` lived in a workspace
root with no commit behind it, which is how a procedure drifts from the code it describes.

**Everything here runs in the panel's Terminal**, because SSH is closed. Sign in at
`https://uk-shared01.dapanel.net:2222` → *Advanced Features* → **Terminal**.

---

## 0. Before anything runs: four facts to establish

Paste this block and keep the output. Each line answers a question this procedure depends on.

```bash
cd /home/hakimevx/domains/booking.hakimerad.com

/opt/alt/php83/usr/bin/php -v | head -2          # the interpreter the deploy script calls
ls -l .env 2>&1 | head -1                        # "No such file" is the expected answer today
ls -1 | head -20                                 # the flat layout: app/ bin/ public_html/ var/
curl -s -o /dev/null -w 'site %{http_code}\n' https://booking.hakimerad.com/
```

Then the database question, which the plan recorded wrongly until 4 December:

```bash
php -r 'echo PHP_EOL;' 2>/dev/null || true
mysql -u hakimevx_booking -p -e 'SELECT DATABASE(), CURRENT_USER(); SHOW GRANTS FOR CURRENT_USER();'
```

**Why this block matters.** The 4 December assessment recorded that the runtime user "holds no DDL
rights". That cannot be true: the panel creates one user per database (`host-accounts.md` §Database
users), the application connects as that user, and `migrate` runs as the same user. A user with no DDL
could not apply a migration, so the first deploy would stop at stage 7 for a reason the plan did not
predict. `SHOW GRANTS` settles it in one line. What *is* expected, and is the actual control, is that the
user reaches only `hakimevx_booking` — no other database on the account, no `CREATE DATABASE`.

---

## 1. Create `.env`

`.env` is the one file the deploy refuses to proceed without, and the only file holding production
secrets. Create it here, never in the document root, and never in a commit.

```bash
cd /home/hakimevx/domains/booking.hakimerad.com
umask 077

cat > .env <<'ENV'
APP_NAME="HakimeRAD Booking"
APP_ENV=production
APP_URL=https://booking.hakimerad.com
APP_TIMEZONE=Africa/Addis_Ababa
APP_DEBUG=false
SESSION_SECURE=true
SESSION_NAME=booking_session
SESSION_LIFETIME=7200
LOG_LEVEL=warning

DB_HOST=localhost
DB_PORT=3306
DB_NAME=hakimevx_booking
DB_USER=hakimevx_booking
DB_CHARSET=utf8mb4

NOTIFY_DRIVER=http
NOTIFY_HTTP_URL=
NOTIFY_HTTP_TOKEN=
NOTIFY_HTTP_TIMEOUT=10
NOTIFY_PRODUCTION_APPROVED=false

RETENTION_DAYS=2557
RETENTION_SCHEDULE_ACTIVE=false

DOCUMENT_STORAGE_PATH=var/private-uploads
DOCUMENT_MAX_BYTES=10485760
DOCUMENT_TYPES=pdf,jpg,jpeg,png
TRACKING_LINK_TTL_MINUTES=10080
ENV
```

Now add the three values that must not be typed into this document, and generate the two that nobody
needs to see:

```bash
# Generated on the host, written straight into .env, never printed:
printf 'APP_SECRET=%s\n'  "$(openssl rand -base64 48 | tr -d '\n')" >> .env
printf 'BACKUP_ENCRYPTION_KEY=%s\n' "$(openssl rand -base64 32 | tr -d '\n')" >> .env

# Typed by the custodian, with read -s so it does not land in the shell history. The heredoc above
# deliberately carries no DB_PASSWORD line: the value is appended, so nothing in it — a `&`, a `/`, a
# quote — has to survive sed or the shell. The old version wrote it to a temp file and spliced it in,
# which left a copy of the secret on disk for as long as the shred took.
read -rsp 'DB_PASSWORD: ' DB_PW; echo
printf 'DB_PASSWORD=%s\n' "$DB_PW" >> .env
unset DB_PW

chmod 640 .env
ls -l .env
```

`RETENTION_DAYS` is **2557**, corrected from 2555 on 5 December: a seven-year span that contains two leap
days is 2557 days long, and 2555 would redact a medical record one or two days before the period the
privacy notice promises. `Config::DEFAULT_RETENTION_DAYS` and `.env.example` both carry 2557, and this
block now agrees with them.

**Three notes, all of them controls rather than style:**

- `BACKUP_RECOVERY_KEY_FILE` is deliberately absent. D-08 wants the recovery copy on storage this host
  does not own; adding a path here that points at this host would satisfy a parser and not the
  requirement. If `config:check` demands it at stage 6, that output is the finding — record it rather
  than inventing a path.
- `RETENTION_SCHEDULE_ACTIVE=false` is correct today. It becomes `true` only when D-02's validation
  record covers this build; staging sat with the key **absent entirely** for two weeks, which is not the
  same thing and was invisible to `config:check` (TD-CFG-01). Since 5 December `config:check` reports this
  key explicitly — `false (the schedule does not run)` or `absent — the documented default is false` — so
  "absent" and "set to false" are now different lines rather than the same silence.
- `NOTIFY_DRIVER=http` is the bridge, which is what the credential register defers Brevo against. If the
  cutover sets `brevo` instead, the register's deferral ends by itself on the next gate run and the key
  becomes an outstanding rotation — see `production-configuration.md`, "One unresolved contradiction".

---

## 2. Bootstrap: prepare a schema without publishing anything

A host that has never migrated cannot pass its own release gates — four of the seven read tables the
migrations create — so the ordinary deploy refuses before it migrates. `--bootstrap` is the one path that
breaks that circle without weakening the gate (`deploy-rehearsal.md` §6.3).

```bash
cd /home/hakimevx/domains/booking.hakimerad.com
bash deploy.sh --bootstrap 20261205-012446 release-20261205-012446.zip \
  2b52849800778c6ca7a4f2188a7f1d9922504d55592361fbcd0abef0546c7658
```

It verifies the checksum, extracts to `releases/20261205-012446`, composes dependencies, links `.env` and
`var`, skips the pre-deployment backup (nothing serves, so there is no schema to protect), runs
`config:check`, migrates, verifies `migrate:status`, reports the gates against the tables it just created,
and **stops**. It touches no document root, writes no entry point, moves no `current`.

**Read the output before continuing.** The three lines that matter:

| Line | Means |
|---|---|
| `config:check` | the production values are accepted. A failure here is a `.env` value, and re-running is safe: extraction is idempotent |
| `migrate` | 50+ migrations applied. A permission error here means §0's `SHOW GRANTS` question was answered wrongly |
| the gate report | seven rows with their states. Expect **1 of 7 not met** — credentials, `PARTIAL` |

---

## 3. An encrypted backup, now that a schema exists

```bash
releases/20261205-012446/bin/console db:backup --require-encryption
ls -l var/backups/ | tail -3
```

This is the first archive that matters: the schema is real, and step 5 cannot publish without one being
taken anyway. Verify it is encrypted (`.enc`) and non-trivial in size.

---

## 4. The attestations — the part no script can do

The gate report names five owners and seven rows. Nothing transfers from a development database, so each
of these is done in the environment being prepared, by the role that owns it:

| Gate row | Who | What |
|---|---|---|
| Policy publication (D-01) | Legal / Data Protection | publish the three pages with approver and approval date |
| Retention activation (D-02) | Legal / Data Protection | validation record for this build's fingerprint, then `RETENTION_SCHEDULE_ACTIVE=true` |
| Intussusception sign-off (D-03) | Clinical Approver | the page is already gated on the recorded sign-off |
| Escalation routes (D-06) | Operations / Clinical | `escalation:seed-register`, then record and verify the five routes |
| Operational coverage (D-07) | Operations | holder **and** deputy for the five appointments |
| Backup readiness | Engineering | the restore drill: `db:restore-drill --record` |
| Credential readiness (D-10) | Operations Lead | the five outstanding rows, plus the D-08 recovery copy |

**How the four site-dependent rows are closed before the site exists.** Four of these rows were closed
only from administration screens, and the screens only exist once the release is published — while stage 6
refuses to publish while a gate is unmet. Until 6 December that made the first deploy impossible by
construction. Four console commands now close them in the prepared environment, each calling the same
use-case its screen calls, so the permission, validation and audit entry are identical:

```bash
C=releases/20261205-012446/bin/console

# D-01 and D-03. The approver, the approval date and the effective date come from
# database/content/service-pages.php — the file Legal approves. This command cannot type one.
$C content:sync
$C content:publish policy.privacy --actor=<approver-email> --yes
$C content:publish policy.booking --actor=<approver-email> --yes
$C content:publish policy.referral --actor=<approver-email> --yes
$C content:publish service.intussusception --actor=<approver-email> --yes

# D-06. Recording is not verifying: a filled-in route counts only once somebody says who answered it.
$C escalation:seed-register
$C escalation:record primary --label="…" --contact-name="…" --contact-phone="+251…" --actor=<email> --yes
$C escalation:verify primary --note="who confirmed the number, how, and when" --actor=<email> --yes
# …the same pair for secondary, receiving_team, after_hours and technical_fallback

# D-07. Coverage is a holder AND a deputy; recording a vacancy is allowed and is reported as uncovered.
$C appointments:assign operations_lead --holder="…" --deputy="…" --actor=<email> --yes
# …the same for the other four appointments
```

At the end: `releases/20261205-012446/bin/console release:gates` must report **7 of 7 met**. It is the
same code the deploy asks, so there is no second opinion to shop for.

---

## 5. Publish, with the ordinary deploy

```bash
cd /home/hakimevx/domains/booking.hakimerad.com
bash deploy.sh 20261205-012446 release-20261205-012446.zip \
  2b52849800778c6ca7a4f2188a7f1d9922504d55592361fbcd0abef0546c7658
```

This is the only path that moves `current`. It re-verifies (and prints the artifact's `RELEASE` stamp, so a
release can be traced to a commit), backs up, asks the gates, migrates (a no-op by now), publishes assets,
installs the document-root rules, publishes the constant entry point, moves the symlink, and smokes the
application (`/`, `/healthz`, `/login`, `/admin` 403 expected) **and the ten published URLs**. The static
marketing page is replaced at step 8 — that replacement is intended
(`credential-production-checklist.md` §0).

**The redirect map is no longer a manual step.** Stage 8 installs `deploy/htaccess.<target>` from the
artifact into `public_html/.htaccess` whenever it differs from what is there, keeping the previous file as
`var/backups/htaccess-<stamp>.bak`. It refuses to install a file whose `AuthUserFile` does not exist on the
host, and `SKIP_HTACCESS=1` turns the whole step off. Before this existed the map was copied in by hand at
cutover and nothing carried it afterwards: on 10 December the published release served 404 on five indexed
URLs while the deploy printed `RELEASE … OK` (TD-BLD-03, TD-DEP-02). If an artifact predates this change it
carries no `deploy/`, the deploy says so by name, and the manual copy is still the fallback:

```bash
cp deploy/htaccess.production public_html/.htaccess && chmod 644 public_html/.htaccess
```

Rollback, if smoke fails: `bash deploy.sh --rollback 20261204-…` naming the previous release. On a first
deploy there is no previous release, so the fallback is the pre-cutover static page, kept in
`public_html/` by the adoption path — confirm what that is *before* running step 5, not after.

---

## 6. Then rotate the panel password

The panel password guards the DirectAdmin sign-in **and** the FTPS account, and it has been transmitted in
plain text twice — 18 November and 4 December 2026. Under D-10 that is an exposure event that has already
occurred, not a tidy-up.

Do it after step 5 and not before: rotating it invalidates the FTPS credential the release was uploaded
with, and doing it before would mean rotating twice in one window.

1. Panel → *Account Manager* → change password → sign out and back in **and** connect over FTPS. They are
   one secret on two surfaces, so verifying one verifies neither.
2. `database/operations/credential-inventory.php`: `'rotated_on' => null,` → the date, in one commit.
3. `php bin/console security:credentials` — the row must read `rotated <date>`, not `unobservable`.
4. Update `DEPLOY_FTP_PASS` wherever the operator holds it. The old value still authenticates until the
   panel change propagates; after it, it authenticates nothing.

Until step 3 is committed, `credential_readiness` stays `PARTIAL` and says why. That is the correct state
for a credential that has been exposed and not yet replaced.

---

## 7. What this procedure does not cover

- **The change window and clinical cover.** §4 of the general instructions; a written agreement with a
  named person on call, and no deploy during consulting hours.
- **The schedule.** `outbox:dispatch`, `notify:dispatch-check`, `diag --quiet`, `db:backup` and
  `retention:purge` expect a scheduler on this host, and this procedure does not install one.
  `single-instance-contract.md` lists them with their cadences, says what a missed run costs, and gives the
  three commands that prove only one scheduler exists.
- **HSTS at the edge.** The application cannot set `Strict-Transport-Security`; the vhost must. Staging
  was observed sending none.
- **DNS.** The nameservers are `ns5`/`ns6.private-nameserver.net`. The domain already answers, so this is
  a confirmation rather than a step — but confirm it on the day, because a nameserver change during a
  cutover is the failure that looks like an application bug.
