# Backup and restore runbook

This runbook describes a safe restore boundary for EVA. It is operational
guidance, not evidence that a production restore has been rehearsed. Use a
staging instance with isolated users, provider credentials, and vector targets
for the rehearsal.

## What must be backed up together

Take a consistent Nextcloud backup of:

- the Nextcloud SQL database, including EVA documents, chunks, generations,
  migration state, cleanup retries, vector outbox, and the incremental file
  change queue;
- the configured Nextcloud data directory, including EVA AppData, encrypted
  chats, chat backups, any legacy dirty-index queues not yet imported, and
  indexing state;
- the matching Nextcloud configuration and encryption material needed to read
  encrypted app data and provider credentials;
- the EVA application version and any administrator-managed deployment
  configuration.

Restore the database and data directory from the same recovery point. Do not
pair a newer database with older AppData or restore encrypted state without the
matching Nextcloud encryption configuration. Keep secrets and backups under the
same access controls as the production Nextcloud backup.

Qdrant is optional and is not the authority for file access or chunk text. If
configured, take its snapshot using the operator's Qdrant procedure and record
the collection, endpoint profile, and snapshot time. Restoring Nextcloud without
the matching Qdrant state must leave the SQL retrieval path usable; remote
reconciliation or a fresh consented build may be needed before enabling a
Qdrant canary. Never point a rehearsal restore at a production collection.

## Restore sequence

1. Stop web writes and background workers, or place the instance in maintenance
   mode, before restoring. Restore Nextcloud SQL, the data directory, config,
   and EVA code to one compatible recovery point.
2. Keep outbound provider and Qdrant access disabled until the restored
   instance is isolated and its configuration has been reviewed. Preserve the
   original backup before running migrations or workers.
3. As the Nextcloud service account, run the normal Nextcloud upgrade procedure
   for the restored code. Confirm the app is enabled, maintenance is off, and
   Nextcloud reports no pending database upgrade before reopening traffic.
4. Verify a disposable account can list chats and open a conversation. For a
   user whose SQL chat migration is active, check the stored migration state
   before rollback; use the procedure in
   [CHAT-STORAGE-MIGRATION.md](CHAT-STORAGE-MIGRATION.md) rather than clearing
   tables by hand.
5. Check EVA indexing and generation status through the native administration
   surface and the documented OCC inspection commands. Confirm that a verified
   SQL generation is still current or that search safely uses the legacy SQL
   path. Do not manually mark a generation verified or active.
6. Inspect the vector outbox and account-erasure retry backlog. Do not enable
   destructive remote workers until target credentials, collection identity,
   leases, and the restore point are understood. Account cleanup retries can
   resume after the Nextcloud-encrypted identities and their database rows are
   restored together.
7. If Qdrant was restored, verify the intended collection and endpoint in an
   isolated target before enabling remote work. If it was not restored, keep
   SQL selected or canary rolled back; use the explicit build and verification
   flow before a new Qdrant canary.
8. Re-enable scheduled workers, then provider egress, and finally normal user
   traffic. Observe queue depth, oldest queue age, and application logs for
   retries or failed migrations.

## Rehearsal procedure

The following procedure automates the verifiable parts of a restore rehearsal
on a staging instance. It does **not** replace the manual Nextcloud restore;
it runs *after* an operator has restored SQL, the data directory, and config
from one recovery point, and it exits non-zero on any failed check.

### 1. Produce the backup set and manifest

Take the consistent backup described above (SQL dump plus AppData archive at
the same recovery point) and write a restore manifest next to it:

```json
{
  "format": "eva-ai.restore-manifest/1",
  "database_backend": "sqlite",
  "sql_dump_taken_at": 1767225600,
  "appdata_archive_taken_at": 1767225600,
  "tolerance_seconds": 300,
  "label": "staging-2026-11",
  "expected": {
    "documents": 12,
    "chunks": 40,
    "sql_chats": 3,
    "encrypted_chats": 3
  }
}
```

- `database_backend` is `sqlite`, `mysql`, `mariadb`, `pgsql`, or
  `postgresql`; run the rehearsal once per backend.
- `sql_dump_taken_at` and `appdata_archive_taken_at` are Unix timestamps of
  when each artifact was captured. If they differ by more than
  `tolerance_seconds` (default 300), the rehearsal refuses to proceed: that is
  a mismatched recovery point and the restore itself is invalid. Re-take the
  pair rather than widening the tolerance.
- `expected` is optional. Record the counts observed on the source instance
  (`documents`/`chunks` for the audit account's EVA index rows, `sql_chats`
  for the SQL chat store, `encrypted_chats` for the encrypted chat
  repository); the script asserts equality after restore.
- `required_disabled_config` optionally lists additional `appconfig` keys
  that must not be `1` after restore; it defaults to
  `qdrant_enabled`, `vector_sync_enabled`, and `vector_points_enabled`.

The manifest format is implemented and unit-tested in
`lib/Recovery/RestoreManifest.php` (`tests/RestoreRehearsalManifestTest.php`).

### 2. Run the rehearsal check

On the restored staging instance, with outbound provider and Qdrant access
still disabled:

```bash
NEXTCLOUD_ROOT=/var/www/nextcloud \
EVA_TEST_RESTORE_REHEARSAL=1 \
EVA_TEST_RESTORE_MANIFEST=/srv/backups/eva/restore-manifest.json \
EVA_TEST_RESTORE_USER=eva-runtime-audit-restore \
php tests/runtime/restore-rehearsal.php
```

The script validates the manifest first (mismatched recovery point = loud
failure, exit 1), boots Nextcloud, then reports PASS/FAIL for: chat-store
read, encrypted-chat repository read and migration state, document/chunk/chat
counts against `expected`, vector generation and owner-fence state, vector
outbox / account-cleanup / dirty-index backlog readability, the offline
`VectorStorageStatus` snapshot, and the egress flags. It prints manifest
validation, verification, and total durations; record them in the rehearsal
log.

Repeat for each database backend (SQLite, MariaDB, PostgreSQL) and record the
results in the "Minimum rehearsal record" list below.

### 3. What remains manual

- Producing and restoring the actual Nextcloud backup (SQL dump, data
  directory, `config/config.php`, encryption keys). The script assumes the
  restore already happened.
- Isolating the staging network so no provider or Qdrant egress is possible
  during the rehearsal; the script only verifies the app's own switch
  positions, it cannot prove no other egress path exists.
- Re-enabling provider egress after approval, and any Qdrant snapshot restore
  or fresh consented build.
- Recording recovery duration for the *restore itself* (backup application
  time); the script measures only the post-restore verification.

## Minimum rehearsal record

For each restore rehearsal, record the EVA and Nextcloud versions, backup
timestamps, database backend, restore duration, chat-read result, SQL/legacy
search path, migration status, outbox and cleanup backlog before and after,
Qdrant choice, and any manual repair. Include a deletion-and-retry scenario on a
disposable account. A passing restore is specific to that database/backend and
deployment topology; it does not establish PostgreSQL/MariaDB portability,
cluster consistency, provider availability, or production recovery time.

Current implementation status: this runbook is guidance plus the automated
post-restore check described above (`tests/runtime/restore-rehearsal.php` with
`lib/Recovery/RestoreManifest.php`). The check has unit coverage for manifest
validation, but no isolated staging restore rehearsal has been executed and
recorded yet, and there is no cross-database recovery matrix. See
[BACKEND-ROADMAP.md](BACKEND-ROADMAP.md) for the open release gates.

## Dependency outages

EVA is designed so a cache or locking outage degrades predictably instead of
losing acknowledged data. The expected behavior, which the PHPUnit suite
pins in `tests/EmbeddingCacheTest.php`, is:

- **Distributed cache (embeddings, status cache).** `EmbeddingCache` treats
  every backend error as non-fatal: `get()`/`putMany()`/`clear()` return
  normally, embeddings are computed without cache hits, and a 15-second
  process-local cooldown prevents hammering a dead backend. When the cache
  recovers, the next call transparently re-creates the distributed cache and
  normal hit/miss behavior resumes. Cached vectors are disposable — losing
  them costs recomputation, never correctness.
- **Chat rate limiting.** `RequestRateLimiter` uses Nextcloud's shared
  locking cache first and falls back to a hashed SQL counter in
  `eva_ai_rate_limits` when the cache fails; only when *both* stores fail does
  it return "unlimited" for internal paths (key-authenticated API requests
  still fail closed with 503).
- **Index/chat locks.** `LockGuard` reclaims lock rows only when the tracked
  run is idle, cancelled, or stale by heartbeat — a live worker's lock is
  never stolen. Expired rows left by crashed workers are deleted and the
  acquire retried once.

To drill this on a disposable instance: stop the Redis/cache service (or
point `memcache.distributed` at a dead endpoint), run an indexing pass and a
few chat requests, confirm requests still complete (slower, uncached) and no
chat or index data is lost, restart the cache, and confirm hit rates and lock
recovery return to normal. Record cache downtime, request latency before and
after, and any 429/503 responses in the rehearsal record above.
