# Production configuration and deferred surfaces

**Decisions:** HR-ENG-DEC-R1-003 **D-13** (confirm production domain, TLS and session settings) and
**D-11** (defer the alternative document route past the freeze).
**Confirmed by:** Dawit Muluneh, 2026-11-26. **Applied at:** deployment, not by commit.

---

## 1. D-13 — the values production must carry

These are the settings whose local defaults are wrong for a public deployment. Nothing here is secret;
secrets live in the credential register.

| Setting | Local default | Production value | Why it matters |
|---|---|---|---|
| `APP_ENV` | `local` | `production` | Selects production behaviour, including the notification readiness refusal (D-09) |
| `APP_URL` | `http://localhost:8000` | `https://booking.hakimerad.com` | Absolute links in notifications and the reset flow; a wrong host sends patients to a dead domain |
| `APP_DEBUG` | `true` | **`false`** | A stack trace on a clinical page is both a disclosure and an alarm |
| `SESSION_SECURE` | `false` | **`true`** | Without it the session cookie is sent over plain HTTP the moment anything downgrades |
| `SESSION_LIFETIME` | `7200` (2 h) | `7200`, reviewed | Long enough for a coordinator's working session, short enough that an unattended kiosk does not stay signed in |
| `SESSION_NAME` | `booking_session` | unchanged | The name reveals nothing about the stack |
| `LOG_LEVEL` | `debug` | `warning` | Debug logs carry patient references |
| `NOTIFY_DRIVER` | `log` | `brevo` | `notify:preflight` refuses `log` in production, by design |

**TLS:** terminated at the host, with HTTP redirected to HTTPS at the edge. The application does not
redirect; it assumes the host does, which is why `APP_URL` must be the `https://` form.

### The host this describes — confirmed 4 December 2026

D-13 named the domain; it did not name the environment the domain points at. The owner has now
confirmed the rest, and the credential register dates against these facts rather than against a
workstation:

| Item | Value |
|---|---|
| Host | `uk-shared01.dapanel.net`, DirectAdmin account `hakimevx` |
| Application root | `/home/hakimevx/domains/booking.hakimerad.com` |
| Database | `hakimevx_booking` |
| Runtime database user | `hakimevx_booking`, created by the panel together with the database (one user per database — `host-accounts.md` §Database users). It reaches **only its own schema**: no other database on the account, and no server-level right such as `CREATE DATABASE`. Migrations run as this user, so it necessarily holds DDL *inside* `hakimevx_booking`; `SHOW GRANTS FOR CURRENT_USER()` settles the exact list, and it is step 0 of `production-cutover.md` |
| What serves there today | a static marketing page dated 6 November. **Replacing it is intended** |

That last row is the one worth stating: "production" was previously a domain name pointing at a
placeholder, so every credential row dated against it would have dated a staging or workstation change.
See `credential-production-checklist.md` §0 for what that means for the register and §0.2 for the one
credential deliberately left outstanding until the cutover.

### One unresolved contradiction: the notification driver

Two records disagree, and neither is mine to overrule:

- **this page (D-13)** says production carries `NOTIFY_DRIVER=brevo`;
- **the credential register and D-09**, as recorded in `credential-rotation.md` §5 and in the
  `NOTIFY_HTTP_TOKEN` entry, treat the notification bridge as the **adopted** path.

Nothing in the code forces the question: `notify:preflight` refuses `log` in production, not `brevo`, so
either value deploys. The credential register defers `NOTIFY_BREVO_API_KEY` on the basis of the second
record, with a review date, and prints the row by name on every gate run rather than hiding it.

**The register no longer depends on somebody remembering this.** The deferral names the setting that ends
it —

```php
'ends_when' => ['NOTIFY_DRIVER' => 'brevo'],
```

— and `release:gates` reads that setting on every run. The day production's `.env` carries
`NOTIFY_DRIVER=brevo`, the deferral ends by itself: `NOTIFY_BREVO_API_KEY` returns to the outstanding
count and the gate says which setting did it. So both outcomes are already safe:

| What production ships | What happens on the first gate run after it |
|---|---|
| `NOTIFY_DRIVER=http` (the bridge) | the deferral stands, and lapses on 2027-03-04 if nobody revisits it |
| `NOTIFY_DRIVER=brevo` | the deferral ends, the key is counted as a gap, and the gate asks for its date |

What still needs a person is the tidying, not the truth: if `brevo` ships, record `issued_on` for the day
the key was issued and delete the `deferred` block in the same commit that sets the driver. If the bridge
is the transport, correct the `brevo` row in the D-13 table above so two records stop disagreeing about
the same fact. A deferral standing while production sends through the provider it deferred is the one way
this register could say something false about production, and it is now closed by code rather than by a
paragraph requiring a future commit.

### How to confirm, rather than assume

```bash
php bin/console config:check         # every documented key, one line each
php bin/console notify:preflight     # names the notification gaps
php bin/console doctor               # environment, extensions, database, migrations
```

`config:check` reports all **32** keys `.env.example` documents, in that file's order, and exits non-zero
only on the findings that stop a boot. Each key carries a policy, and the policy decides what its absence
means:

| Policy | Absence is | Examples |
|---|---|---|
| required | an error — there is no default | `DB_NAME`, `DB_USER` |
| production | a warning in production, unremarkable elsewhere | `APP_URL`, `DB_HOST`, `DB_PORT`, `DB_CHARSET`, `DB_PASSWORD` |
| defaulted | fine, and the report names the default in force | `RETENTION_DAYS` → 2557 days, `NOTIFY_DRIVER` → log |

Three things it catches that nothing else did, because the code around them is deliberately forgiving:

- **A typo in `APP_ENV`.** `isProduction()` compares for the exact string, so `APP_ENV=prod` is *not*
  production — which permits a debug error page and an insecure session cookie on a host that believes
  otherwise. An unrecognised value is an error.
- **A value that silently becomes a default.** `Env::int()` and `Env::bool()` fall back rather than fail, so
  `DB_PORT=33o6` is 3306 and `RETENTION_SCHEDULE_ACTIVE=maybe` is false. The report says what was written
  and what the application reads.
- **A `NOTIFY_DRIVER` that is not a driver.** `Config::notificationDriver()` normalises an unknown name to
  `log`, and `log` marks every message sent while writing it to a file.

`ConfigurationCheck::KEYS` is the list, and `ConfigurationKeysTest` fails if it and `.env.example` ever
disagree — adding a key to the documentation without a check is what produced the "four of thirty-two"
gap this replaces.

Then, signed in over HTTPS, check the response headers once:

```
Set-Cookie: booking_session=…; Secure; HttpOnly; SameSite=Lax
```

A cookie without `Secure` in production is a finding, not a preference.

### What is not covered here

`APP_KEY`/`APP_SECRET` rotation, database credentials and the backup key are the credential register's
subject (`docs/operations/credential-rotation.md`), not this page. D-07 remains deferred by the owner, so
those are still unrotated.

## 2. D-11 — the alternative document route is deferred

The operating model accepts a fallback channel at `documents.hakimerad.com` for clinical documents that
cannot be uploaded. **It is deferred past the freeze and must not be described anywhere as available.**

Verified on 26 November 2026 by searching the templates, content sources and application code for
`documents.hakimerad`, "document portal" and "Documents portal": **no public copy names it.** That is the
whole of this decision — a deferral is only real if the copy agrees with it.

If it is ever built, it needs its own security review before it accepts a patient document, because a
second intake channel doubles the surface at the moment the first one is still unproven.

### Guard for whoever edits copy next

Adding a sentence about a document portal is a decision, not an edit. If a page needs to say where a
document can be sent, the answer today is the contact details in the appointment communication — nothing
else exists.
