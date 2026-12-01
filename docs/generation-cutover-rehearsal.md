# Generation cutover and rollback rehearsal

Issue #980 requires exercising generation cutover, shadow traffic and rollback
under concurrent updates before the roadmap's production gates can close. This
document separates what is covered automatically from what still needs a
staging instance.

## Automated coverage (runs in CI)

`tests/GenerationCutoverRehearsalTest.php` drives
`GenerationActivationService` against an in-memory SQL stand-in that honors
transactions, so pointer switches, generation status flips and rollbacks are
observable. Covered scenarios:

- **Concurrent indexing during build:** activation is refused while
  `documentsBeyondSnapshot` or `pendingMutationCount` is non-zero, so a file
  indexed after the build snapshot can never produce missing or duplicated
  visible chunks.
- **Interrupted activation:** a failure injected between the generation status
  flip and the pointer update rolls the whole transaction back; the previous
  pointer and statuses survive and a retry activates cleanly with exactly one
  active generation.
- **Lost CAS:** a competing activation that wins the status compare-and-set is
  not overwritten; our attempt returns false and the winner's pointer stays.
- **Repeatable control:** activate A → activate B retires A; re-activating a
  retired or already-active generation is a safe refusal. The Qdrant canary
  path (`activateEnrolledQdrant` → `rollbackQdrant`) is exercised with SQL
  tables only — no Qdrant server is contacted — and a second rollback is a
  safe refusal.
- **Shadow read-only guarantee:** `GenerationShadowService::compare` never
  opens the outbox transaction that pointer/generation mutations require and
  reports `retrieval_changed => false`.

`tests/GenerationShadowServiceTest.php` continues to cover bounded probe
behavior, stale remote revisions and unverified-generation refusal.

## Staging drill (opt-in, not run in CI)

`tests/runtime/generation-cutover.php` is an env-gated CLI rehearsal for a
disposable `eva-runtime-audit-*` account on a staging Nextcloud:

```bash
EVA_TEST_CUT_OVER=1 NEXTCLOUD_ROOT=/path/to/nextcloud \
  EVA_TEST_USER=eva-runtime-audit-cutover php tests/runtime/generation-cutover.php
```

The script runs entirely inside one outer transaction that is rolled back.
It creates two canonical file fixtures, builds generation A with fixture
vectors (no embedding provider needed), verifies and activates it, then builds
generation B while indexing a second file mid-build. Verification must requeue
the build for the late source; after the rebuild the script activates B and
asserts the pointer, the retired predecessor, exactly four visible chunks
across two documents with no duplicate `(document_id, chunk_index)` pairs, and
repeatable refusals for re-activation and SQL rollback. Timings are printed
per phase.

## Still manual / pending

- **Production shadow/soak:** multi-day shadow sampling and soak evidence
  remain open per `docs/BACKEND-ROADMAP.md`; the admin probe is not a
  substitute.
- **Mid-transaction fault injection** against a real database (the unit test
  simulates it; a staging run with `KILL`/proxy faults is still desirable).
- **Qdrant-backed cutover:** the drill is SQL-only by design; an optional
  Qdrant staging run should repeat activation, shadow comparison and
  `rollbackQdrant` against a real collection.
- **Load/soak:** rollback under concurrent chat/index load is not measured by
  either artifact.
