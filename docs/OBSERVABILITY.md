# EVA backend observability

EVA contributes aggregate metric families to Nextcloud's OpenMetrics
exporter. Nextcloud controls the scrape route and access policy; EVA does not
create a separate public metrics endpoint or background poller.

| Metric family | Labels | Meaning |
| --- | --- | --- |
| `nextcloud_eva_ai_indexed_items` | `kind=documents|chunks` | Indexed document and chunk totals. |
| `nextcloud_eva_ai_lexical_index_chunks` | `state=pending|indexed|unsupported|processing` | Chunks by exact-token posting backfill state. |
| `nextcloud_eva_ai_vector_generations` | `backend`, `status` | SQL/Qdrant generations by lifecycle state. |
| `nextcloud_eva_ai_vector_outbox_events` | `operation`, `state` | Actionable vector delivery/deletion queue depth. |
| `nextcloud_eva_ai_vector_outbox_oldest_age_seconds` | `state` | Age of the oldest pending, processing, or dead event. |
| `nextcloud_eva_ai_vector_outbox_age_events` | `operation`, `state`, `age_bucket` | Vector outbox event counts in fixed, disjoint age buckets. |
| `nextcloud_eva_ai_index_queue_age_events` | `age_bucket` | Instance-wide index requests waiting for a scheduler slot, by wait age. |
| `nextcloud_eva_ai_account_cleanup_pending` | none | Durable local account-erasure requests. |
| `nextcloud_eva_ai_account_cleanup_oldest_age_seconds` | none | Age of the oldest durable local account-erasure request. |
| `nextcloud_eva_ai_operation_duration_ms` | `operation`, `quantile` | Approximate recent provider chat-completion and slow-tool duration quantiles. |
| `nextcloud_eva_ai_provider_completion_duration_ms` | `provider`, `quantile` | Approximate successful provider completion latency by fixed provider type. |
| `nextcloud_eva_ai_retrieval_stage_duration_ms` | `backend`, `stage`, `quantile` | Approximate retrieval-stage duration quantiles on successful chat requests. |
| `nextcloud_eva_ai_rag_request_duration_ms` | `outcome`, `quantile` | Approximate end-to-end EVA request duration quantiles for completed, failed and interrupted requests. |
| `nextcloud_eva_ai_operation_duration_ms_bucket` | `operation`, `le` | Cumulative seven-day chat-completion and slow-tool duration bucket counts. |
| `nextcloud_eva_ai_provider_completion_duration_ms_bucket` | `provider`, `le` | Cumulative seven-day provider completion duration bucket counts by fixed provider type. |
| `nextcloud_eva_ai_rag_request_duration_ms_bucket` | `outcome`, `le` | Cumulative seven-day whole-request duration bucket counts by outcome. |
| `nextcloud_eva_ai_index_run_duration_ms` | `mode`, `outcome`, `quantile` | Approximate seven-day duration quantiles for bounded background indexing runs. |
| `nextcloud_eva_ai_index_run_file_chunks_per_second` | `mode`, `outcome`, `quantile` | Approximate file chunk throughput quantiles measured over the file-indexing phase. |
| `nextcloud_eva_ai_chat_store_lock_wait_ms` | `mode`, `outcome`, `quantile` | Approximate wait quantiles for chat-store lock operations that encountered contention. |
| `nextcloud_eva_ai_embedding_batch_duration_ms` | `provider`, `result`, `quantile` | Approximate indexing/generation embedding batch latency; chat query embedding is already measured in retrieval stages. |
| `nextcloud_eva_ai_embedding_batch_samples` | `provider`, `result` | Success/error counts in the bounded embedding sample. |
| `nextcloud_eva_ai_embedding_cache_hit_ratio` | `provider` | Cache hits divided by hits plus misses in the bounded sample. |
| `nextcloud_eva_ai_embedding_query_duration_ms` | `provider`, `quantile` | Approximate query-embedding stage duration by fixed provider type. |
| `nextcloud_eva_ai_sql_dense_scan_rows` | `backend`, `quantile` | Approximate SQL vector rows read for exact dense scoring. |

## Duration quantiles

The duration family reports approximate p50, p95 and p99 gauges using nearest
rank over the newest 5,000 positive duration records from the preceding seven
days. The query uses the `operation, created_at` index. The operation and
quantile labels come from fixed allowlists; no account, provider, model, chat,
file or content labels are exported.

Provider chat-completion duration is the provider call duration already stored
by EVA; it is not the whole RAG turn. The provider-specific family reports this
same duration separately for Ollama, Groq and OpenAI-compatible profiles. It
uses a bounded sample of up to 5,000 recent records per type. Profile IDs and
model names are never metric labels. Tool duration is recorded only for calls
that take at least 100 ms. Retrieval stages cover count, query embedding,
candidate retrieval, SQL hydration, scope filtering, ranking and total retrieval.
They are rounded to integer milliseconds and attached to the existing chat usage
row; no additional retrieval write or content-bearing field is added. Only
completed provider chat records with observed stages enter these quantiles.

Duration families use nearest rank over bounded samples from the preceding
seven days. These are bounded approximate gauges, not complete
histograms or full-traffic Prometheus distributions. Embedding batch metrics
cover only background indexing and generation builds; query embedding is
reported separately by its fixed provider type from the existing retrieval
stage sample, adding no second usage write. Frozen benchmark vectors,
lexical-only requests and mixed Qdrant fallback stages are excluded from that
provider comparison. Its duration includes cache and request setup around the
query embedding call, not only provider network time. Retrieval stages do not
separate SQL dense scanning from lexical selection within the candidate phase.
Queue age and contended chat-store lock waits use separate fixed-label metrics.
SQL dense scan rows count vector records returned to EVA for exact cosine
scoring; they do not measure database pages, bytes transferred or physical disk
I/O. Qdrant queries are excluded. Account metrics use the requesting user's
newest 5,000 eligible rows in the selected period; OpenMetrics uses the newest
5,000 eligible rows across the instance in the preceding seven days.

Chat-store lock waits are recorded only when lock acquisition collides, when a
shared read must degrade to a lock-free read, or when acquisition ultimately
fails. Uncontended operations add no telemetry write. The fixed `mode` labels
are `shared` and `exclusive`; `outcome` is `acquired`, `degraded_read`, `busy`
or `read_failed`. The account metrics view and CSV report p50/p95/p99 for the
requesting account. OpenMetrics uses the newest 5,000 positive samples per
mode/outcome in the preceding seven days. No account or chat labels are
exported.

Queue age metrics use five fixed, disjoint buckets: under 1 minute, 1–5 minutes,
5 minutes–1 hour, 1–24 hours and over 24 hours. The index scheduler metric
aggregates unique queued users without exporting their IDs. Vector outbox
metrics aggregate by its fixed operation and state allowlists. Nextcloud's
`IMetricFamily` API represents each metric as a scalar sample, and the core
renderer does not emit histogram `_bucket`, `_sum` or `_count` series. These
families therefore expose bucket counts as gauges rather than claiming to be
native Prometheus histograms.

## Aggregatable latency buckets

Three `_bucket` families complement the bounded quantile gauges with
cumulative counts that can be aggregated across the fleet. Each emits one
gauge sample per fixed `le` boundary per series; because the family name ends
in `_bucket` and the `le` label carries the upper bound, Prometheus
`histogram_quantile()` can consume the series directly (e.g.
`histogram_quantile(0.95, nextcloud_eva_ai_rag_request_duration_ms_bucket)`).

- Boundaries are fixed at 100, 250, 500, 1000, 2500, 5000, 10000, 30000,
  60000, 120000 and 300000 ms, plus `+Inf`. Units are milliseconds of
  `duration_ms`; values are sample counts, not durations.
- Counts cover the full trailing seven-day window with no per-scrape row cap,
  unlike the quantile gauges' newest-5,000 sample. They read the same
  `eva_ai_usage` rows, so retention (365 days) and account-erasure cleanup
  apply unchanged; the window simply expires old rows.
- Labels stay bounded: `outcome` has three values, `operation` two,
  `provider` three fixed types. No account, model, chat or content labels.
- Each series costs one grouped `COUNT(*)` query per scrape (eight queries
  total across the three families), all bounded by the `created_at` index.
  Scrape overhead is proportional to distinct `duration_ms` bucket rows, not
  to request volume.
- Limitations: counts are a trailing-window snapshot, not a counter, so use
  `histogram_quantile()` on the instant vector rather than `rate()`; zero
  samples in the window still emit zero-valued buckets for successfully
  queried series; a failed query omits that series entirely rather than
  reporting fake zeros.

Whole-request duration starts when `RagService` begins processing a normal or
streamed chat request and ends when it returns a final response, confirmation,
error or interrupted stream. It includes retrieval, model calls and tool work;
it excludes browser/network time before EVA receives the request. Each sample
stores only the owning user ID, a fixed outcome, a timestamp and integer
duration in the existing usage table. The user dashboard reads at most 5,000
recent requests total; OpenMetrics reads at most 5,000 rows per outcome from
the preceding seven days. No user or chat labels are exported.
The dashboard shows the requesting account's values and never mixes in other
accounts when an administrator selects a user.

Index-run rows store only user ownership, one of four fixed modes, one of three
fixed outcomes, run duration, processed-item count and successfully written
file-chunk count. File-phase duration is measured separately from whole-run
duration, so Mail and Talk processing in an `all` run does not dilute the file
chunk-throughput denominator. The phase includes file traversal, extraction,
embedding and SQL writes. User and OpenMetrics queries are bounded to the newest
5,000 rows in the seven-day window; existing usage retention and account-erasure
cleanup apply. Item and chunk totals are operational observations for the sample,
not cumulative counters.

## Privacy and availability

EVA does not label metrics with account IDs, file names or paths, query text,
chat content, provider URLs, model credentials or vector values. Vector-outbox
metrics use fixed operation/state labels. The families are collected on demand.
Retrieval stage values share the existing successful chat usage write; scraping
adds no write to indexing or retrieval. Background embedding batches add one
usage row per provider batch with generic model value `embedding` and no document
identifiers or content. These rows use the existing 365-day retention and
account-erasure cleanup.

Nextcloud controls access to `/metrics` using its `openmetrics_allowed_clients`
system setting. Keep that allowlist restricted to the monitoring network. A
missing or failed family means its source query could not be collected; it must
not be interpreted as a zero-valued healthy queue.

Usage records that power the administrator usage dashboard are retained for
at most 365 days, matching its longest report window. A daily background job
removes older rows in bounded batches, and EVA removes a user's rows during
account erasure. These records contain aggregate request metadata and
durations, never prompt or answer content.

## Remaining observability work

EVA records `chat.request` or `chat.stream`, `retrieval` and
`retrieval.embedding` as named events through Nextcloud's `IEventLogger`. The
logger controls whether events are collected and applies the configured
diagnostics threshold. Event names are fixed; event IDs carry only the trace,
span and parent-span IDs. No account identifier, prompt, answer, query, path,
model name or provider URL is added to these events.

Chat requests additionally emit bounded child spans through the same
allowlisted `TraceContext::span()` mechanism:

| Span | Covers |
| --- | --- |
| `provider.chat` | One provider chat-completion call, including streamed consumption. |
| `provider.followups` | The optional follow-up suggestion completion. |
| `tool.execute` | One agent tool execution inside the chat loop. |
| `chat.store` | A locked chat-history append/turn write when a trace is active. |
| `usage.write` | The bounded usage-metric record for the request. |
| `database.sql_dense_page` | One keyset SQL page fetch during dense retrieval. |

Spans nest under the request span, propagate a fresh child W3C `spanId` to
downstream `traceparent` headers while open, and always close in `finally`
blocks — including on exceptions, cancellations and aborted streams. A new
`TraceContext::spanGenerator()` keeps a span open for the full lifetime of a
streamed provider call instead of closing when the generator is created. All
span names come from a fixed allowlist; unknown names pass through without
emitting events, and span payloads remain free of prompts, answers, queries,
paths, credentials and provider URLs.

Each retrieval and query-embedding event gets a child W3C span ID. The exact
generation embedding request now receives that child `traceparent`, matching
the propagation already used by the legacy model and optional vector clients.
Diagnostics failures are ignored so they cannot affect chat or retrieval.

The keyset SQL pages used by dense retrieval are separately timed as
`database.sql_dense_page` events. The span covers execution and row fetching,
and records no query text, tenant ID, vector or row contents.

These native timing events improve local request attribution but are not an
OpenTelemetry SDK/exporter. Database and lock spans, OTLP export, and
representative end-to-end trace evidence remain open. The PDF's representative
quality and load evidence is also still required. Validate performance claims
on frozen corpora.
