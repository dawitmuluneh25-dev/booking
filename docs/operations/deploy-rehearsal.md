# Deployment rehearsal — R-06

**Item:** R-06 in `02-stabilization-action-plan.md`, finding H-05. **Scope:** staging. Production
deployment is out of scope for this document and for this work.
**Release DoD rows it closes:** #8 (a broken artifact aborts safely) and #9 (rollback restores service).

The plan says the rehearsal must be proven *before* any gate-closing conversation, because it is the
only remaining item engineering can complete without the owners. This document is the procedure, the
evidence format, and an honest statement of what has and has not been run.

---

## 1. What "rehearsed" means here

A rehearsal is an execution with a captured result, not a reading of the script. Five cases, each
with a failure mode the release depends on:

| # | Case | Must end with | DoD |
|---|---|---|---|
| 0 | **Adoption** — a host that serves code copied in place is moved to the `current` symlink layout | `readlink current` names the release that was already serving; the site answers exactly as before; re-running does nothing | prerequisite |
| 1 | **Corrupt artifact, correct checksum** — one byte changed after the build published its sha256 | the script stops at *verify artifact*; `current` does not move; nothing is extracted | #8 |
| 2 | **Migration fails** — a release whose `migrate` returns non-zero | the script stops at *migrate*; the previous release is still the one being served; the schema is untouched by the new release because the step that would have changed it is the one that failed | #8 |
| 3 | **Good release, then rollback** — a normal deploy, then `--rollback <previous-id>` | smoke passes on the new release; `readlink current` names the previous one afterwards; both events are in `deployments.log` | #9 |
| 4 | **Unmet release gates** — the gate answer for the target environment is not `met` | the script stops before `migrate`; `current` does not move | #8 |

Case 4 exists because it is the one that actually fires on staging today, and because it is the case
where a rehearsal could be mistaken for a bypass: the correct behaviour is to stop, not to proceed
with a warning.

---

## 2. Why the layout had to change first

Staging was deployed by copying code over the application directory and keeping `<id>-prev`
snapshots. `deploy.sh` in this repository switches releases by moving a `current` symlink. The host
was running a 150-line predecessor of the 275-line script in this repository, so:

- `current` did not exist, and the document root held a **copy** of `index.php` rather than the
  constant entry point;
- a rehearsal would have exercised the older mechanism, not the one that will deploy production;
- the older rollback restored only the directories present in `<id>-prev`. The snapshot for the
  release serving at the time held `bin`, `src` and `public` only, so a rollback would have restored
  three directories and silently left the current `database/`, `templates/` and `vendor/` in place —
  a mixed tree with no warning.

**On staging this was attempted on 3 December and reverted — see §6.1.** The attempt found two
defects that are now fixed, and one property of this host that changes the conclusion: no directory
under `releases/` can serve, because none of them has `vendor/autoload.php`. Adoption here is
therefore not a shape change made in advance; it happens as part of the first new deploy, which is
the only thing that composes a release's dependencies.

The script remains for hosts that do already hold a servable release. It requires `public/index.php`,
`bin/console` **and** `vendor/autoload.php`, skips every `*-prev` snapshot (those are the legacy
script's pre-publish copies, and they are the newest thing in the directory), and prints each
candidate with the reason it was skipped.

```bash
cd /home/hakimevx/domains/staging-booking.hakimerad.com
./adopt-current-layout.sh --check      # report, change nothing
./adopt-current-layout.sh              # adopt, idempotent
```

It links `current` to a release that is **already complete** (`public/index.php` and `bin/console`),
links the shared `.env` and `var/` into that release, keeps the replaced entry point as
`index.php.pre-adoption-<stamp>`, and publishes the constant entry point from `deploy/entrypoint.php`.
It does not touch the database, `.htaccess`, assets, or any release.

**Why the entry point is a file and not a heredoc.** Two scripts now publish it. A copy in each would
be two things to keep in step, and the one that fell behind would be the one nobody was looking at.

---

## 3. Why the gate question had to change

`deploy.sh` asked `release:gates` with no target, which is the **production** answer, on every host.
On staging that meant the credential gate — which staging is explicitly allowed to run with, against a
signed acceptance record — blocked every deploy. The effect was not extra safety; it made the deploy
path unrehearsable, which is the opposite of safety.

The script now asks the question for the environment it deploys to:

```
APP_ENV in $APP_DIR/.env:  production -> --target=production
                           staging    -> --target=staging
DEPLOY_TARGET overrides, for a deliberate test.
anything else            -> refused, not guessed.
```

Production is unchanged: the default is the strict answer, and the staging acceptance record is not
read on that path (see §11 of `credential-rotation.md`).

---

## 4. Running the rehearsal on staging

Executed on the host, because SSH is closed: DirectAdmin → *Advanced Features* → **Terminal**, in
`/home/hakimevx/domains/staging-booking.hakimerad.com`.

```bash
export STAGING_AUTH_USER=...   # the htpasswd user is `staging`
export STAGING_AUTH_PASS=...   # without this, smoke sees 401 and every case "fails" for the wrong reason
```

Then, per case, with `<id>` a fresh timestamp and `<zip>` the artifact:

```bash
./deploy.sh --rollback <previous-id>                    # case 3, second half
./deploy.sh <id> <zip> <sha256>                          # cases 1-4
```

**Capture for each case:** the full stdout, `readlink current` before and after, and the last lines of
`var/logs/deployments.log`. The log is the durable record: `deploy`, `rollback`, `id`, `sha256`,
`operator` and `result` are appended by the script itself, so the evidence does not depend on anyone
remembering to write it down.

A rehearsal whose result is recorded only in a terminal scrollback has not been recorded.

---

## 5. The same control flow, without a host

```bash
bash deploy/tests/rehearsal-selftest.sh
```

Builds a throwaway host in `mktemp -d`, stubs `php`, `composer` and `curl`, and runs cases 0–4 plus a
smoke failure. It asserts exit codes **and** state: `current` unchanged after each refusal, moved after
a success, restored after a rollback, and the two refusals that must happen before extraction.

This is regression cover for the ordering, not a substitute for the host rehearsal. It cannot tell you
that the site came back; it tells you that a change which published before migrating, or moved
`current` before smoke, would have failed here. It runs in CI (`.github/workflows/ci.yml`), so that
change is a red build rather than a discovery.

---

## 6. State on 3 December 2026

| Case | State | Why |
|---|---|---|
| 0 adoption | **attempted on staging, reverted** — see §6.1 | no servable release exists yet on that host |
| 1 corrupt artifact | runnable | stops before any credential or gate is consulted |
| 2 migration fails | **runnable now** | the staging acceptance was signed on 3 December, so the gates step no longer stops the deploy first |
| 3 good release + rollback | **runnable now** | same unblocking; needs a first real release to roll back *from* |
| 4 unmet gates | **must be provoked deliberately** | staging passes all seven gates as of the signature, so this case no longer occurs on its own |

**What the signature changed.** Cases 2 and 3 used to be blocked behind a deploy that reached `migrate`,
which needed `release:gates --target=staging` to be met, which needed
`database/operations/staging-credential-acceptance.php` to be signed. It is signed: Dawit Muluneh,
3 December 2026, review by 3 March 2027. Engineering did not sign it and no rehearsal flag was added to
skip the gates — a bypass would have disproved the one thing this item exists to show.

Two consequences follow, and both are worth stating before the rehearsal rather than discovering in it:

- **Case 4 inverted.** It used to be the free one — "this is what staging does today". It is now the only
  case that requires contriving a failure, so it is the easiest to leave undone while the table still
  reads as if it ran.
- **Case 3 needs a rollback target.** A rollback restores the *previous* release. On a host with nothing
  servable under `releases/`, the first green deploy has no predecessor, so case 3 becomes the second
  deploy, not the first.

The rehearsal also needs the staging basic-auth secret (`STAGING_AUTH_USER`/`STAGING_AUTH_PASS`),
because `smoke` authenticates and an unauthenticated probe reads the 401 the challenge returns, not the
application's own status. The username is `staging`; the value is not in this repository and has not been
supplied, so it must come from the custodian, or be rotated as part of S1. Without it, every smoke line
after a deploy fails for the right reason and the wrong cause.

---

### 6.1 The adoption attempt on 3 December, and what it taught

Recorded because the failure is more instructive than the procedure above.

**What happened.** `adopt-current-layout.sh` chose `releases/20261122-001424-prev` rather than the
release that was serving, published the constant entry point and pointed `current` at it. Two things
were wrong at once:

1. **It selected a `-prev` snapshot.** Those directories are written by the legacy script *before*
   it publishes, they carry whatever directories happened to exist, and on a freshly-deployed host
   they are the newest entries — so a "newest complete directory" rule picks exactly the wrong one.
2. **It accepted an unservable release.** `20261122-001424` has `public/index.php` and
   `bin/console` but **no `vendor/autoload.php`**: the legacy script composed dependencies in the
   application directory, not in the release. Serving from it would have produced a fatal error on
   every request, hidden behind the basic-auth challenge that answers first.

**What was done.** The document root's `index.php` was restored from the copy adoption had kept
(`index.php.pre-adoption-20261203T204051Z`, 1539 bytes, byte-identical to the file that was live),
so the site serves exactly as before. The `current` symlink and the two links written inside the
`-prev` directory are still present and are **inert**: nothing references them, because the restored
entry point does not know about `current`. Removing them is a two-command cleanup, not a repair.

**What changed in the code.** `is_complete` now requires `vendor/autoload.php`; `-prev` directories
are skipped by name with a printed reason; every other candidate is printed as complete or skipped so
the choice is visible before it is made; and the refusal message says what to do instead — adopt by
deploying to the host. The rehearsal harness also resolved its scripts by assuming the repository
layout, and run from the host reported 22 failures for scripts it never found; it now looks for
`deploy.sh` beside itself or one level up, and refuses to run if it cannot find it.

**The lesson that generalises.** A script whose job is to change what serves must verify that its
target can serve *before* it points anything at it, and must be able to say why it chose what it
chose. Both are now in the script, and both were absent when it ran.

---

## 7. What the rehearsal does not cover

- **Schema.** A rollback restores code and prints `schema changes are not reversed`. Migrations are
  forward-only by design; the recovery for a bad migration is the pre-deployment encrypted backup,
  not a downgrade. The register records this as a deliberate choice, not as debt.
- **Production.** Nothing here authorises a production deployment. Production runs the same script
  with `--target=production`, after the seven rotations in
  `credential-production-checklist.md` and the documented release authorisation §3.3 requires.
- **The older host script.** It is replaced by this one; its `-prev` snapshots remain on disk and are
  not used by the new script. Removing them is a separate, reversible cleanup.
