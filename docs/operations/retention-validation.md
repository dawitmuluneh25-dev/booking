# Retention schedule — Legal validation and activation record

**Decision:** HR-ENG-DEC-R1-003 **D-02** (22 November 2026).
**Schedule:** `App\Domain\RetentionSchedule`, adopted 24 November 2026, amended 26 November 2026.
**Validation:** given **25 November 2026** by **Gemechisa Dalu** (Legal / Data Protection); **re-confirmed
26 November 2026** against the amended table.
**Record:** `database/operations/retention-validation.php` — `release:gates` reads this file, not this page.
**Activation:** `RETENTION_SCHEDULE_ACTIVE=true` in the production environment.
**Gate:** `[MET]` since the 26 November re-confirmation.

---

## 1. What was validated

D-02 made activation conditional on Legal/Data Protection validating four things before production.
The validation covers the schedule as implemented, class by class:

| Record class | Period | Applies to |
|---|---|---|
| `clinical_and_procedure` | 5 years (1,825 days) | Procedure records, clinical notes, milestones |
| `referral_and_intake` | 7 years | Referrals, assessments, decisions, consent |
| `uploaded_clinical_documents` | 5 years (1,825 days) | Documents attached to a referral |
| `appointment_and_administrative` | 7 years | Appointments, resources, scheduling history |
| `notification_and_outbox` | 12 months (365 days) | Notification records and the outbox |
| `dispatch_runs` | 5 years (1,825 days) | Delivery schedule history — added 26 November 2026 |
| `security_and_audit` | 7 years (2,557 days) | Audit trail, sign-in records, security events |

Backups: **35 days maximum**, which is a ceiling rather than a target — see §6.

The validation covers the periods, the lawful basis for holding each class, the preservation
exceptions D-02 names, and the applicable Ethiopian requirements. It is recorded here as a statement
of what was validated and by whom; it is not a legal opinion authored by engineering.

## 2. What activation does

With the flag off (the state until today), `retention:purge` applies **one** seven-year window to every
record. That is safe and wrong: it keeps notification rows for seven years and offers no way to reduce
the period for a class that does not need it.

With the flag on, `retention:purge` applies the class-specific periods above. The change is not
retroactive in the sense of deleting anything a decision protects: every period is shorter only where
the class is lower-risk, and every purge writes an audit row naming the class, the count and the
cut-off.

## 2a. The defect that blocked activation, and its resolution (25 November 2026)

**Status: resolved.** The flag is now on, and this section is kept because the defect is the reason the
wiring exists — deleting it would hide how easily a schedule can look adopted and do nothing.

The validation above was given. The activation was **attempted and reverted on the same day**, because
setting the flag would have changed nothing and claimed something.

`retentionService()` builds one `RetentionPolicy` from `RETENTION_DAYS` and passes it to
`RetentionService`. The per-class schedule is **never consulted by the purge path**:
`RetentionSchedule::daysFor()` is called only by `retentionScheduleReport()`, and that function is not
called by any command. So:

- flipping `RETENTION_SCHEDULE_ACTIVE=true` changes no retention behaviour at all;
- the only class whose period differs from the seven-year default — `notification_and_outbox`, 365
  days — has no purge implementation anywhere in the codebase;
- `retention:plan` prints the single window, so an operator reading it cannot tell the schedule exists.

Activating in that state would have produced a green-looking flag, a gate reading `partial`, and no
change to what the system retains. That is the exact failure mode this project has spent a month
removing, so the flag was removed from `.env` and the work is recorded as a **blocking defect**:

> **DEFECT (D-02 activation), now fixed:** the per-class schedule was data and documentation, not
> behaviour. Activation required a purge path that honours `RetentionSchedule` per class, starting with
> `notification_and_outbox` (365 days), a dry-run that reports per class, and run records naming the
> class.

### What changed to fix it

| Piece | Before | Now |
|---|---|---|
| Booking sweep period | `RETENTION_DAYS` | `daysFor('appointment_and_administrative')` when active, `RETENTION_DAYS` otherwise |
| Referral sweep period | `RETENTION_DAYS` | `daysFor('referral_and_intake')` when active |
| Notification sweep | **did not exist** | `NotificationRetentionService` — retires outbox rows at `daysFor('notification_and_outbox')` = 365 days |
| Outbox redaction | recipient overwritten only when its booking was redacted | recipient, payload and `last_error` overwritten; `redacted_at` stamped; `dedupe_key`, template, channel, status and provider id kept |
| Run record | bookings, referrals, documents | plus `notifications_redacted` (migration 0047) |
| `retention:plan` | single window | per class, plus the schedule table — `retentionScheduleReport()` is now reachable |
| `retention:purge` | two sweeps | three, when the schedule is active |

**What survives in a retired outbox row, and why:** the row itself (it is the delivery record), the
unique `dedupe_key` (it is what stops a retried dispatch sending a second message), and the template,
channel, status, timestamps and provider message id (the accounting `outbox:receipt` reconciles against).
What does not survive is the phone number, the payload naming procedure and case, and the provider error
that sometimes echoes the recipient.

**Verified:** `tests/Feature/NotificationRetentionTest.php` asserts both halves against the real schema —
an old row loses its recipient and payload while keeping its accounting, a fresh row is untouched, a
second sweep counts zero, and the run lands in `retention_runs.notifications_redacted`.

Residual risk, stated rather than hidden: `security_and_audit` had a seven-year period and **no sweep**.
The audit trail is append-only by design, and a retention rule that deletes audit rows is a decision nobody
had taken — the decision was taken on 26 November 2026 (§5d) and the sweep landed the same day. The residual
risk did not disappear with it: the sweep runs with no legal hold, so an audit record under investigation is
removed at 2,557 days and only the run count survives.

## 3. How to activate in production

```bash
# In the production .env — never in the repository
RETENTION_SCHEDULE_ACTIVE=true
```

Then, before the first purge runs:

```bash
php bin/console retention:plan          # prints what would be redacted, per class, without writing
php bin/console retention:purge         # refuses without --yes; still dry-runs first
```

The flag is deliberately absent from `.env.example`'s defaults as a `true` value: an activation that
happens because somebody copied an example file is not an activation anybody decided.

## 4. Evidence this happened

| Evidence | Where |
|---|---|
| The validation itself | this file, §1 and the signature block below |
| The schedule in code | `src/Domain/RetentionSchedule.php`, classes and periods |
| The gate reading it | `php bin/console release:gates` — retention row moves from `open` to `partial` while the flag is on |
| The purge behaves per class | `tests/Unit/RetentionScheduleTest.php`, `tests/Feature/RetentionPurgeTest.php` |

Note the gate's honest word for this state: **`partial`**, not `met`. A flag being on is an assertion
that Legal validated the schedule; no local check can verify that assertion, and the gate does not
pretend otherwise.

## 5. What this does not cover

- **Statistical or aggregated retention** beyond the six classes above.
- **Legal hold**: a record under hold is not purged regardless of class. That mechanism is separate and
  must be exercised before the first production purge.
- **The 35-day backup ceiling** cannot be met while the hourly cadence and the 14-copy floor are both
  enforced — see the schedule's own note. Encryption and restore testing are D-08/D-09's subject; the
  arithmetic is recorded there.

## 5a. Coverage — which classes have a purge path (26 November 2026)

A period in the schedule and code that applies it are different things, and `retention:plan` could not show
the difference: a class with a declared period and no code read exactly like a class being emptied on
schedule. It now prints a coverage line per class and names every one whose period nothing applies.

Listed by the schedule's own class names. The first draft used table names (`bookings`, `referrals`)
and produced a report that was wrong in both directions; running `retention:plan` against the real
database is what caught it.

| Class | Period | Enforced | Position |
|---|---|---|---|
| `appointment_and_administrative` | 2557 days | yes | `PdoRetentionRepository` redacts `bookings` |
| `referral_and_intake` | 2557 days | yes | redacts `referrals` and deletes their tracking tokens |
| `notification_and_outbox` | 365 days | yes | redaction, active only under the schedule |
| `uploaded_clinical_documents` | 1825 days | **yes** | `PdoClinicalDocumentRetentionRepository` sweeps documents on their own 1,825-day clock, independently of the parent referral — see §5c |
| `clinical_and_procedure` | 1825 days | **yes** | `PdoProcedureConsentRetentionRepository` redacts `procedure_consents` — added 27 November 2026, see §9 |
| `security_and_audit` | 2557 days | **yes** | `PdoSecurityAuditRetentionRepository` deletes from `audit_events` and `login_attempts` — added 26 November 2026, see §5d |
| `dispatch_runs` | 1825 days | **yes** | `PdoDispatchRunRetentionRepository` deletes the row — added 26 November 2026, the first class whose act is removal rather than redaction |

Each gap above is recorded rather than fixed, and the reason is the same for all of them: a period is a legal decision,
not an engineering one, and the mistake to avoid is an engineer choosing a number and calling it retention.

- **`security_and_audit`** — **closed on 26 November 2026**, on the same day the amendment gave it 2,557
  days. It was the more serious of the two gaps: an audit trail declared to expire and never expiring is a
  record kept beyond its stated basis. What made it a decision rather than a task was legal hold — deleting
  the evidence of who changed what is something a clinical system should do deliberately. The decision was
  taken: sweep on the adopted period, with no hold mechanism, relying on the run record to say what was
  removed. §5d states what that costs.
- **`dispatch_runs`** — **closed on 26 November 2026.** The period arrived with the amendment and the sweep
  followed the same day. It was the smaller of the two gaps in consequence: a delivery schedule and counts,
  no patient detail, about 105,000 rows a year at one row per five minutes. It was also the only one that
  needed no new legal decision, which is why it went first.

**What is needed to close the rest:** a period approved by the same role that approved §6, and a purge path
that respects legal hold. Until then they appear in `retention:plan` under "Not covered", which is the point:
the report is the record, not the absence of a report.

That leaves **one** class: `clinical_and_procedure`. `procedures` is a catalogue — a code, a label, a clinical
code, a category and a duration, with no patient in it — and `procedure_milestones` belongs to appointments,
which are kept two years longer. So the class has a period, a name, and nothing yet that is unambiguously its
own to delete. Closing it needs a decision about what "a procedure record" is in this schema, not another
sweep written against a table that happens to be nearby.

**Closed on 27 November 2026** — §9 records the decision, the table it resolved to, and what the sweep does
not remove. The paragraph above is kept as written because it is the reasoning the decision was made on, not
a description of the code today.

### 5b. Why `dispatch_runs` deletes where the others redact

Every other class overwrites the identifying fields and keeps the row. `dispatch_runs` removes the row, and
that difference is deliberate rather than an oversight.

A run row holds a start and finish time, four counters and a hostname. It holds no recipient, no case
reference, no free text, and nothing unique. There is nothing in it to pseudonymise — a "redacted" run row
would be a row that still says exactly what it said before, wearing a stamp that implies something was
removed. Removal is the honest act, and `removed` is the honest verb in the run record.

What is lost is the aggregate count of one dispatch invocation. What is not lost is the per-message record,
which lives in `notification_outbox` with its provider message id and its status — that is what
`outbox:receipt` reconciles against, and it is what the ledger's accounting value actually rests on. The
ledger's own remaining purpose is liveness, and `notify:dispatch-check` reads the newest row, which a
1,825-day window never reaches.

The boundary is `started_at < cutoff`, not `<=`. A row written exactly on the cutoff is the oldest thing still
inside the period, and an off-by-one there would remove a day of ledger at the edge of every run.

### 5c. The `uploaded_clinical_documents` gap was described wrongly

The row above used to say the class was *"partly applied: referral documents are redacted with their referral,
uploads outside a referral are not"*. **There is no such thing as an upload outside a referral.**
`referral_documents.referral_id` is `NOT NULL` with a foreign key to `referrals`, and it has been since
migration 0009. Every document this system stores belongs to a referral. The phrase described a category that
cannot exist.

The class is nevertheless `partial`, and for a different reason:

| | Period | What actually happens |
|---|---|---|
| `referral_and_intake` | 2,557 days | swept on its own cutoff |
| `uploaded_clinical_documents` | 1,825 days | swept **only inside** `ReferralRetentionService::redactOne()`, when its parent referral is swept |

So a document attached to a referral that is still inside its seven-year window is retained past its own
five-year period — indefinitely, if the referral is retained to term. The document class's shorter period is
never applied on its own. That is the gap: **not a missing table, a missing trigger.**

Consequences worth stating before it is closed:

- The sweep has to remove the bytes as well as the row's identity, and it must do so in the same order the
  referral sweep uses — file first, then the row — or a failed delete leaves a redacted record whose file is
  still in private storage with nothing left to find it by.
- Closing it makes a document class redaction happen while its parent referral is still live. That is correct
  under the schedule, and it is the first time this system deletes a clinical attachment without deleting the
  record it was attached to. It should be an explicit act, not a side effect of the 1,825-day figure.
- `document_access_events` (migration 0016) references documents and is not in the schedule at all. A sweep
  that removes a document while its access log stays is a smaller version of the same problem.

**Closed on 26 November 2026.** `ClinicalDocumentRetentionService` now applies the class directly:
`redacted_at IS NULL AND created_at < cutoff`, bytes deleted first, then the row redacted and marked
deleted, in batches, recording against `retention_runs.uploaded_documents_redacted`.

The ordering is the part that can lose data, so it has a test rather than a comment: **bytes first, then
the row.** A file delete that fails leaves the row untouched and the sweep throws. The reverse order
produces a redacted row whose file is still in private storage with nothing left to enumerate it by — the
row no longer names the document, so nobody can discover what is still there.

The parent referral is never touched by this sweep, and `ClinicalDocumentRetentionTest` asserts that
against a real foreign key. That constraint is what makes the class distinct: a document reaches this
sweep only because it is older than 1,825 days while its referral is younger than 2,557 — so the referral
is still protected, and redacting it here would destroy a record the schedule says to keep.

**Left open, and stated rather than fixed:** `document_access_events` still has no class in the schedule.
A document removed on its own period now leaves an access log behind, which is the same problem one table
down. It needs a period decision before it needs code.

### 5d. `security_and_audit` — swept on the adopted period, with no hold mechanism

Closed on 26 November 2026, the same day §7 gave the class 2,557 days. The decision was taken as stated:
**sweep on the adopted period, no legal hold, and let the run record say what was removed.** That is the
decision this section documents, including its cost.

**What the class is.** Two tables, not three:

| Table | Time column | Why it is here |
|---|---|---|
| `audit_events` | `occurred_at` | who changed what, when — the trail the class exists for |
| `login_attempts` | `created_at` | written on every sign-in, read for throttling; nothing purged it before |

`account_request_attempts` was in the first draft and was removed: the rate-limit hygiene path at the end of
`retention:purge` already empties it after one day, so a 2,557-day member would have been a table that is
always empty. `procedures` was also removed — it is a catalogue (code, label, clinical code, category,
duration) with no patient in it, and its `procedure_milestones` belong to appointments, which are kept two
years longer. Neither belongs to this class on the evidence.

**What the sweep does.** `PdoSecurityAuditRetentionRepository` reads the eligible ids `FOR UPDATE` ordered by
the time column, then deletes by primary key — the same shape as the dispatch-ledger sweep and for the same
reason: `DELETE ... WHERE occurred_at < x LIMIT n` makes "oldest first" a claim about the optimiser rather
than a property of the statement. Batched, reporting `remaining`, so a backlog is emptied over several runs
instead of inside one transaction that holds a lock past the request budget.

The boundary is `occurred_at < cutoff`, not `<=`. A row written exactly on the cutoff is the oldest thing
still inside the period.

**The cost, stated rather than hidden.** With no hold mechanism, an audit record that is the subject of a
complaint, an investigation or litigation is deleted when its period expires, like any other. There is no
flag to protect it and no admin screen to mark one. What survives is the run record: `retention_runs` gains
`audit_events_removed` and `login_attempts_removed` (migration 0053), so a later question about a deletion
can be answered as "the sweep removed N rows on this date at this cutoff" rather than "we cannot say". It
cannot answer *which* rows, because the rows are gone — that is what deletion means, and choosing it is why
this was a decision rather than a task.

If a hold becomes a requirement, it belongs here as a table consulted by the eligibility predicate, not as a
pause of the whole sweep: a hold that stops the class would let every unrelated record drift past its period
while one investigation runs.

**What this does not cover.** `document_access_events` was given a class on 27 November 2026 (it joins this
one, §9), and `clinical_and_procedure` closed the same day. Neither gap is affected by this sweep.

**Superseded on 27 November 2026.** `document_access_events` now belongs to `security_and_audit` and
`clinical_and_procedure` has its own sweep — see §9. The two paragraphs above describe the state on
26 November 2026 and are kept for that reason.

## 6. Signature

| Role | Name | Date | Scope |
|---|---|---|---|
| Legal / Data Protection | **Gemechisa Dalu** | 2026-11-25 | Periods, lawful basis, preservation exceptions, applicable requirements |

Recorded by engineering from the approval given on 25 November 2026. If the schedule changes — a class
added, a period altered — this validation does not carry over, and activation must be re-approved.

## 7. Amendment of 26 November 2026 — three classes moved to five years, and audit moved back

Legal/Data Protection amended the schedule on 26 November 2026. This is the record of what changed and what
it does to the validation above. It records the second decision as well as the first, because the first one
was wrong in a way that is worth keeping visible.

| Class | 25 Nov | First amendment | **Final** |
|---|---|---|---|
| `clinical_and_procedure` | 2,557 days | 1,825 | **1,825 days (5 years)** |
| `uploaded_clinical_documents` | 2,557 days | 1,825 | **1,825 days** |
| `security_and_audit` | 2,557 days | 1,825 | **2,557 days (7 years) — reversed** |
| `dispatch_runs` | not in the schedule | 1,825 | **1,825 days** |
| `referral_and_intake` | 2,557 days | unchanged | unchanged |
| `appointment_and_administrative` | 2,557 days | unchanged | unchanged |
| `notification_and_outbox` | 365 days | unchanged | unchanged |

### 7a. The audit trail, and why it went back

The first amendment put `security_and_audit` at five years, which was **shorter than the records it
describes**: referrals and appointments keep seven. A referral deleted in year six would have left no audit
record of who authorised the deletion, or why.

Reversed the same day. The audit trail is now at least as long as every class it holds decisions about, and
`tests/Unit/RetentionScheduleTest.php` asserts that as an **invariant** — `audit >= max(classes)` — rather than
asserting the number seven. A future amendment that shortens audit or lengthens referrals fails that test and
names both figures.

The three genuinely shortened classes stay shortened: clinical and procedure records, uploaded clinical
documents. Neither of those is the evidence of anything else.

### 7b. What this does to the validation

**This validation does not carry over.** §6 states the rule: a class added or a period altered means the
validation is re-approved, not extended. Three classes and one new class have altered, so the schedule is
running on figures the 25 November signature does not cover.

`release:gates` reported retention activation as `PARTIAL` from the amendment until the re-confirmation later
the same day, because the repository can confirm the schedule runs and cannot confirm that a person validated
it. The re-confirmation in §8 is what closed it — not a flag, and not this paragraph. The gate was behaving
correctly, not failing.

Two classes left §5a's gap list on 26 November 2026. `dispatch_runs` moved from unscheduled to five years and
gained a sweep the same day; `uploaded_clinical_documents` gained the sweep that applies its own period
rather than inheriting its referral's.

That left **two**: `clinical_and_procedure` and `security_and_audit`, both with a period and no sweep. Neither
could be finished by writing code alone. Deleting audit rows is a decision a clinical system should take
deliberately — it was taken on 26 November 2026, without a hold mechanism, and the sweep followed the same day
(§5d). Deleting procedure records is the same question pointed at the clinical record itself: `procedures` is a
catalogue and `procedure_milestones` belongs to appointments, so the class needed a statement of what it covers
before anything was written against it. That statement exists as of 27 November 2026 — `procedure_consents` is
the table, and §9 records it.
---

## 8. The validation record, and why the gate can now move

Until 26 November 2026 the gate had two answers: `open` while `RETENTION_SCHEDULE_ACTIVE` was off, and
`partial` while it was on. There was no `met` branch, so the row could not stop asking — and a gate that
can never close stops being read, which is how §7b's gap would have survived indefinitely.

The validation is now a record at **`database/operations/retention-validation.php`**: who validated, the
office they act for, the date, what they validated, and a fingerprint of the schedule as it stood. The gate
compares that fingerprint with `RetentionSchedule::fingerprint()` and reports one of four states.

| State | Meaning | Gate |
|---|---|---|
| `unrecorded` | No file, or nobody named | `partial` |
| `incomplete` | Named, but no date, no scope, or an office other than Legal / Data Protection | `partial` |
| `stale` | Complete, but the schedule changed after the date recorded | `partial` |
| `current` | Complete, and the fingerprint matches the table this build executes | `met` |

**The record read `stale` for a few hours, and that is the mechanism working.** Gemechisa Dalu validated
the schedule on 25 November 2026 (§1). The next day four classes moved and one was added (§7), and the
re-confirmation came the same afternoon — so the window between "the table moved" and "someone looked at it
again" was hours, not weeks. A validation given on the 25th cannot cover a table adopted on the 26th, so
between those points the record named the real
approver and the real date and left the fingerprint null — inventing a hash for the 25th would have been a
fabricated provenance for a genuine approval.

On **26 November 2026** the same approver re-confirmed the table as it then stood, and the record now carries
that date and the fingerprint `cad40459f901…`. The gate reads `met`. What matters for the future is what
happens next time a period moves: the literal fingerprint stops matching, the row returns to `partial` on
that commit, and a person has to look at the table again. The closure is a signature, not a switch.

### 8a. Why the fingerprint is a literal

`schedule_fingerprint` is written into the file, not computed from `RetentionSchedule` at load time. A file
that recomputed itself would always agree with the table, and a check that always agrees is decoration. The
literal is what makes an amendment un-validate itself: change a period, add a class, or move the 35-day
backup maximum, and the recorded hash no longer matches — on that commit, without anyone remembering to
revoke the approval.

### 8b. What the record cannot do

It cannot verify that the named person exists, holds the office, or read what they were given. It records an
assertion and checks its **scope**, not its sincerity. The signature stays a human act, and no command fills
the file in — §3.3 forbids a mechanism that turns its own rows green, and a program that could mark its own
attestation current would be exactly that.

To re-validate: run `php bin/console.php retention:plan`, which prints the table and its fingerprint; have
Legal / Data Protection confirm the periods, the lawful basis, the preservation exceptions and the applicable
Ethiopian requirements against that table; then update `approved_on` and copy the printed fingerprint into
`schedule_fingerprint`. Commit. The commit is the provenance.

One thing a validator is entitled to be told before they sign: at the time of the November confirmations
`clinical_and_procedure` had a period with no sweep behind it (§5a). That gap closed on 27 November 2026 (§9),
so the table they confirmed is now fully applied — but a validator reviewing **this** record should know that
the confirmations in §6 and §8c were given while it was open. `security_and_audit` held the same position until
26 November 2026; §5d records that it runs with no legal hold, which a validator may also want to weigh.

### 8c. Re-confirmation, 26 November 2026

| Field | Value |
|---|---|
| Approver | Gemechisa Dalu |
| Office | Legal / Data Protection |
| Date | 2026-11-26 |
| Scope | The periods, the lawful basis, the preservation exceptions and the applicable Ethiopian requirements, as the schedule stood on 26 November 2026 |
| Fingerprint | `cad40459f901073f26e3a6901a2a4150cf6b4fc22a186623eb2525d9780fedce` |

Confirmed: `clinical_and_procedure` 1,825 days · `referral_and_intake` 2,557 · `uploaded_clinical_documents`
1,825 · `appointment_and_administrative` 2,557 · `notification_and_outbox` 365 · `security_and_audit` 2,557 ·
`dispatch_runs` 1,825 · backups 35 days maximum, 14 copies.

The confirmation was given with the coverage gap stated — two classes have periods and nothing applies them
(§5c). It does not qualify the approval, and it is recorded here so no later reader assumes the signatory was
kept in the dark about it.

Both gaps named in that paragraph closed afterwards: `security_and_audit` on 26 November 2026 (§5d) and
`clinical_and_procedure` on 27 November 2026 (§9). The sentence is kept because it describes what the
signatory was told on the 26th, not what the code does now.

---

## 9. `clinical_and_procedure`, resolved to `procedure_consents` — 27 November 2026

This section records the last class to leave the "period declared, nothing applies it" list, and the second
table that joined `security_and_audit`. Both changes are in **migration 0054**.

### 9a. The question, and why code could not answer it

§5a stated the problem precisely: the class had a period of 1,825 days and no table that was unambiguously
its own to sweep. Two candidates were rejected, and the reasons are the reason this took a decision rather
than a patch:

| Table | Why it was rejected |
|---|---|
| `procedures` | It is a **catalogue**. A code, a label, a clinical code, a category, a duration. It holds no patient. Sweeping it would delete the name of a procedure that historical appointments still reference — corrupting other records to satisfy this class's clock. |
| `procedure_milestones` | It **belongs to an appointment**, and appointments are kept 2,557 days. This class is 1,825. Sweeping milestones at the shorter figure would remove part of a record the schedule keeps whole. |

The class therefore needed a statement of what counts as "a procedure record" in this schema before
anything was written against it. That statement is: **a table that is both procedure-specific and about a
person.** One table qualifies — `procedure_consents`.

### 9b. What the class now covers

`procedure_consents` records that a participant discussed a procedure, what was discussed, what they asked,
whether capacity was established, and whether they later withdrew. It is the only table in the schema that is
about a procedure **and** names a person.

The sweep is `ProcedureConsentRetentionService` over `PdoProcedureConsentRetentionRepository`.

**It redacts; it does not delete.** The fields are split deliberately:

| Overwritten with `[redacted]` or `NULL` | Kept |
|---|---|
| `participant_name` | attestation reference |
| `discussion_record` | outcome |
| `questions_recorded` (→ `NULL`) | information version and language |
| `capacity_note` (→ `NULL`) | interpreter involvement |
| `withdrawal_reason` (→ `NULL`) | authority and capacity flags |
| | recording and responsible practitioners |
| | `consented_at` and `withdrawn_at` |
| | `target_site` |

The split is the point. A consent row exists to answer *"was this procedure consented to, by whom, on what
information, and did they withdraw?"* — years later, possibly in a complaint. Deleting the row would destroy
that answer at the moment the schedule stopped requiring the person's identity. Redaction keeps the
attestation and the decision while removing the name and the free text, which is where the personal data
actually lives.

`target_site` is kept as clinical content, not personal data: a body site with no name attached identifies
nobody, and removing it would leave a consent row that cannot say what it concerned.

**The clock is `consented_at`, not `created_at`.** They differ only for a consent transcribed later. When they
do differ, the clinical date is the record's own date — a consent taken in March and typed in April is a March
record. Using `created_at` would let a slow transcription buy extra retention, repeatably.

**The predicate is shared, so plan and purge cannot disagree:** `redacted_at IS NULL AND consented_at <
:cutoff`. `eligibleCount()` and `redactBefore()` use it verbatim, and migration 0054 creates
`ix_procedure_consents_redaction (redacted_at, consented_at)` on exactly that pair rather than a generic index
on `consented_at`. Batched, reporting `remaining`, so a backlog drains over several runs rather than inside one
transaction that holds a lock past the request budget.

### 9c. `document_access_events` joins `security_and_audit`

§5c left this stated rather than fixed: a document removed on its own 1,825-day period left its access log
behind, "the same problem one table down". The period question is answered the same way the class's other
tables were: **it is an audit trail, so it shares the audit clock** — 2,557 days.

It deliberately **outlives** the document it describes. The log of who read a record is most worth having
exactly when that record has just been deleted; removing the two together would erase the only account of the
access. `SecurityAuditRetentionRepository::TABLES` now carries three entries — `audit_events` (`occurred_at`),
`login_attempts` (`created_at`), `document_access_events` (`occurred_at`) — and `retention:purge` reports a
count per table rather than a single aggregate, so a run can say which table moved.

### 9d. What the run record shows

Migration 0054 adds two counters to `retention_runs`:

| Column | Written by |
|---|---|
| `procedure_consents_redacted` | `PdoProcedureConsentRetentionRepository::recordRun()` |
| `document_access_events_removed` | `PdoSecurityAuditRetentionRepository::recordRun()` |

Both are inserted explicitly as `0` by the other sweeps, as every counter is, so a consent redaction is never
indistinguishable from a booking sweep that happened to touch nothing.

### 9e. What this does not do

- **No legal hold.** As with `security_and_audit` (§5d), a consent that is the subject of a complaint is
  redacted when its period expires. What survives is the run record: the sweep can be shown to have redacted
  N consents on a date at a cutoff, though not which ones. If a hold becomes a requirement it belongs here as
  a predicate, not as a pause of the class.
- **It does not remove the appointment or the referral.** A consent is redacted while the appointment it
  supports is still inside its own 2,557-day period. That is the same shape as the document class: the
  shorter class's period is applied to the part while the longer one keeps the whole.
- **It cannot be undone.** `[redacted]` overwrites the original value; there is no shadow column. That is
  correct for a retention act and worth saying because it is the one mistake in this area that a later
  reviewer could reasonably expect to reverse.
- **It does not validate itself.** `release:gates` still reads `met` from the signed record in
  `database/operations/retention-validation.php`, not from this sweep running. §8b applies unchanged.

**The schedule itself did not move.** This section closes a coverage gap on the 1,825 days adopted on
26 November 2026 (§7); it does not add a class, change a period, or alter the fingerprint. `retention:plan`
now reports all seven classes `enforced` and every declared class with a purge path, and
`RetentionCoverageTest::testTheRealScheduleYieldsNoGaps()` asserts that so a future class cannot be declared
without one.
