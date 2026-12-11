-- TD-PRF-02: the scheduling backlog sorts itself on every read, and it does not have to.
--
-- `PdoReferralRepository::approvedForScheduling()` asks for one status and orders the answer by
-- `updated_at, id`. `ix_referrals_status_created` (0009) serves the first half of that and cannot serve
-- the second, so MySQL filters with the index and then sorts what it found.
--
-- Measured on the production database with `EXPLAIN`, not inferred from the code:
--
--   referrals: type=ref  key=ix_referrals_status_created  rows=1
--              Extra: Using index condition; Using where; Using filesort
--
-- The `Using filesort` is the finding. `(status, updated_at)` answers the filter and the order together,
-- and InnoDB appends the primary key to a secondary index, so the `id` tie-break is satisfied by the same
-- index without being named in it.
--
-- Both indexes are kept, and that is deliberate rather than untidy. `queued()` and
-- `awaitingClinicalReview()` order by `created_at`, which the new index cannot serve — dropping
-- `ix_referrals_status_created` would move the filesort from one list to two others. `ReferralQueuePerformanceTest`
-- asserts the queue still plans through it, so the day it stops earning its place is a red build rather
-- than a discovery.
--
-- The honest limit, recorded so this is not read as a benchmark: both tables held 0 rows when the plan was
-- taken, so what is proven is the access method and the absence of a sort, not a cost. The measurement
-- that would price it is a load test, and TD-PRF-01 remains open for that.

ALTER TABLE referrals
    ADD KEY ix_referrals_status_updated (status, updated_at);
