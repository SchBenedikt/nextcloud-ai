# Account erasure and recovery

When Nextcloud deletes an account, EVA immediately records a durable cleanup
request and begins erasure. It first blocks future index/generation writes and
removes the account's indexed SQL data while queuing any required Qdrant
collection deletion through the existing vector outbox.

EVA then clears the account's embedding cache, encrypted chat history and SQL
chat rows, dirty-file queue, agent state, background chat queue, AI-created file
markers, and per-user settings. Each operation is safe to repeat. A failure in
one step does not prevent the other cleanup steps from running; EVA retains the
cleanup request and retries the complete idempotent sequence from the scheduled
Nextcloud background job with bounded exponential backoff.

The retry record contains only a purpose-separated hash for lookup and a
Nextcloud-encrypted account ID needed to resume cleanup. It contains no chat,
file, prompt, credential, or vector payload. The record is deleted after all
local steps succeed. The blocked vector-owner fingerprint remains as a minimal
fence against stale workers or recreation of the same account ID. Remote
collection erasure continues independently in the vector outbox until its
existing guarded worker confirms it.

The retry queue is visible in aggregate through Nextcloud OpenMetrics as
`nextcloud_eva_ai_account_cleanup_pending` and
`nextcloud_eva_ai_account_cleanup_oldest_age_seconds`. No account IDs or raw
errors are exported.

This mechanism makes failures durable and observable; it does not replace
operator backups or a restore/delete rehearsal. Cross-database and production
recovery evidence remains an open rollout gate.

## Retry and fencing verification

`tests/AccountErasureRetryTest.php` (issue #981) now covers the retry and
fencing contract at the unit level:

- the durable record stores only a purpose-separated owner hash and the
  Nextcloud-encrypted account ID (no raw user ID, chat, file, prompt,
  credential, or vector payload), and tampered or malformed records are
  rejected on decrypt;
- a failing cleanup step is retried: every idempotent step replays, the
  record is rescheduled with `last_error = step_<name>` instead of being
  completed, and the next claim converges to record deletion;
- the retry delay is bounded exponential backoff (base `30 * 2^attempts`,
  exponent capped, plus jitter — never more than ~17 hours);
- invalid reason codes are sanitized to `cleanup_failed`;
- `VectorOwnerFenceRepository::beginErasure` commits the `blocked` owner
  state, after which `lockOpen`/`mutateOpen` reject stale worker writes with
  `owner_erased`;
- remote vector erasure is enqueued as a `pending` `delete_generation` outbox
  intent and is only marked `delivered` by the lease-holding worker.

These tests script the SQL statement sequence, so they verify the retry,
lease and fencing logic rather than executing it: they have not run against
SQLite, MariaDB or PostgreSQL. Still requiring the staging deletion rehearsal
(tests/runtime/account-erasure.php plus a real account deletion) are the
cross-database claim/lease behavior under concurrency, the OpenMetrics
`account_cleanup_pending`/`oldest_age` exports against live data, actual
Qdrant collection deletion acknowledgement, and restore/delete recovery
evidence.
