# The single-instance contract

**Status:** current for the release of 5 December 2026. Recorded as MD-05 in the production-readiness
review, which asked for one document answering three questions the operator had been answering from
memory: which commands expect a scheduler, what happens if two of them run at once, and which parts of this
application assume there is exactly one host.

The short answers, before the detail:

1. **Six commands expect a scheduler.** Three have a documented cadence; the other three are recommendations
   marked as such below.
2. **Running two at once is safe for every one of them**, because each either reads only, or claims its work
   in the database before doing it. The protection is in the SQL, not in the schedule.
3. **One host is assumed, for four specific reasons** — sessions, uploads, logs and the document root. None
   of them is the database.

---

## 1. What "single instance" means here

One application host, one scheduler, one release serving from `current`. Not a cluster, not a pool of
workers, not two domains pointing at the same code.

That is worth stating because it is a **decision**, not an oversight: the deploy is built around one
`public_html` and one `current` symlink (`deploy.sh`), and the shared `var/` directory is linked into each
release rather than replicated. Making the application run on two hosts is a project, not a setting.

What follows from it: a second worker on the **same** host is harmless for anything that writes to the
database. A second **host** is not, for the four reasons in §4.

---

## 2. Commands that expect a scheduler

| Command | Cadence | What it does | What a missed run costs |
|---|---|---|---|
| `outbox:dispatch --limit=50` | **every 5 min** (documented, `notification-dispatch-schedule.md` §3) | claims queued notifications and hands them to the configured transport | messages age. The retry ladder is 1, 5, 15 and 60 minutes, so a stopped scheduler freezes every message mid-ladder |
| `notify:dispatch-check --interval=5` | **every 5 min** (documented, same §3) | records and checks that the dispatcher ran | nothing sends, and **nothing notices**. This is the only command that tells you the scheduler died |
| `notify:preflight` | **on deploy, and daily** (documented, same §3) | refuses when the configured driver cannot deliver | a broken driver stays invisible until a message reaches the dead state |
| `diag --quiet` | **daily** (recommendation) | runs the operational checks; exits 1 when any fails | failures wait for someone to open a terminal. The quiet form exists so that cron's own mail — which fires on any output — means something |
| `db:backup --prune=14 --require-encryption` | **nightly** (recommendation) | the only process that produces restorable archives | the newest archive gets older, and nothing says so until a restore is needed |
| `retention:purge --yes --limit=500` | **only when `RETENTION_SCHEDULE_ACTIVE=true`** (recommendation) | redacts records past their period, in batches | data is kept longer than the privacy notice says. That is a legal exposure, not a disk-space one |
| `accounts:requests --expire` | **daily** (recommendation) | closes referring-account requests nobody answered in 60 days | unanswered requests stay open, and the queue stops being a queue |
| `logs:prune [--days=30]` | **weekly** (recommendation) | deletes log files older than `--days`, default 30, never today's | the log directory grows until the account's disk quota stops the site |

The three marked *documented* are decided in this repository; the rest are this document's recommendation
and should be treated as one until a decision record says otherwise.

**Where the schedule lives on the production host.** DirectAdmin writes to the same per-account crontab
that `crontab -e` edits, so a schedule installed through the panel's *Cron Jobs* page is not visible from
`crontab -e` on every host — check both, or check neither and use §5's verification, which asks the
application rather than the operating system.

---

## 3. What happens if two run at once

Every command in §2 is safe to overlap. That is not a hopeful statement; each one has a mechanism, and the
mechanism is in this table:

| Command | Why two runs cannot do the work twice |
|---|---|
| `outbox:dispatch` | the batch is claimed inside one transaction with `SELECT … WHERE status IN ('pending','failed') … LIMIT :limit FOR UPDATE SKIP LOCKED`, and the claimed ids are marked `sending` before the transport is called (`PdoOutboxRepository`, the claim query). A second worker's own claim skips the locked rows, so the two batches are disjoint. A worker killed mid-send leaves rows in `sending`, which the next run requeues once they are older than the stale window — that is what makes a dead worker recoverable rather than a stuck queue |
| `retention:purge` | ids are read `FOR UPDATE` and deleted by that exact list, not by a re-evaluated `WHERE`. A second run waits for the first to commit and then matches nothing, because the rows it would have found now carry `redacted_at` |
| `db:backup` | the name is `booking-<UTC to the second>`, and an existing name — or an existing `.part` — pushes it to a `-1` suffix, `-2`, and so on. The dump is written under a `.part` name and moved into place only when complete, so two backups started in the same second produce two archives, not one truncated file |
| `notify:dispatch-check`, `notify:preflight`, `diag`, `accounts:requests` (read form), `logs:review` | read only |
| `accounts:requests --expire`, `logs:prune` | delete by criteria that the second run re-evaluates to nothing |

**The one thing two dispatchers do cost you:** the batch claim holds its row locks for the duration of the
provider call, which is why the dispatcher must never run from a web request. A second worker does not
duplicate sends — it simply works on a different batch, and a slow gateway delays both. Throughput, not
correctness.

**What the schedule cannot protect you from.** If two *schedulers* are installed and the transport is slow,
the second one's `notify:dispatch-check --interval=5` may report a healthy interval while sends are queued.
That is a capacity question; §5 is how you notice it.

---

## 4. What genuinely assumes one host

Four things, and the first is the one patients notice:

| Assumption | Evidence | What breaks with a second host |
|---|---|---|
| **Sessions are local files** | `Session` calls `session_start()` with no save path, so PHP uses its default file storage on that machine | a signed-in clinician is signed out whenever the load balancer sends them to the other host. Fixing it means a shared session handler, which does not exist yet |
| **Uploads are local** | `DOCUMENT_STORAGE_PATH=var/private-uploads`, resolved under the application root | a document uploaded on one host is missing on the other. The deploy links `var/` into each release to keep it shared **within** a host, which is not sharing between hosts |
| **Logs are local** | `var/logs`, written by the application and by `deploy.sh` | `diag`, `logs:review` and the deploy log each see half the story |
| **One document root, one `current`** | `deploy.sh` publishes into one `public_html` and switches one symlink; the entry point is constant across releases | there is one symlink per directory. Two hosts would need a deploy per host and a way to keep them in step |

The database is **not** in this list. Everything in §3 works because the database is the single arbiter, and
two hosts sharing one database would inherit that safety for scheduling — and none of it for the four rows
above.

---

## 5. How to prove only one scheduler is installed

Three commands, in this order:

```bash
crontab -l                       # what the operating system thinks is scheduled
php bin/console notify:dispatch-check --interval=5   # did the dispatcher actually run, and when
php bin/console diag --quiet     # does anything else disagree
```

- `crontab -l` printing **two** `outbox:dispatch` lines is the duplicate. Remove one.
- `notify:dispatch-check` exiting non-zero with `STALE` means the entry exists and is not firing — the
  schedule is installed and wrong, which is the more common failure.
- `diag --quiet` prints nothing when everything passes. **Silence is the health signal**, and its exit code
  is what cron acts on.

Also check the panel's **Cron Jobs** page: on DirectAdmin it edits the same crontab, but an entry added
there is easier to forget than one you typed yourself.

---

## 6. If you think two ran

- **Duplicate notifications:** `outbox:list` and the recipient's mailbox. The claim prevents the same row
  being sent twice, so a duplicate in a mailbox means two *rows* were enqueued — a caller ran twice, not a
  scheduler. Look at the booking that produced them.
- **A retention purge that ran twice:** nothing to do. It deletes by id list and the second run finds
  nothing.
- **Two backups in one minute:** `db:backups` lists them; both are complete archives, one named with a
  `-1` suffix. Verify either with `db:restore-drill --file=<name>`.
- **Two hosts served at once, even briefly:** check nothing else touched the same records, then decide
  whether the session and upload gaps bit anybody. This is the case to escalate, because §4 is not a
  scheduling problem and no command fixes it.

---

## 7. What this document does not cover

- **Disaster recovery of the scheduler itself.** If the host is replaced, the crontab is not in this
  repository and has to be reinstalled by hand. `diag` and `notify:dispatch-check` are how you find out you
  forgot.
- **Running the dispatcher in the web request path.** It is refused by design (`outbox:dispatch` holds row
  locks for the provider call). Do not add a route that calls it.
- **A second host.** That is a project: shared sessions, shared `var/`, and a deployment story for two
  document roots. Nothing in this repository does any of it today.
