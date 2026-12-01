# Reproducible retrieval benchmark

The benchmark is an offline quality evaluator and exact-cosine oracle. It does
not require Nextcloud, an inference server or a vector database. It makes no
network connections and does not install or populate a search backend.
The CLI explicitly loads its shared scope validator, so these commands do not
depend on Nextcloud's runtime autoloader.

```sh
php tools/retrieval-benchmark.php exact benchmarks/retrieval/example > exact-report.json
php tools/retrieval-benchmark.php evaluate DATASET_DIR backend-runs.jsonl qdrant-dense > qdrant-report.json
```

The checked-in example is a tiny synthetic **format example**, not evidence of
semantic relevance, production recall or latency. Its category labels demonstrate
the schema; the three-dimensional synthetic vectors do not test language models,
BM25, phrase matching or real source-document diversification.

## Frozen dataset

A dataset directory contains:

- `manifest.json`: version 1 and SHA-256 of the exact bytes of `chunks.jsonl`.
  Record model/endpoint identity, dimension, chunk configuration, backend versions,
  hardware, cache state and concurrency alongside these required fields.
- `chunks.jsonl`: one object per line, ascending unique positive integer `id`,
  positive `document_id`, nonempty `user`, file `path` and a finite nonzero
  numeric `vector` array. Rows are streamed; all vectors are never retained in
  memory at once. Lines are bounded to 1 MiB and vectors to 16,384 dimensions.
- `queries.json`: 1–1,000 query objects with unique `id`, `user`, query `vector`,
  category, optional folder `scope` and `relevance` mapping chunk IDs to grades
  1–3. Categories: semantic, exact, mixed, phrase, diversification, scope, tenant.
  At most 1,000 relevant chunks per query; this JSON file is limited to 8 MiB.
  Store query text here only when the runner requires it; reports omit it.

Paths and users in synthetic corpora are fictitious. Real exports can contain
personal identifiers and embeddings; store them privately with restricted file
permissions and retention. Do not publish real corpora as PR fixtures.

The exact oracle scans the corpus for each query, filters tenant and scope before
scoring, holds at most 41 candidates before trimming to the best 20 and breaks
score ties by ascending chunk ID. It rejects dimension mismatches in eligible
vectors. It deliberately performs no lexical scoring, RRF or diversification;
compare ANN against exact cosine and hybrid search against the current EVA
baseline separately.

## Backend run format

Provide one JSONL row per query:

```json
{"query_id":"scope-1","corpus_sha256":"HASH_OF_CHUNKS","queries_sha256":"HASH_OF_QUERIES","ranking":[1,2,3],"duration_ms":12.5}
```

Rankings are ordered positive integer chunk IDs. Up to 1,000 entries may be
provided, but evaluation considers the first 20. Duplicate query rows, missing
queries, wrong hashes, missing timings, nonfinite or negative durations and
malformed IDs are rejected. The run file is limited to 8 MiB. A corpus checksum
is checked again after evaluation to detect modification during the run.

The runner producing the file must establish that it queried the same immutable
index snapshot and embedding space. Hash fields identify the asserted snapshot;
this evaluator cannot independently prove a remote backend actually indexed it.
The explicit OCC integration below can record live SQL and Qdrant runs and
verifies their snapshot. No live baseline has been measured by adding this tool.

## Results and failure behavior

Reports include hashes, PHP version, chunk/query counts, per-query metrics,
rankings and durations, macro mean metrics and nearest-rank p50/p95/p99 latency.
Peak memory is the evaluator process peak, **not** the backend's memory use.
Exact-oracle latency includes corpus I/O, record validation and vector scoring;
it cannot be compared directly with a service-only ANN latency as if the timing
boundaries were identical. Collect whole-retrieval and isolated stages separately.

Metrics: Recall@5/10/20, Precision@5/10/20 (denominator k, even for short results),
MRR@10, graded nDCG@10, distinct documents, source-document recall and duplicate
chunk rate. Document recall credits any returned eligible chunk from a relevant
document. Repeated chunk IDs never earn relevance credit twice. Empty rankings
score zero; queries without relevant labels are rejected rather than inflating
averages with undefined cases. Category labels remain in per-query results for
stratified comparison.

Foreign-tenant results, out-of-scope paths and IDs absent from the corpus are
counted as isolation violations, not silently removed. Any violation makes the
command exit 1; invalid input exits 2. Successful evaluation exits 0. Relevance
labels themselves must reference existing, eligible chunks. No raw query text,
vector, path or tenant identifier is included in output reports.

The acceptance gates in [BACKEND-ROADMAP.md](BACKEND-ROADMAP.md) remain unverified
until representative EVA and Qdrant runs exist. In particular this tool alone does
not establish million-chunk p95/p99, a cross-tenant security guarantee for a live
adapter, database portability, write consistency or successful rollback.

Evaluation metadata is capped at 100,000 distinct referenced chunk IDs (labels
plus top-20 results); inputs exceeding that bound are rejected. Corpus file paths
must be canonical relative paths without traversal, duplicate separators or
backslashes, so scope metrics cannot be distorted by ambiguous path syntax.

## Explicit live EVA snapshot and run

An administrator can export one existing user's index and record the current
SQL Searcher through OCC. These operations are not run during installation,
requests, cron or upgrades. Stop indexing and quiesce index/configuration changes
before running them; the command does not suspend the scheduler or acquire a
long-lived lock. Fingerprints are a before/after consistency check, not a claim
of serializable database snapshot isolation across the entire benchmark.

Create a private query seed file with actual chunk relevance labels:

```json
[
  {"id":"my-query-1","text":"A question for the frozen corpus","category":"semantic","relevance":{"123":3},"scope":"Documents"}
]
```

The ID `123` is an example; choose real relevant chunk IDs from the user's index.
Supply 1–100 queries. The export rejects malformed query shapes before inference.
Query seed text is explicitly sent to the user's configured embedding endpoint;
no document text is sent by this export. Existing stored embeddings are copied.

```sh
# Run as the Nextcloud web-server user from the Nextcloud directory.
php occ eva_ai:retrieval:benchmark export alice /private/eva-baseline --queries=/private/query-seeds.json
php occ eva_ai:retrieval:benchmark record alice /private/eva-baseline --output=/private/eva-sql-runs.jsonl

# From the EVA repository, evaluate the two baselines separately.
php tools/retrieval-benchmark.php exact /private/eva-baseline > /private/exact-report.json
php tools/retrieval-benchmark.php evaluate /private/eva-baseline /private/eva-sql-runs.jsonl eva-sql-legacy > /private/eva-report.json
```

Export directories and output files must be new. They are created with private
permissions (0700 directory, 0600 files) under a restrictive temporary umask.
Exports contain real user identifiers, paths, names, vectors and query text;
treat the entire directory as personal data. Content/provenance hashes are
included instead of chunk text. The endpoint is represented by a hash; provider
credentials are never exported. Failed exports remove the files they created;
failed recordings remove incomplete result files and restore the previous config
user context. Existing targets are never overwritten.

The SQL mapper uses tenant-bound keyset pagination with at most 500 rows per page.
Snapshot bytes pin IDs, document metadata, content/provenance hashes and vectors.
Full keyset fingerprints are checked before and after query embedding and after
recording. A separate direct-SQL hash of the user's preferences and instance app
configuration detects changes without relying on IConfig's process-local cache;
only that hash, not raw configuration or secrets, is exported. A running index or
changed corpus/configuration/revision aborts the operation. Unrelated user changes
are not read; unrelated settings for the selected account can conservatively
invalidate the snapshot.

Record verifies that fresh query vectors equal the frozen vectors, then passes
that exact vector to Searcher without a second embedding request. Lexical, RRF,
phrase and diversification rules remain in place. This explicit benchmark mode
forces the frozen dense query even when interactive cloud-chat policy would use
lexical-only retrieval. Each row declares `query_vector_mode=frozen` and reports
`embedding_preflight_ms` separately. The Searcher duration excludes fingerprint
and preflight work and does not rely on embedding-cache availability; it must not
be labeled a cold-cache end-to-end chat measurement. A changing or nondeterministic
embedding provider causes rejection instead of comparing different vector spaces.
The full quality/latency evaluator validates the recorded file before success;
isolation violations make recording fail.

Only the explicitly selected user's index is exported. A returned foreign chunk
not present in this corpus is an unknown-ID isolation violation; it cannot be
classified by the foreign owner's identity without a deliberately constructed
multi-tenant offline corpus. This avoids automatically exporting another account's
data just to run an adversarial evaluation.

Legacy chunks do not carry a trustworthy embedding-model identity. Manifests
therefore set `embedding_provenance=legacy_unverified` and
`vector_migration_eligible=false`. The declared configuration documents the current
runtime, not the model that produced every old chunk. Successful snapshot recording
does not authorize adopting these vectors into a verified production generation.
No live snapshot or performance measurement is claimed by committing this command.

## Explicit live Qdrant generation snapshot and run

For a verified, active Qdrant generation, export and record the exact generation
through the same explicit OCC command. Stop indexing first. The selected user's
generation must be active with no pending source changes; exports fail closed if
the active generation, target, account configuration, search revision, or SQL
generation rows change during fingerprinting or recording.

```sh
php occ eva_ai:retrieval:benchmark export-qdrant alice /private/eva-qdrant \
  --queries=/private/query-seeds.json
php occ eva_ai:retrieval:benchmark record-qdrant alice /private/eva-qdrant \
  --output=/private/eva-qdrant-runs.jsonl
php tools/retrieval-benchmark.php exact /private/eva-qdrant > /private/eva-qdrant-exact.json
php tools/retrieval-benchmark.php evaluate /private/eva-qdrant /private/eva-qdrant-runs.jsonl eva-qdrant-dense \
  > /private/eva-qdrant-report.json
```

The generation export includes only delivered chunks owned by the selected user,
their pinned SQL vectors, source metadata and hashes. Use relevant chunk IDs from
the exported `chunks.jsonl` in the query seed file's `relevance` mapping. Query
text is embedded through that generation's pinned provider configuration.
Dense retrieval sends the vector to Qdrant; native hybrid retrieval also sends
query text only when text payload was explicitly enabled for that generation.
The recorded duration includes Qdrant search and SQL hydration/validation;
query embedding preflight time is reported separately. It does not represent
full chat latency or establish percentile performance from a single run.

Files and directories must be new and are created with private permissions.
Real generation exports include user identifiers, paths, names and vectors;
keep them private and retain them only as long as needed. These commands remain
explicit administrator operations and add no automatic indexing, chat-path, or
provider calls.

## Scaling baseline procedure (SQL dense scan, issue #978)

`tests/runtime/retrieval-baseline.php` is an opt-in CLI harness that measures
the legacy SQL retrieval path (`sql_legacy` backend) at configurable corpus
sizes. It complements — and does not replace — the frozen-snapshot quality
workflow above: it produces latency/rows-scanned evidence for the remaining
exact O(N) dense scan described in [BACKEND-ROADMAP.md](BACKEND-ROADMAP.md),
not relevance metrics.

**Status: harness added; baseline numbers are pending execution on
representative hardware.** No measured results are claimed by this document
or by the harness itself. The sections below must be filled in from real runs
before the roadmap's scaling acceptance criteria can be considered met.

### What it measures

For each corpus size the harness seeds synthetic documents/chunks directly
into `eva_ai_documents`/`eva_ai_chunks` for one dedicated disposable account,
then issues `EVA_BENCH_QUERIES` retrieval queries through the real
`Searcher::searchWithQueryVector()` path with a frozen query vector. Because
the vector is frozen, no embedding provider is contacted and `embedding_ms`
contains only local preparation; the dense scan, lexical prefilter, hydrate,
scope and ranking stages are all exercised. Stage timings reuse the existing
`TraceContext`/`Searcher` instrumentation (`count_ms`, `embedding_ms`,
`candidates_ms`, `hydrate_ms`, `scope_ms`, `ranking_ms`, `total_ms`) plus the
reported `dense_sql_rows_scanned` counter.

Seeding bypasses the indexer write path on purpose (it is fixture data, not
real embeddings); retrieval is the unmodified production path. Seeded chunks
use `vector_generation_id NULL`/`vector_state 'legacy'` and
`lexical_indexed = 0`, matching freshly indexed legacy rows whose lexical
postings backfill has not run; the LIKE fallback path is therefore exercised.

### Prerequisites

- A dedicated disposable Nextcloud account whose id starts with `eva-bench-`
  (or `eva-runtime-audit-`), with **no active vector generation** — the
  harness asserts `sql_legacy` and refuses to run otherwise.
- The EVA app code under test installed/enabled (the harness loads
  `RetrievalBaseline` from this repository when the installed copy predates
  it).
- Stop indexing and quiesce other writes for the benchmark account.
- Run as a user that may execute `occ`/read the Nextcloud config.

### Commands

```sh
# Smoke check (default: 1000 chunks, 24 queries, 1 worker) — validates the
# whole pipeline end to end in minutes.
EVA_BENCH=1 NEXTCLOUD_ROOT=/path/to/nextcloud \
EVA_BENCH_USER=eva-bench-01 \
php tests/runtime/retrieval-baseline.php --phase=all

# Representative sweep (run on staging; see sizing notes below).
EVA_BENCH=1 NEXTCLOUD_ROOT=/path/to/nextcloud \
EVA_BENCH_USER=eva-bench-01 \
EVA_BENCH_SIZES=1000,10000,100000 \
EVA_BENCH_QUERIES=50 EVA_BENCH_WORKERS=20 \
EVA_BENCH_HARDWARE="staging-db-01, 8 vCPU, 32 GB, NVMe" \
EVA_BENCH_REPORT=/private/eva-baseline-report.json \
php tests/runtime/retrieval-baseline.php --phase=all
```

Phases can also be run separately: `--phase=seed`, `--phase=measure`
(`--workers=N` or `EVA_BENCH_WORKERS=N` for concurrency), `--phase=cleanup`,
`--phase=report`, and `--phase=dry-run` (prints the resolved configuration
without touching the database). `--size=N` restricts any phase to one corpus
size. State and per-worker JSONL results live under `EVA_BENCH_DIR`
(default `<tmp>/eva-retrieval-baseline/`); `EVA_BENCH_KEEP=1` leaves seeded
rows in place for inspection. The dense scan covers every chunk the account
owns, so measure exactly one seeded size at a time — the harness asserts the
account's chunk count equals the size under test and refuses to measure a
mixed corpus.

### Environment variables

| Variable | Default | Meaning |
| --- | --- | --- |
| `EVA_BENCH` | — | Must be `1`; master opt-in. |
| `NEXTCLOUD_ROOT` | — | Nextcloud installation root (contains `occ`). |
| `EVA_BENCH_USER` | — | Dedicated disposable account (`eva-bench-*`). |
| `EVA_BENCH_SIZES` | `1000` | Comma-separated corpus sizes; smoke default is intentionally small. |
| `EVA_BENCH_QUERIES` | `24` | Queries per size, split across workers. |
| `EVA_BENCH_WORKERS` | `1` | Parallel CLI worker processes for the measure phase. |
| `EVA_BENCH_DIM` | `128` | Embedding dimension; set to the production embedding dimension for representative numbers. |
| `EVA_BENCH_SEED` | `978` | Corpus/embedding seed; corpus is bit-reproducible for a fixed (seed, size, dim, chunks/doc). |
| `EVA_BENCH_CHUNKS_PER_DOC` | `50` | Chunks per synthetic document. |
| `EVA_BENCH_EMBEDDING_FORMAT` | `json` | `json` matches legacy stored embeddings; `compact` uses the `eva64:` codec (smaller/faster decode — not representative of legacy rows). |
| `EVA_BENCH_DIR` | tmp dir | State/results directory. |
| `EVA_BENCH_REPORT` | `$EVA_BENCH_DIR/report.json` | JSON report output path. |
| `EVA_BENCH_HARDWARE` | — | Free-text hardware description recorded verbatim in the report. |
| `EVA_BENCH_KEEP` | unset | `1` skips cleanup after measurement. |

### Corpus generation and reproducibility

Chunk text and embeddings are generated by `OCA\EvaAi\Service\RetrievalBaseline`
from `(EVA_BENCH_SEED, chunk index, EVA_BENCH_DIM)` using PHP's MT19937, which
is stable across PHP versions, so the same inputs always produce identical
corpora on any host. The report records `recipe_sha256` per size plus the
verified row count; no corpus bytes are stored in the report. Query vectors
are a fixed seeded unit vector and query texts cycle a small fixed set whose
tokens overlap the corpus vocabulary, so lexical and dense stages both do
real work. Relevance labels are intentionally absent: this harness measures
latency, not quality — use the frozen-snapshot workflow above for quality.

### Concurrency model and limitations

A single PHP process cannot interleave Nextcloud database queries, so
`--workers=N`/`EVA_BENCH_WORKERS=N` spawns N parallel `php` child processes
(`--phase=measure-worker`), each bootstrapping Nextcloud independently and
measuring a disjoint slice of the query list (`i ≡ slot mod N`). This models
N concurrent retrieval clients at the process level; it does **not** model
PHP-FPM worker contention, real HTTP concurrency, or lock contention inside
one web process — record that caveat with any published numbers. With
workers=1 the measure phase runs in-process.

"Cold" is defined as the first query executed by each worker process (fresh
PHP process and DB connection). OS page-cache and DB buffer-pool state are
**not** flushed; for a true cold run execute the measure phase on a freshly
booted host or after dropping caches, and note the procedure used. Warm
queries are all subsequent queries in the same worker.

### Per-backend execution

The harness exercises whatever SQL backend the instance is configured with
(`dbtype` is recorded in the report). Run the full sweep once per backend —
SQLite, MariaDB/MySQL and PostgreSQL — on identical hardware and corpus
parameters, since the O(N) dense scan cost profile differs substantially
(e.g. SQLite single-writer vs. network DB latency per 2,000-row page).
Qdrant/generation backends are out of scope here; they are covered by the
snapshot record commands above.

### Hardware and configuration recording

Each report embeds `hardware` (PHP version, `uname`, CPU model and total RAM
from `/proc`, `dbtype`, and the free-text `EVA_BENCH_HARDWARE` note) and
`config` (sizes, queries, workers, dimension, seed, embedding format). Still
record manually alongside the report: Nextcloud version, DB server version
and hardware, OPcache/JIT state, PHP memory_limit, whether the DB is local or
remote, and OS page-cache state for cold runs.

### Results

The JSON report (`EVA_BENCH_REPORT`) contains, per corpus size and phase
(cold/warm): query count, p50/p95/p99 and mean for every instrumented stage,
`dense_sql_rows_scanned` min/max/mean, per-process peak memory and max RSS,
per-query CPU totals, worker count, and the corpus recipe hash. The human
summary is printed to stdout.

Fill in after running on staging — one row per backend × size × phase, warm
phase unless noted:

| Backend | Chunks | Phase | Workers | total p50 (ms) | total p95 (ms) | total p99 (ms) | rows scanned (mean) | peak mem (MB) | CPU total (s) | Hardware / NC / DB version |
| --- | --- | --- | --- | --- | --- | --- | --- | --- | --- | --- |
| _pending_ | 1,000 | warm | 1 | | | | | | | |
| _pending_ | 10,000 | warm | 1 | | | | | | | |
| _pending_ | 100,000 | warm | 1 | | | | | | | |
| _pending_ | 100,000 | warm | 20 | | | | | | | |
| _pending_ | _repeat per backend_ | | | | | | | | | |

Acceptance requires the full 1k/10k/100k × concurrency {1,5,20,50} matrix per
backend on representative hardware; until those rows contain measured values
the scaling criteria in BACKEND-ROADMAP.md remain unverified.

### Explicitly unexecuted tests

The harness and its report aggregation were added without a live Nextcloud
instance: `tests/runtime/retrieval-baseline.php` has been lint-checked
(`php -l`) and its pure helpers are covered by
`tests/RetrievalBaselineTest.php`, but **no seed/measure/cleanup/report run
has been executed against a real database**. Concurrency spawning,
TraceContext measurement capture inside `Searcher`, multi-backend behavior,
and the 100k-chunk seeding path are unverified until the first staging run.
