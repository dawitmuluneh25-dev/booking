# Deployment rehearsal — R-06

**Item:** R-06 in `02-stabilization-action-plan.md`, finding H-05. **Scope:** staging. Production
deployment is out of scope for this document and for this work.
**Release DoD rows it closes:** #8 (a broken artifact aborts safely) and #9 (rollback restores service).

**Status, 4 December 2026: #8 is evidenced for the artifact path and the gate path; #9 is not evidenced.**
Cases 1 and 4 ran against staging with captured results (§6). Cases 2 and 3 did not run, because staging
fails five of the seven gates for reasons that are facts about a service rather than about this script, and
the rehearsal stops there by design. The three findings the attempt produced — a gate fatal on a schema
behind the code, a database ten migrations behind with nothing saying so, and a retention flag absent from
a live `.env` — are in §6.2 and are worth more than the cases that did not run.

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

**Run it from the domain directory it is meant to deploy to, and let it find its own paths.** It
derives `APP_DIR` from the directory containing the script, reads `APP_URL` from that directory's
`.env`, and refuses if the two name different hosts. Until 4 December it defaulted `APP_DIR` and `URL`
to the staging paths, and a copy placed on the production domain deployed — and smoked, and assessed
gates — for staging while the operator stood in production. It printed `not met for staging` to
someone expecting a production answer, and the only reason nothing was published to the wrong domain
was that the gates stopped it. If you do override `APP_DIR`, you are on your own: the script believes
you.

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

Builds a throwaway host in `mktemp -d`, stubs `php`, `composer` and `curl`, and runs cases 0–11: the
five rehearsal cases, a smoke failure, the two directory layouts that must both be found (a host copy
beside `.env`, and the repository's `deploy/` depth) with their refusal when neither holds one, the
first-deploy bootstrap (§6.3), the document-root rules (case 8), a published URL that 404s (case 9),
the artifact's provenance stamp (case 10), and a redirect whose **destination** is broken (case 11). It
asserts exit codes **and** state: `current` unchanged after each refusal, moved after a success,
restored after a rollback, and the refusals that must happen before extraction.

Case 11 exists because case 9 was not enough, and the difference is the whole lesson of 10 December.
Case 9 makes `/procedures` itself answer 404; case 11 leaves the redirect working and breaks
`/services/fnac` behind it, which is the state the live site was actually in. The stub takes the path
from the last argument — the URL — rather than from a substring of the command line, so a probe for
`/request` cannot be satisfied by `/request-account`; that is what lets a destination be broken
independently of its redirect.

This is regression cover for the ordering, not a substitute for the host rehearsal. It cannot tell you
that the site came back; it tells you that a change which published before migrating, or moved
`current` before smoke, would have failed here. It runs in CI (`.github/workflows/ci.yml`), so that
change is a red build rather than a discovery.

---

## 6. State on 4 December 2026

The rehearsal ran. Two of the five cases are evidenced, three are not, and the reason is not the one this
document predicted a day earlier.

| Case | State | What happened |
|---|---|---|
| 0 adoption | **not run** — see §6.1 | adoption was attempted and reverted on 3 December; the layout is now adopted by `deploy.sh` itself, which makes this case historical rather than outstanding |
| 1 corrupt artifact | **EVIDENCED** | stopped at `1/9 verify artifact` with `checksum mismatch`, extracted nothing, `current` stayed absent, site stayed 200, `public_html/index.php` byte-identical (`260d5e7…`) |
| 2 migration fails | **NOT evidenced** | never reached `migrate`: the run stopped one step earlier, at the gates |
| 3 good release + rollback | **NOT evidenced** | same stop, and staging has no servable release to roll back from |
| 4 unmet gates | **EVIDENCED** | twice, and the first time was a defect rather than a gate: see §6.2 |

**Case 4 is evidenced in the form that matters.** On the first run the gate step did not report a gate — it
threw `PDOException … Table 'operational_appointments' doesn't exist` with a stack trace through the deploy
log, because staging's schema was ten migrations behind the code and the deploy asks for the gates *before*
it migrates. That is a deploy which does not abort safely; it aborts opaquely. Fixed in `88e4a80`, and the
re-run is the evidence: the same stop, at `6/9`, with

```
[OPEN   ] Operational coverage                 Operations
          Cannot be assessed: this database has no `operational_appointments` table …
FAILED: release:gates is not met for staging (§3.3: no single gate authorises a release)
```

exit 1, nothing extracted beyond the release directory, `current` untouched, service intact.

**Why cases 2 and 3 are still not evidenced.** The signed credential acceptance unblocked the credential
row and nothing else. Staging then reported **2 of 7 met**: policy pages were never published, retention has
no activation flag in that `.env` at all, the five escalation routes did not exist, no appointment names a
holder or deputy, and no restore drill had ever been recorded. Those are facts about a service, and three of
the five can only be produced through the application by the roles that own them. Fabricating them so a
rehearsal can proceed would demonstrate that fabrication works, which is not the claim R-06 is for.

What was done instead, all of it real: the restore drill was run and recorded (`54 tables, 100 rows`,
`backup verified`, scratch database dropped), which closed the backup gate honestly; `escalation:seed-register`
created the five categories empty and inactive (that command existed at the time and was removed on 11
December — a category is now created by `escalation:record`, with its contact, because the pair as
written described two different behaviours); `content:sync` imported the three policies as drafts carrying
their genuine approval metadata. Staging now reports **3 of 7 met** — intussusception, backup, credentials.

**So the honest position is: DoD #8 is evidenced for the artifact path and for the gate path, and not for
the migration path; DoD #9 is not evidenced at all.** Recording that is cheaper than the alternative, which
is a table that reads as if all five cases ran.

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

### 6.2 What the rehearsal found that was not the deploy script

Three findings, none of them about the artifact under test. They are the reason the rehearsal is worth its
cost even where it did not reach the case it was written for.

**1. The gates fatal on a database behind the code (`88e4a80`).** The deploy asks for the gates before it
migrates — deliberately, so an unapproved release never moves a schema — and the gate facts came from tables
that migrations create. On any environment behind HEAD the first deploy therefore asked a question the
environment could not answer, and answered with a `PDOException` and a stack trace instead of a refusal. A
missing table is now collected as a schema gap and reported as `open` with the table named. Deliberately not
as a count of zero: "0 of 5 appointments have a holder and a deputy" sends the reader to the staffing
question when the truth is that no row was ever read.

**2. Staging was ten migrations behind (0044 of 0054) and nothing said so.** The last successful deploy
there was 22 November; `deploy.sh` refuses before migrating, so the gap could never close itself. The
bootstrap is: extract the release, then run `releases/<id>/bin/console migrate`. It is now recorded here
because the alternative the machine offers is silence. Note that this also means the staging site has been
serving code and schema that disagree for two weeks — with no error, because the pages it serves do not
touch the missing tables.

**3. `RETENTION_SCHEDULE_ACTIVE` is absent from staging's `.env`.** Not false — missing, along with any
other key added after that file was written on 22 November. `Config::retentionScheduleActive()` therefore
returns false and retention has never been switchable on that host. This is TD-CFG-01's family: the flag
that decides whether patient data is purged is documented in `.env.example`, read by the code, invisible to
`config:check`, and absent from a live environment. Production's `.env` deserves the same question before
go-live, and it is not a question `release:gates` can answer.

---

### 6.3 The first deploy to an environment with no schema — `--bootstrap`

`deploy.sh` asks for the release gates at stage 6 and migrates at stage 7, deliberately: an
unauthorised release must never move a schema. That order has one case it cannot serve, and the
4 December assessment of the tree found it blocking the production cutover by construction. Four of
the seven gates read tables the migrations create, so a host that has never migrated answers `open` —
correctly, and naming the missing table since `88e4a80` — the deploy refuses, and the only way to
make those tables exist is the migration the refusal prevents.

The workaround that suggests itself, extract by hand and run `migrate`, is the one that produced the
drift in §6.2: staging served code and schema that disagreed by ten migrations for two weeks because
nothing recorded that the schema had moved.

`--bootstrap` is that step, performed and recorded by the script:

```bash
deploy.sh --bootstrap <release-id> <artifact.zip> <sha256>
```

It runs stages 1–4 unchanged (verify the checksum, extract, compose, link `.env` and `var`), skips the
pre-deployment backup **only** when nothing is serving — there is no schema to protect, and a backup
of a database that does not exist would stop the one run that creates it — then runs `config:check`,
migrates, verifies `migrate:status`, reports the gates against the tables it has just created, and
stops.

| It deliberately does not | Why |
|---|---|
| Ask the gates *before* migrating | That is the deadlock. They are reported after, when the answer describes something |
| Publish anything | No asset copy, no entry point, no `current` move — the document root is byte-identical afterwards |
| Close or credit a gate | The next deploy is an ordinary one and is refused while any gate is unmet; the harness asserts exactly that |
| Run on a host that already serves | Bringing a serving host's schema forward is §6.2's repair, not a bootstrap, and the script refuses by name |

Procedure for a new environment:

1. Create `.env` (D-13 values), the database and the runtime user. `--bootstrap` refuses without
   `.env`, and refuses an `APP_URL` that does not name the directory the script is standing in.
2. `deploy.sh --bootstrap <id> <artifact.zip> <sha256>`.
3. Take an encrypted backup now that a schema exists:
   `releases/<id>/bin/console db:backup --require-encryption`.
4. Complete the attestations the gate report names — policy content, retention flag, escalation
   routes, the five appointments, and a recorded restore drill — in that environment. Nothing carries
   across from a development database. Four of them are closed from administration screens that do not
   exist yet, so each has a console twin (`content:publish`, `escalation:record`/`escalation:verify`,
   `appointments:assign`) that calls the same use-case; see `release-gates.md` §5, "Closing a gate".
5. Publish with the ordinary `deploy.sh <id> <artifact.zip> <sha256>`. It re-verifies, re-composes,
   backs up, asks the gates, migrates (a no-op when nothing changed), and is the only path that moves
   `current`. The backup uses the **release's own console**, because nothing is serving yet — refusing
   there would make the first publish impossible on a host that had just been prepared for it, which
   is the same deadlock one stage later.

**Evidence:** case 7 in `deploy/tests/rehearsal-selftest.sh`. It asserts that a bootstrap extracts a
release without moving `current`, leaves the document root byte-identical, writes a `bootstrap=` line
to `deployments.log`, refuses a host that already serves, and — the property that matters — that the
deploy immediately after it is still refused by an unmet gate.

### 6.4 The four defects the first production release found

The rehearsal above proves the script refuses where it says it refuses. It did not, and could not, prove
that the artifact contained everything the host needs — and on 10 December, publishing to
`booking.hakimerad.com` showed three ways it did not. They are recorded here because the harness cases that
now cover them exist for these specific failures, not for completeness.

| Defect | What happened | Now |
|---|---|---|
| **TD-BLD-02** — an artifact could not be traced to a commit | The deployed zip had been assembled by hand on the host from an older artifact plus one file fetched from GitHub. Nothing in the pipeline said so; the fact lived in a conversation | `deploy.ps1` writes a `RELEASE` file (release id, environment, commit, dirty count, build time) into the artifact and refuses a dirty working tree without `-AllowDirty`. `deploy.sh` stage 1 prints it before extracting, and says *"cannot be traced to a commit"* when it is absent. Case 10 |
| **TD-BLD-03** — the redirect map could never ship | `deploy/` was excluded from the artifact and stage 8 preserved whatever `.htaccess` the host had, so the production map was a manual copy. Five indexed URLs returned 404 after a deploy that printed `RELEASE … OK` | `deploy/` ships three files (`htaccess.production`, `htaccess.staging`, `entrypoint.php`); stage 8 installs the one for the target when it differs, keeps the previous file in `var/backups/`, refuses one whose `AuthUserFile` is absent, and honours `SKIP_HTACCESS=1`. Case 8 |
| **TD-DEP-02** — the smoke checked the wrong URLs | Stage 9 probed `/`, `/healthz`, `/login`, `/admin` — the four paths its author chose — and none of the ten the public was given | Stage 9 probes the published set: three served pages (200) and the seven legacy paths (301). A 404 on any of them fails the release. Case 9 |
| **TD-DEP-03** — and then it stopped at the 301 | The fix above asserted the redirect and never fetched its destination, so the release went on reporting OK while `/procedures/biopsy-fnac` and `/procedures/abscess-drainage` redirected correctly into a 404. Third instance in one day of checking the surface instead of the outcome | Each row carries its destination, the hop is fetched with the same credentials, and a dead target fails with *"the redirect is correct and its destination is not: a cached 301 into a 404"*. `/sitemap.xml` and `/robots.txt` joined the set at the same time. Case 11 |

**The fourth defect is the one that generalises:** three of these four were a check that passed
something it had not looked at, and the fix each time was to assert where the answer ends rather than
that a step was taken. A redirect is not a page, an `.htaccess` in the repository is not a rule on the
host, and a `RELEASE` stamp in a build log is not provenance inside the artifact.

One rule follows from TD-BLD-02 and is worth stating separately, because it is the trap rather than the
defect: **`releases/<id>/` is derived state.** Stage 2 re-extracts the artifact over it on every deploy, so a
file edited there survives until the next run and then silently reverts. Operational records belong in the
repository and reach the host inside the artifact — which is why the credential register is committed rather
than typed into the release directory.

## 7. What the rehearsal does not cover

- **Schema.** A rollback restores code and prints `schema changes are not reversed`. Migrations are
  forward-only by design; the recovery for a bad migration is the pre-deployment encrypted backup,
  not a downgrade. The register records this as a deliberate choice, not as debt.
- **The bootstrap against a real host.** Case 7 proves the control flow and the refusals; the first
  real bootstrap is the production cutover itself, and it should be run with the same care as a
  deploy because it creates the schema the release will serve from.
- **Production.** Nothing here authorises a production deployment. Production runs the same script
  with `--target=production`, after the seven rotations in
  `credential-production-checklist.md` and the documented release authorisation §3.3 requires.
- **The older host script.** It is replaced by this one; its `-prev` snapshots remain on disk and are
  not used by the new script. Removing them is a separate, reversible cleanup.
