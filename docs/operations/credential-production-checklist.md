# Production credential checklist — seven rotations, seven commits

**Purpose:** close the `credential_readiness` gate for **production** without reading a second document
per credential. One row below carries everything a rotation needs: who holds it, the validation that
proves the new value works, and the exact edit so the commit records it.

**Scope:** production only. Staging does not use this file; staging runs on the acceptance record in
`database/operations/staging-credential-acceptance.php`, and the reasoning behind that is §11 of
`docs/operations/credential-rotation.md`.

**Current state, 3 December 2026:** `php bin/console release:gates` reports `[PARTIAL] Credential
production readiness` — **6 of 8** credentials have no rotation on record. `APP_SECRET` carries
`rotated_on '2026-11-26'` and is not on this list; `STAGING_BASIC_AUTH` was rotated on 3 December 2026
(row 6) and is not outstanding either.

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

## 4. Order that costs least

The seven are independent, but they are not equally cheap, and two of them have lead times:

| Order | Credential | Why here |
|---|---|---|
| 1 | `PANEL_PASSWORD` | It is the open exposure event (S1/S2): the value has been in a chat transcript and a plaintext file since 18 November. Rotating it also rotates the FTPS account, which the third item needs. |
| 2 | `STAGING_BASIC_AUTH` | Edited over FTPS, so it is easiest immediately after the panel password changed and the connection is open. Same custodian, same session. |
| 3 | `DB_PASSWORD` | Needs a low-traffic window: the application must be redeployed with the new value. |
| 4 | `ADMIN_LOGIN` | A database act with no hosting dependency; do it in the same window as the database password. |
| 5 | `NOTIFY_HTTP_TOKEN` | Cheap once the bridge endpoint is reachable, and the 401 test needs a second call. |
| 6 | `NOTIFY_BREVO_API_KEY` | Deferred by D-09 (`NOTIFY_PRODUCTION_APPROVED` gates production email). Rotate only if the key is still to be used; if Brevo is abandoned, the honest record is a register amendment, not a date. |
| 7 | `BACKUP_ENCRYPTION_KEY` | Last, and only with §8 open in front of you. Archives written under the old key are unreadable once it is destroyed, so the old key is retained until every such archive has expired or been re-encrypted and verified. |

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
