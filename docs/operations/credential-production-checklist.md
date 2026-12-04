# Production credential checklist — seven rotations, seven commits

**Purpose:** close the `credential_readiness` gate for **production** without reading a second document
per credential. One row below carries everything a rotation needs: who holds it, the validation that
proves the new value works, and the exact edit so the commit records it.

**Scope:** production only. Staging does not use this file; staging runs on the acceptance record in
`database/operations/staging-credential-acceptance.php`, and the reasoning behind that is §11 of
`docs/operations/credential-rotation.md`.

**Current state, 4 December 2026:** `php bin/console release:gates` reports `[PARTIAL] Credential
production readiness` — **5 of 8** credentials have no rotation or issue date on record. `APP_SECRET`
carries `rotated_on '2026-11-26'` and is not on this list; `STAGING_BASIC_AUTH` was rotated on 3 December
2026 (row 6) and is not outstanding either; `NOTIFY_BREVO_API_KEY` is deferred under D-09 and is counted
separately, by name (§0.3).

---

## 0. What production is — decided 4 December 2026

This section used to be titled "there is no production environment", and it was right to be. The owner
has since answered the question it could not, and the answer is now a fact the register can be dated
against rather than a sentence waiting on one:

| Question | Answer, 4 December 2026 |
|---|---|
| Production host | `uk-shared01.dapanel.net`, DirectAdmin account `hakimevx`, domain `booking.hakimerad.com` |
| What serves there today | a static marketing page dated 6 November. **Replacing it is intended**, not a migration to be avoided |
| Database | `hakimevx_booking`, with the panel-created user of the same name. It reaches only that schema; `SHOW GRANTS FOR CURRENT_USER()` is the check, and step 0 of `production-cutover.md` |
| When production's credentials are dated | at the cutover, from the values that are issued then — none of them is a rotation of a value already in service |

So the gate's question now has a subject. What it does not have is an application: measured read-only on
the host the same day, before any of the above was decided —

```
/home/hakimevx/domains/booking.hakimerad.com/
  app/  bin/  config/  config.php  public_html/  var/     # no .env, no bin/console
  readlink current  -> not a symlink (the release layout is not in use)
  ls releases/      -> No such file or directory
  GET /        -> 200   a marketing page, not the application
  GET /healthz -> 404
  GET /login   -> 404
  GET /admin   -> 404
```

**The booking application is not deployed to production.** What answers at `booking.hakimerad.com` is a
static site in a flat layout dated 6 November, with no environment file and no console, so it has no
database binding this checklist could rotate. Nothing on it can be honestly dated by a rotation, because
there is nothing there to rotate: a `rotated_on` date entered today would date a change made on staging or
on a workstation and record it as a production fact.

That is the same defect this project has refused three times — D-07 on appointments, the retention record
on periods, and the staging acceptance on credentials. A register that cannot tell a production secret from
a staging one is not evidence about production; it is evidence about where the file was edited.

**So the order is not "six rotations".** It is:

1. **Decide what production is.** Done, 4 December 2026 — the table above. The gate's question has a
   subject from that day.
2. **Create the environment** — database, user, `.env`, release layout. `deploy.sh --bootstrap` is the
   path that exists for this: an ordinary deploy asks the gates before it migrates, and four gates read
   tables the migrations create, so a host with no schema can never pass the check that gates it. See
   `docs/operations/deploy-rehearsal.md` §6.3 and §6.0 of the deployment instructions.
3. **Issue and date the credentials in it — in `issued_on`, not `rotated_on`.** Every production
   credential on the cutover day is a *creation*: it has never been in service before, so recording it as
   a rotation would put a replacement in the history that never happened. The register now separates the
   two fields, the 90-day interval runs from whichever date exists, and `security:credentials` says which
   one it used. Before the field existed the distinction lived in this paragraph, which is where a
   distinction goes to be forgotten.
4. Only then do rows 1–7 below become **rotations** rather than creations.

Three of the five outstanding rows are affected by that distinction first: `DB_PASSWORD`, `ADMIN_LOGIN`
and `NOTIFY_HTTP_TOKEN` have no production instance at all. `BACKUP_ENCRYPTION_KEY` exists only where the
staging and workstation environments put it, so production gets its own. `PANEL_PASSWORD` is different
again, and is the next section.

### 0.1 `NOTIFY_BREVO_API_KEY` — deferred, and recorded as deferred

Decided 4 December 2026: D-09's adopted transport is the notification bridge (`NOTIFY_DRIVER=http`), so
production sends no mail through Brevo and there is no value in service to rotate. The register entry now
carries a `deferred` block naming the decision, the reason and a review date (2027-03-04), and the gate
reports the row **by name** while leaving it out of the outstanding count.

That is a decision with an expiry, not an exemption. On 2027-03-04 the deferral lapses by itself, the row
becomes an ordinary rotation gap again, and `--require-recorded` fails on it. The alternative — a date
typed to satisfy a gate for a key nobody minted — is the failure this file spent three sections
describing.

### 0.2 `PANEL_PASSWORD` — rotated after the cutover, exposure knowingly outstanding

Decided 4 December 2026: the panel password is **not** rotated before the cutover. It stays an open
exposure event until the window, and the register says so rather than rounding it up.

What that means, written down because a deferral without its cost recorded is how a control disappears:

- **The exposure is real and already happened.** The value has been in a chat transcript and in a
  plaintext file since 18 November 2026. It guards both the DirectAdmin sign-in and FTPS, which the
  deploy uploads over — one secret, two surfaces.
- **It is one act in the window, not before it.** Rotating it before the cutover means rotating it twice,
  because the deploy over FTPS needs the current one. The window is where both surfaces can be verified
  together.
- **The date it lands on is `rotated_on`, not `issued_on`.** This is the one production credential that
  genuinely replaces a value already in service.
- **Until then the gate stays `partial` and names it.** `security:credentials` reports the row as
  `UNOBSERVABLE` with the request date; the credential gate's detail ends with the sentence that the panel
  password is already an exposure event. Neither is a formality to be removed — they are the record that
  the deferral was chosen, by whom, and when.

---

## 1. The seven, in one table

Find each row by its key in `database/operations/credential-inventory.php`, not by a line number: the
entry's `'key' => '<CREDENTIAL>'` is stable, and the earlier line references in this table had already
drifted by the time the first rotation was recorded. The value to change is the `'rotated_on' => null,`
inside that credential's entry — nothing else in the file moves.

| # | Credential | Custodian | §5 verification (must pass before the commit) | The edit |
|---|---|---|---|---|
| 1 | `DB_PASSWORD` | Dawit Muluneh | `php bin/console doctor` reports `db-connect` **and** `php bin/console migrate:status` lists without error | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |
| 2 | `BACKUP_ENCRYPTION_KEY` | Dawit Muluneh | `php bin/console db:backup --require-encryption` writes `*.enc`, then `php bin/console db:restore-drill` on that file prints identical row counts | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |
| 3 | `NOTIFY_BREVO_API_KEY` | Dawit Muluneh | **deferred — no rotation is due.** Out of service under D-09 until 2027-03-04 (§0.1). If Brevo is ever adopted, delete the `deferred` block in the same commit that sets `NOTIFY_DRIVER=brevo` and `'rotated_on'` to the day the key was issued | none today |
| 4 | `NOTIFY_HTTP_TOKEN` | Dawit Muluneh | a dispatch to the configured bridge returns 2xx; the same call with a wrong token returns 401 rather than a retry storm | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |
| 5 | `PANEL_PASSWORD` | Bewnet | sign in to the DirectAdmin panel **and** connect over FTPS — one secret, two surfaces, so verifying one verifies neither | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` — **in the cutover window** (§0.2) |
| 6 | `STAGING_BASIC_AUTH` | Bewnet | **done 2026-12-03** — unauthenticated `401`, new credential `200` on `/` and `/healthz`, wrong credential `401` | recorded: `'rotated_on' => '2026-12-03',` |
| 7 | `ADMIN_LOGIN` | Dawit Muluneh | sign in as the account and confirm the audit trail records the session | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |

Row 6 also carries a second lesson, because it went wrong before it went right: the htpasswd file must
stay at mode **644**. At 640 the LiteSpeed worker cannot read it and every credential is refused,
including the correct one, which from outside is indistinguishable from a wrong password. See §11 of
`credential-rotation.md`.

`YYYY-MM-DD` is **the day the new value was put into service**, not the day the ticket was opened and not
the day it was requested. A date earlier than the act is the same lie as no date at all, only harder to
audit; `security:credentials` rejects a date in the future as `invalid` for exactly this reason.

**Which field.** `rotated_on` for a value that replaced an earlier one; `issued_on` for a value that has
never been in service before and is being dated for the first time. On the cutover day rows 1, 2, 4 and 7
are `issued_on` and row 5 is `rotated_on`. The register refuses both fields on one entry when
`rotated_on` predates `issued_on`, and refuses a `deferred` block beside either — a secret cannot be
simultaneously in service and out of it. `security:credentials` prints `issued <date>, never rotated` for
the first case, so a reader is never left to guess which kind of date they are looking at.

---

## 2. Per-credential commit recipe

Every rotation is one commit. Copy the block, replace the date, run the checks, commit:

```bash
# 1. Rotate the value through the provider or the application, deploy it to the consumer, and run the
#    verification for that row above. Do not proceed until it passes: a rotation that was not verified
#    is a rotation a user will discover.

# 2. Record it. One line, one credential, one commit.
#    database/operations/credential-inventory.php, inside the entry for <CREDENTIAL>:
#        'rotated_on' => null,   ->   'rotated_on' => 'YYYY-MM-DD',   # replaced an earlier value
#        or add                      'issued_on'  => 'YYYY-MM-DD',   # first day in service
#    Not both, unless the replacement came after the issuance.

# 3. Prove the register agrees with itself.
php bin/console security:credentials

# 4. Commit. The message is what makes the diff an audit trail rather than a diff.
git add database/operations/credential-inventory.php
git commit -m "Rotate <CREDENTIAL>: new value in service YYYY-MM-DD

Verified by: <the verification from the table above, and what it printed>
Old value: revoked | retained until <date> (backup key only — see §8 of credential-rotation.md)"
```

**One credential per commit.** Two rotations in one commit make the date ambiguous for both, and the
register's whole claim is that a date means something.

**Do not batch the seven into one commit at the end.** If a validation fails after the fact, a batched
commit cannot be partially reverted without rewriting dates that were never true at the same time.

---

## 3. After the seventh commit

```bash
php bin/console security:credentials --require-recorded   # exits 0 when every row carries a date
php bin/console release:gates                            # no target: this is the production answer
```

The credential row flips from `[PARTIAL]` to `[MET]` when — and only when — all of the following hold, and
the gate evaluates them independently:

1. every credential carries a `rotated_on` or an `issued_on` date, or is deferred with a review date
   that has not yet passed,
2. every credential names a custodian,
3. `BACKUP_RECOVERY_KEY_FILE` points at a file that exists.

Number 3 is separate from the seven rotations and is not closed by any of them. §10 of
`credential-rotation.md` records that the current copy sits on the same host as the key it protects,
which is recoverable from a file-level mistake and not from a host-level one. If that copy is missing on
the release host, the gate stays `partial` with seven rotations recorded.

---

## 4. State on 4 December 2026, and the order that costs least

The seven are independent, but they are not equally cheap, and they are not all the same kind of work. One
is done, one is decided and deferred, three are creations of values that do not exist in production yet,
and one is a rotation of a value that is genuinely in service. That distinction matters more than the
ordering: a checklist that calls all five "rotations" sends the operator looking for a provider key that
was never issued.

| Order | Credential | Today | Custodian | What it actually needs |
|---|---|---|---|---|
| — | `STAGING_BASIC_AUTH` | **done 2026-12-03** | Bewnet | nothing; recorded, verified, and removed from the staging acceptance's coverage list |
| 1 | `PANEL_PASSWORD` | in use, held outside this host | Bewnet | **the open exposure event, rotated in the cutover window** (§0.2). The value has been in a chat transcript and a plaintext file since 18 November. One panel change, two surfaces: DirectAdmin sign-in *and* FTPS, which the deploy uploads over |
| 2 | `DB_PASSWORD` | set in `.env` | Dawit Muluneh | a low-traffic window: rotate the user, put the new value in the environment, redeploy. Both `doctor` (`db-connect`) and `migrate:status` must pass after |
| 3 | `ADMIN_LOGIN` | exists in the database | Dawit Muluneh | a database act with no hosting dependency — do it in the same window as the database password. Verify by signing in and reading the audit trail entry for that session |
| 4 | `NOTIFY_HTTP_TOKEN` | **empty today** | Dawit Muluneh | this is a *creation*, not a rotation: the `http` bridge is the adopted path (D-09) and no token has been issued. Date it the day it is first put in service, not the day it is minted |
| 5 | `NOTIFY_BREVO_API_KEY` | **decided 4 December 2026: deferred** (§0.1) | Dawit Muluneh | **nothing to do until 2027-03-04.** D-09 adopted the bridge, so no key is in service; the register now says so with a decision, a reason and a review date, and the gate names the row instead of counting it. If Brevo is adopted, delete the block and record the issue date |
| 6 | `BACKUP_ENCRYPTION_KEY` | set; `interval_days` is null by design | Dawit Muluneh | last, and only with §8 of `credential-rotation.md` open. Archives written under the old key are unreadable once it is destroyed, so the old key is retained until every such archive has expired or has been re-encrypted and verified. Verify with `db:backup --require-encryption` then `db:restore-drill` |

**Ordering logic.** The panel password goes first because it is the only item where the exposure has already
happened, and because rotating it also rotates the FTPS account every later step needs. The database and
admin credentials share one window because both want the application quiet. The token and the provider key
come after because neither is an exposure today. The backup key goes last because it is the only rotation
that can destroy evidence.

**The one decision that changed the shape of this list — made, 4 December 2026.** Item 5 was not work, and
it is now a register amendment rather than an outstanding row: six became five, and the one row that could
never be closed by an operator is closed by the decision that owns it. What the amendment is not is a
quiet deletion — the gate prints the key, the decision and the review date on every run, so the count
falling is explained rather than merely observed.

**What is not on this list and still blocks the gate.** `BACKUP_RECOVERY_KEY_FILE` must point at a file that
exists, and §10 of `credential-rotation.md` records that the current copy sits on the same host as the key
it protects — recoverable from a file-level mistake, not a host-level one. No rotation closes it.

---

## 5. What this checklist does not cover

- **The value itself.** The register holds names and dates, never secrets. Nothing here tells you where a
  password is stored; that is the custodian's business and the vault's.
- **Custody.** Six secrets sit with one person, who holds both the Engineering Lead and Product Owner
  offices; two sit with the Operations Lead. Recorded in §2 of `credential-rotation.md` as a decision
  somebody took rather than a pattern that emerged.
- **Reuse.** Nothing detects that a value was copied between systems. The register says so rather than
  claiming a control only an attestation can give.
- **Staging.** Handled by the acceptance record, and deliberately not by this file.
