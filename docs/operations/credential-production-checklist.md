# Production credential checklist — seven rotations, seven commits

**Purpose:** close the `credential_readiness` gate for **production** without reading a second document
per credential. One row below carries everything a rotation needs: who holds it, the validation that
proves the new value works, and the exact edit so the commit records it.

**Scope:** production only. Staging does not use this file; staging runs on the acceptance record in
`database/operations/staging-credential-acceptance.php`, and the reasoning behind that is §11 of
`docs/operations/credential-rotation.md`.

**Current state, 4 December 2026:** `php bin/console release:gates` reports `[PARTIAL] Credential
production readiness` — **6 of 8** credentials have no rotation on record. `APP_SECRET` carries
`rotated_on '2026-11-26'` and is not on this list; `STAGING_BASIC_AUTH` was rotated on 3 December 2026
(row 6) and is not outstanding either.

---

## 0. Read this before starting: there is no production environment

Measured on the host on 4 December 2026, read-only:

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
database binding this checklist could rotate. Nothing here can be honestly closed by a rotation, because
there is nothing to rotate: a `rotated_on` date entered today would date a change made on staging or on a
workstation and record it as a production fact.

That is the same defect this project has refused three times — D-07 on appointments, the retention record
on periods, and the staging acceptance on credentials. A register that cannot tell a production secret from
a staging one is not evidence about production; it is evidence about where the file was edited.

**So the order is not "seven rotations".** It is:

1. **Decide what production is** — that `booking.hakimerad.com` is the intended host, that replacing what
   serves there today is intended, and which database and user the application will use. Until that is
   decided, the gate's question has no subject.
2. **Create the environment** — database, user, `.env`, release layout — by deploying with
   `deploy.sh`, which is what adopts the `current` layout on that host.
3. **Issue and date the credentials in it.** For a credential that has never existed in production,
   the honest `rotated_on` is its **first day in service**, not a rotation. The register does not
   currently distinguish the two, and until it does the distinction lives here.
4. Only then do rows 1–7 below become rotations rather than creations.

Two of the six rows are affected first: `DB_PASSWORD` and `ADMIN_LOGIN` have no production instance at
all. `BACKUP_ENCRYPTION_KEY` and `APP_SECRET` exist only where the staging and workstation environments
put them. `PANEL_PASSWORD` and `STAGING_BASIC_AUTH` are hosting credentials and do exist, which is why the
panel password is still the one item on this list that can be closed before production exists — and it is
also the open exposure.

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
| 3 | `NOTIFY_BREVO_API_KEY` | Dawit Muluneh | `php bin/console outbox:dispatch` returns a provider id rather than a 401, **and** `php bin/console outbox:receipt` accepts it | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |
| 4 | `NOTIFY_HTTP_TOKEN` | Dawit Muluneh | a dispatch to the configured bridge returns 2xx; the same call with a wrong token returns 401 rather than a retry storm | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |
| 5 | `PANEL_PASSWORD` | Bewnet | sign in to the DirectAdmin panel **and** connect over FTPS — one secret, two surfaces, so verifying one verifies neither | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |
| 6 | `STAGING_BASIC_AUTH` | Bewnet | **done 2026-12-03** — unauthenticated `401`, new credential `200` on `/` and `/healthz`, wrong credential `401` | recorded: `'rotated_on' => '2026-12-03',` |
| 7 | `ADMIN_LOGIN` | Dawit Muluneh | sign in as the account and confirm the audit trail records the session | `'rotated_on' => null,` → `'rotated_on' => 'YYYY-MM-DD',` |

Row 6 also carries a second lesson, because it went wrong before it went right: the htpasswd file must
stay at mode **644**. At 640 the LiteSpeed worker cannot read it and every credential is refused,
including the correct one, which from outside is indistinguishable from a wrong password. See §11 of
`credential-rotation.md`.

`YYYY-MM-DD` is **the day the new value was put into service**, not the day the ticket was opened and not
the day it was requested. A date earlier than the act is the same lie as no date at all, only harder to
audit; `security:credentials` rejects a date in the future as `invalid` for exactly this reason.

---

## 2. Per-credential commit recipe

Every rotation is one commit. Copy the block, replace the date, run the checks, commit:

```bash
# 1. Rotate the value through the provider or the application, deploy it to the consumer, and run the
#    verification for that row above. Do not proceed until it passes: a rotation that was not verified
#    is a rotation a user will discover.

# 2. Record it. One line, one credential, one commit.
#    database/operations/credential-inventory.php, inside the entry for <CREDENTIAL>:
#        'rotated_on' => null,   ->   'rotated_on' => 'YYYY-MM-DD',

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

1. every credential carries a `rotated_on` date,
2. every credential names a custodian,
3. `BACKUP_RECOVERY_KEY_FILE` points at a file that exists.

Number 3 is separate from the seven rotations and is not closed by any of them. §10 of
`credential-rotation.md` records that the current copy sits on the same host as the key it protects,
which is recoverable from a file-level mistake and not from a host-level one. If that copy is missing on
the release host, the gate stays `partial` with seven rotations recorded.

---

## 4. State on 4 December 2026, and the order that costs least

The seven are independent, but they are not equally cheap, and they are not all the same kind of work. One
is done, three are rotations of values that exist, one is a creation, and one is a decision about whether
the credential should be on the list at all. That distinction matters more than the ordering: a checklist
that calls all six "rotations" sends the operator looking for a provider key that was never issued.

| Order | Credential | Today | Custodian | What it actually needs |
|---|---|---|---|---|
| — | `STAGING_BASIC_AUTH` | **done 2026-12-03** | Bewnet | nothing; recorded, verified, and removed from the staging acceptance's coverage list |
| 1 | `PANEL_PASSWORD` | in use, held outside this host | Bewnet | **the open exposure event.** The value has been in a chat transcript and a plaintext file since 18 November. One panel change, two surfaces: DirectAdmin sign-in *and* FTPS, which the deploy uploads over |
| 2 | `DB_PASSWORD` | set in `.env` | Dawit Muluneh | a low-traffic window: rotate the user, put the new value in the environment, redeploy. Both `doctor` (`db-connect`) and `migrate:status` must pass after |
| 3 | `ADMIN_LOGIN` | exists in the database | Dawit Muluneh | a database act with no hosting dependency — do it in the same window as the database password. Verify by signing in and reading the audit trail entry for that session |
| 4 | `NOTIFY_HTTP_TOKEN` | **empty today** | Dawit Muluneh | this is a *creation*, not a rotation: the `http` bridge is the adopted path (D-09) and no token has been issued. Date it the day it is first put in service, not the day it is minted |
| 5 | `NOTIFY_BREVO_API_KEY` | **empty and unused** — the driver is `log` | Dawit Muluneh | **a decision, not an action.** Brevo is deferred by D-09. Either record a date when a key is genuinely created, or amend the register to remove it. The gate cannot be closed by inventing a date for a key that does not exist, and it is the one place where the register asks for something no one intends to do |
| 6 | `BACKUP_ENCRYPTION_KEY` | set; `interval_days` is null by design | Dawit Muluneh | last, and only with §8 of `credential-rotation.md` open. Archives written under the old key are unreadable once it is destroyed, so the old key is retained until every such archive has expired or has been re-encrypted and verified. Verify with `db:backup --require-encryption` then `db:restore-drill` |

**Ordering logic.** The panel password goes first because it is the only item where the exposure has already
happened, and because rotating it also rotates the FTPS account every later step needs. The database and
admin credentials share one window because both want the application quiet. The token and the provider key
come after because neither is an exposure today. The backup key goes last because it is the only rotation
that can destroy evidence.

**The one decision that changes the shape of this list.** Item 5 is not work. If Brevo stays deferred, the
honest close is a register amendment naming the decision, which takes the count from six to five and
removes a row that otherwise stays red forever for a reason no operator can fix. That amendment belongs to
whoever owns D-09, and it should be made deliberately rather than by a date typed to satisfy a gate.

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
