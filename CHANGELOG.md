# Changelog

## 1.24.7 - 2026-12-22

- Publish releases through the signed App Store workflow: run the PHP and
  JavaScript checks on the supported floor, sign `appinfo/signature.json`,
  attach the archive to the GitHub release, and upload it to the Nextcloud App
  Store after environment approval.

## 1.24.6 - 2026-11-30

- Fix the Usage Metrics view crashing on render because the slow-tool table
  called `formatToolName`, which was imported but never exposed to the template.

## 1.24.5 - 2026-11-23

- Show disabled Assistant task types where the Nextcloud API exposes them and
  label unknown availability accurately on older versions or unassigned types.

## 1.24.4 - 2026-11-23

- Improve the native Assistant integration status with a concise readiness summary,
  routing counts, clearer per-feature states, and a direct link to Nextcloud AI settings.

## 1.24.3 - 2026-11-23

### Share Assistant skills with the standard EVA chat provider

- Include the bounded official Assistant skill catalog in `core:text2text:chat` requests when EVA's read-only tools are available.
- Preserve the same personal-over-global precedence and keep skill guidance untrusted.

## 1.24.2 - 2026-11-23

### Enforce personal Assistant skill precedence

- Refuse direct global-skill reads when a readable personal skill with the same name exists.

## 1.24.1 - 2026-11-23

### Include admin-provided Assistant skills

- Add globally configured Assistant skills to the bounded context catalog, with personal skills taking precedence on name collisions.
- Add a read-only, paginated skill reader that resolves global skills only from the official Assistant admin configuration.
- Keep loaded skill bodies explicitly marked as untrusted guidance.

## 1.24.0 - 2026-11-23

### Bring official Assistant skills into EVA agent chats

- Discover skill metadata from the user's configured Nextcloud Assistant skills folder without creating or changing files.
- Let the Context Agent load relevant skill files on demand through its existing user-scoped read tool.
- Keep skill content untrusted and bounded so it cannot override action permissions or confirmations.

## 1.23.9 - 2026-11-23

### Encrypt native Assistant agent state at rest

- Encrypt agent history, proposed actions, and execution receipts with Nextcloud `ICrypto` before SQL writes.
- Transparently upgrade legacy plaintext rows when accessed and fail closed if they cannot be sealed safely.
- Correct the privacy inventory's agent-state table name and describe its lookup metadata.

## 1.23.8 - 2026-11-23

### Require an explicit Assistant action confirmation

- Reject malformed confirmation values instead of coercing arbitrary truthy input into approval.
- Match the native TaskProcessing contract with exact integer or string values `0` and `1`.

## 1.23.7 - 2026-11-23

### Match DNS pins to the outgoing provider hostname

- Use the exact request URI hostname in cURL's DNS override while validating its normalized hostname and resolved addresses.
- Keep case and trailing-dot URL forms bound to the validated address set.

## 1.23.6 - 2026-11-23

### Preserve image context across Assistant turns

- Reattach recent images from the same user's Nextcloud home in multimodal ContextAgent follow-ups, retaining at most four file references per conversation.
- Restore file attachments from the official Assistant's multimodal chat history for chat-with-tools tasks.
- Keep image bytes out of the agent-state database and reapply existing per-file and aggregate size limits.

## 1.23.5 - 2026-11-23

### Stream Assistant replies from compatible providers

- Add server-sent event streaming for OpenAI-compatible chat providers when the Assistant requests intermediate output.
- Buffer and validate tool-call arguments until a complete stream arrives; reject truncated, oversized, or invalid responses.

## 1.23.4 - 2026-11-23

### Bound Assistant streaming progress updates

- Limit chat-with-tools progress writes to one update every two seconds so long generations do not repeatedly write task state for each model chunk.
- Refresh the README's Assistant overview with text and multimodal chat-with-tools streaming.

## 1.23.3 - 2026-11-23

### Stream native Assistant chat-with-tools tasks

- Honor Nextcloud Assistant's `preferStreaming` option for text and multimodal chat-with-tools tasks on Nextcloud 35+.
- Keep tool calls buffered until generation completes and retain the TaskProcessing tool-policy filter.
- Preserve the synchronous provider path on older supported Nextcloud versions.

## 1.23.2 - 2026-11-23

### Complete audio translation language and localization contracts

- State the selected output-language rule explicitly in translation prompts.
- Add English and German catalog entries for native audio translation labels and watermarks.

## 1.23.1 - 2026-11-23

### Complete native audio translation language options

- Provide source and target language choices for Nextcloud's audio translation task.
- Honor the selected source language in translation prompts and reject unsupported language values.
- Stream transcript and translated text on Nextcloud 35+, and honor the native watermark option.
- Keep PHPUnit and Symfony YAML compatible with the app's PHP 8.2 minimum.

## 1.23.0 - 2026-11-23

### Stream native RAG TaskProcessing chat

- Add a Nextcloud 35+ options-aware provider for `core:text2text:chat` that streams intermediate answers while preserving source outputs and cancellation handling.
- Keep the existing synchronous contract on older supported core versions.

## 1.22.1 - 2026-11-23

### Stream post-confirmation Assistant summaries

- Stream the final agent response after confirmed actions complete on Nextcloud 35+, while keeping the durable execution receipt as the fallback.

## 1.22.0 - 2026-11-23

### Stream native Assistant agent replies

- Implement Nextcloud 35+ options-aware TaskProcessing providers for text and multimodal ContextAgent chats.
- Send bounded intermediate reply updates while preserving the existing synchronous provider contract on older Nextcloud versions.
- Keep action proposals buffered until complete and retain the explicit confirmation path for all writes.

## 1.21.0 - 2026-11-23

### Bound terminal vector journal retention

- Prune delivered or superseded point events after 30 days in bounded daily batches, while preserving all generation-erasure events, dead letters, and in-flight work.
- Add portable timestamp indexes for the retention scans and document the separate target-registry lifecycle.

### Keep image analysis language consistent

- Use an English default question when the native Assistant submits image analysis without a prompt.

### Return native TaskProcessing media data

- Return generated image, edited image, speech, audio chat/translation, and subtitle bytes in their task outputs instead of returning EVA file IDs as file content.
- Include media extensions through `FileShaped` on Nextcloud 35+ and retain the raw-byte contract on older supported cores; keep user-visible copies in the EVA folder.

### Fix TaskProcessing file inputs

- Consume Nextcloud `File` objects across audio, OCR, image, and multimodal Assistant providers, while retaining ID resolution for direct provider callers.
- Document the native TaskProcessing file handoff and authenticated-user scope.

### Honor TaskProcessing cancellation across providers

- Treat Nextcloud's `reportProgress() === false` signal as cancellation across text, image, OCR, translation, speech, and chat-with-tools providers.
- Check cancellation before storing generated speech and image files, and record partial confirmed-action results if a task is cancelled between actions.

### Honor TaskProcessing cancellation in audio providers

- Stop audio transcription, translation, subtitle, audio chat and ContextAgent pipelines when Nextcloud reports cancellation between processing stages.
- Forward cancellation requests into the confirmation-aware ContextAgent so cancelled voice tasks do not continue into action processing.

### Preserve audio Assistant sources

- Return the audio ContextAgent's RAG source names through TaskProcessing so the official Assistant can display citations for voice conversations too.

### Preserve multimodal Assistant sources

- Keep RAG source names in multimodal ContextAgent results so the official Assistant can show file citations alongside image-aware answers.

### Respect rejected Assistant agent actions

- Detect the official Assistant's rejection request from its `confirmation=0` signal and matching last user message.
- Clear the pending proposal and return a translated cancellation response without regenerating or executing actions.

### Fix settings overview navigation

- Route overview-card selection through the settings navigator so category links update the active section instead of opening an invalid app view.
- Complete the provider-description translation catalogs for English, German, and Spanish.

### Preserve Nextcloud Assistant session instructions

- Accept the official Assistant's optional `user_instructions` input for text, multimodal, and audio ContextAgent tasks, with an 8,000-character bound.
- Append those instructions as preferences to EVA's system prompt while keeping action confirmation and authorization safeguards in force.

### Isolate scheduled briefing operations

- Move briefing history and manual queue admission into an owner-scoped `BriefingController` while keeping both API paths and all scheduling checks.
- Remove stale chat-storage error handling and unused scheduler/metrics/job dependencies from `ApiController`.

### Isolate confirmed tool execution

- Move the web confirmation endpoint into `ToolExecutionController` and keep its owner check, policy reset, idempotency claim and structured execution result.
- Reject partial idempotency metadata so a chat ID cannot accidentally bypass its confirmation-token claim; legacy tokenless calls remain compatible.

### Restore chats from an EVA data export

- Expose the existing additive chat restore handler through a signed-in API route and add a file-based restore action under Privacy & data.
- Validate the archive size and chat count in the UI, report the server-confirmed import count, and keep existing chats untouched.
- Move personal data export and chat restore into a dedicated owner-scoped controller.

### Add a guided settings overview

- Open the settings workspace on a category overview with clear, keyboard-accessible cards for each native settings section.
- Keep direct section links and deep links working, and provide English and German copy for the new entry point.

### Move chat regeneration into the generation controller

- Route edited and regenerated chat replies through `ChatGenerationController`, keeping the NDJSON stream, conflict token, and existing endpoint path intact.
- Remove model generation and stream response handling from `ApiController`.

### Move saved prompt templates into a dedicated controller

- Route template listing, CRUD, import/export, and use operations through an owner-scoped `ChatTemplateController` while preserving the existing API paths and response shapes.
- Remove prompt-template storage responsibilities from `ApiController`.

### Move chat history writes into the history controller

- Move completed-turn and message append endpoints into the owner-scoped ChatHistoryController while keeping their API paths, validation, revision conflicts, and learning behavior.
- Remove chat persistence responsibilities from ApiController.

### Isolate streamed chat transport

- Move the NDJSON stream endpoint, request admission, disconnect handling, producer cleanup and completion notification into ChatStreamController.
- Keep the existing stream URL and terminal-event ordering while removing streaming-only dependencies from ApiController.

### Isolate synchronous chat generation

- Move the authenticated non-streaming chat endpoint into a dedicated OCS controller while preserving its API path, validation, rate limit, per-user request lock, and RAG behavior.
- Share chat scope and per-conversation prompt resolution with the streaming endpoint.

### Keep Assistant source translations compatible with legacy catalogs

- Synchronize the new TaskProcessing source description across modern and legacy English and German catalogs.

### Extract chat organization APIs from the shared controller

- Move chat title, metadata, and folder endpoints into a dedicated owner-scoped OCS controller.
- Keep existing API URLs, request validation, response behavior, and user-level access unchanged.

### Show EVA knowledge sources in Assistant chat

- Return up to eight distinct source names from standard and agent chat as optional TaskProcessing output so the official Assistant can show them in its information-source panel.
- Document the native Assistant attribution behavior and add the output-shape description to the English catalog.

### Honor Nextcloud Assistant chat context

- Accept opted-in Assistant conversation memories and pass them to EVA as bounded, explicitly untrusted personalization context.
- Preserve the Assistant's system prompt as capped custom instructions inside EVA's existing safety and citation rules.

### Complete official Assistant sticker integration

- Register EVA as the provider for the official Assistant app's optional `assistant:text2sticker` task, when that app is installed and enabled.
- Generate one sticker through the configured OpenAI-compatible image provider, preserve the prompt language for image lettering, and return the image in the shape expected by Nextcloud Assistant.
- Add the provider label to the English and German translation catalogs.

### Align CI with published Nextcloud releases

- Test the latest published Nextcloud 35 release until the stable36 archive is available; keep the Nextcloud 36 task type guarded by class availability.
- Regenerate committed JavaScript bundles so they match the current production build.

### Add native Nextcloud image editing

- Add a Nextcloud 36 TaskProcessing provider for `core:image2image`, with ownership-checked Files inputs, bounded uploads, and private EVA-folder output.
- Reuse one image-storage service for generated and edited images and expand declared compatibility through Nextcloud 36.
- Add English and German translation entries for the image-editing provider label.

### Make background chat request IDs idempotent

- Return the original queue identifier for exact retries, reject identifier reuse for different request content, and preserve distinct requests with separate IDs. Request fingerprints use the instance secret and are not returned by the API.

### Honor textual RAG flags in Assistant tasks

- Parse the optional TaskProcessing `rag_enabled` text input explicitly so `false` disables retrieval instead of being treated as truthy.

### Repair authenticated Nextcloud Assistant assignment integration

- Use the official Assistant's current OCS assignment routes and response shapes.
- Bind requests to the active Nextcloud user session, prevent redirects from forwarding session credentials, and report API failures instead of returning an empty schedule.
- Send the required assignment title and default dates to the user's Nextcloud timezone.

## 1.20.50 - 2026-11-23

### Keep calendar regression tests independent of Nextcloud internals

- Extract ISO date-time parsing into a small pure helper and test it without mocking Nextcloud interfaces.
- Preserve UTC and explicit-offset semantics while keeping offset-free timestamps in the user timezone.

## 1.20.49 - 2026-11-23

### Keep explicit calendar timestamps at their stated instant

- Honor ISO 8601 `Z` and numeric offsets as absolute instants for every user timezone.
- Interpret timestamps without an offset in the user's timezone and document the distinction.
- Improve the README's first-use guidance and explain that built-in SQL search works without optional vector services.
- Update Symfony YAML and the affected transitive npm packages to patched releases.

### Report connector authentication rejection as a connection error (1.20.48)

- Treat HTTP 401/403 diagnostics as authentication failures instead of successful connector tests.
- Align the settings message with the authentication status shown in the connector diagnostics card.

### Trace dense SQL retrieval pages (1.20.47)

- Add a content-free Nextcloud timing span around each keyset page used by SQL dense retrieval.
- Keep per-page timings separate from end-to-end retrieval duration; database/lock coverage and OTLP export remain open.

### Add native Nextcloud chat and retrieval timing spans (1.20.46)

- Emit fixed-name chat, retrieval and query-embedding events through Nextcloud's diagnostics logger when it is enabled.
- Propagate a child W3C trace context to generation embedding requests; keep diagnostics content-free and fail-open.
- Document that OTLP export, database/lock spans and representative trace evidence remain separate roadmap work.

### Add Spanish interface translations (1.20.45)

- Add the Spanish catalog submitted in #696 for the app's user interface.
- Untranslated administration and newer interface strings continue to use Nextcloud's English fallback.

### Keep indexing passes alive when a source contains invalid UTF-8 (1.20.44)

- Convert legacy Windows-1252/ISO-8859 text to UTF-8 before Unicode-aware extraction and chunking.
- Fall back to a safe line split if PCRE cannot find sentence boundaries, and isolate per-source chunking errors so the previous indexed version remains available.
- Log the source path and count chunking failures while continuing with other files, Mail messages and Talk rooms.

### Restore chunk inspection for indexed Mail and Talk documents (1.20.43)

- Keep the owner check for every document while applying the live VFS permission check only to regular files. Mail and Talk rows use synthetic file IDs and do not have an `oc_filecache` record.
- Document the source-specific access rule for the `documentChunks` endpoint.

### Release packaging and store listing (1.20.42)

- Rewrite the App Store description in `appinfo/info.xml` around EVA's deep Nextcloud and Nextcloud Assistant integration, its more than 80 actions across Files, Calendar, Mail, Tasks and Talk, web search with images from the internet, and the privacy model.
- Expand the README with the new screenshots: EVA answering "What can you do?", EVA powering the Nextcloud Assistant, the documents index and image search results.

### Repair the test suite after the controller and retrieval extraction (1.20.41)

- Point the regression and integration tests at the controllers, services and batch writers that now own the code (settings, index queue, document and chunk purging, keyset dense scan), instead of the removed single-controller paths they still asserted.
- Align the generation chunk-budget test with the bounded chunk settings, and force the recovery command's documented `--force` semantics for chat-lock release.
- Translate the 126 frontend strings that the settings, metrics, provider and generation panels had added without catalog entries; English and German catalogs stay key-identical and placeholder-safe.
- Install on Nextcloud 30 again: the verification table's default primary-key name was two characters over the 30-character identifier limit there, so `occ app:enable` aborted, and the SQL dense-scan counter column now fits the same limit.
- Keep the settings form editable while a save is in flight; the reply only overwrites fields the user has not changed since, so edits in another section survive a slow request instead of freezing the page.
- Pin `minimatch` to the fixed release through the existing override block so the production dependency audit stays clean.

### PostgreSQL and MariaDB app-lifecycle checks (1.20.40)

- Install the app into real Nextcloud on a real PostgreSQL and a real MariaDB instead of SQLite only, and run the API integration test and the PHPUnit suite there, so engine-specific migration, mapper and API regressions fail the pull request.
- Document the job, its local reproduction and the still-open portability evidence in `docs/CI.md` and `docs/BACKEND-ROADMAP.md`.

### Extract settings API from the main chat controller (1.20.39)

- Move personal settings reads, validation and credential persistence into `SettingsController` while preserving the `/api/settings` contract.
- Inject the knowledge initializer explicitly and recover stale index state through `AppConfig`, fixing missing dependencies in the settings route.

### Extract chat history endpoints from the main API controller (1.20.38)

- Move owner-scoped chat listing, paging, creation, deletion and detail reads into a focused controller while preserving route URLs, request validation, storage error responses and legacy connector-confirmation normalization.

### Use reliable thumbnails in image-search tool output (1.20.37)

- Generate the shared image-search Markdown from provider previews, with the original picture URL only as a fallback, so Talk and other tool consumers can display results reliably too.

### Diagnose image search from Nextcloud administration (1.20.36)

- Add an image-search mode to the existing live provider check so administrators can verify that the image index returns usable previews and source pages.
- Show preview cards with a no-referrer policy and a clear disabled/no-results state, without changing personal web-search settings or chat retrieval.

### Make requested image search independent and deterministic (1.20.35)

- Run a server-side image search when a user explicitly asks to see pictures instead of relying on the model to choose a tool call.
- Keep dedicated image search available when article-image enrichment is turned off; the per-user web-search privacy switch still controls external requests.
- Render reliable provider thumbnails instead of hotlink-prone original image URLs, while keeping the source page in citations.
- Preserve successful image results if the chat model fails after search, and show a clear reason when the user has disabled web search.

### Recover expired chat request locks (1.20.34)

- Reclaim only an EVA chat-request lock whose Nextcloud lock TTL has expired, so a crashed request cannot leave the account stuck behind a permanent busy response.
- Keep unexpired locks exclusive; genuinely concurrent requests still receive the existing retryable busy response.

### Recover chat reads and preserve image search results (1.20.33)

- Repair stale SQL chat message counts from the encrypted message rows so readable chats do not become false 404s or leave the composer disabled.
- Keep distinct images returned by image search even when the model already includes an image in its Markdown answer.
- Report when chat history metadata was repaired during load.

### Recover generation builds after source changes (1.20.31)

- Defer a bounded generation build for five minutes when its canonical source hash is stale or temporarily blank during the regular reindex, allowing the ordinary indexer to refresh the SQL snapshot instead of repeatedly extracting the same file.
- Resume the build immediately when the canonical source mutation commits, and rebuild only the affected document under the generation fence.
- Bump the file-index provenance version so existing users reindex once with the current canonical extractor, even when file size and modification time are unchanged.
- Preserve terminal failure states for provider, access, and destination errors that require administrator or user action.

### Preserve spreadsheet structure during indexing (1.20.30)

- Treat only extractor-generated page, slide, sheet and speaker-note markers as structural boundaries; bracketed spreadsheet cell values stay together in their surrounding table text instead of producing thousands of tiny chunks.
- Version the generation chunk plan so an in-progress build rebuilds documents with the corrected boundaries.

### Recover late sources during generation verification (1.20.30)

- Reopen a staged SQL generation automatically when verification finds indexed files beyond its original snapshot; keep completed work and resume from the existing cursor.
- Show the automatic recovery state in native admin settings and continue build plus verification handoff without manual retry.
- Give interactive chats priority over background generation embeddings and OCR; SQL remains the active fallback until the new generation passes verification.

### Fix SQL chat history locks and normalize OCS paths (1.20.29)

- Keep per-conversation lock keys within Nextcloud's 64-character lock-table limit, so history reads and chat requests do not fail on oversized keys.
- Strip the trailing slash from the OCS API base in both chat frontends, preventing malformed double-slash request paths.

### Fix lexical indexing of numeric-only tokens (1.20.28)

- Cast numeric-looking token keys back to strings before hashing their SQL posting keys; otherwise PHP raises a type error and aborts the entire backfill batch.
- Preserve the original exception and stack trace when a bounded lexical-index backfill tick fails, so future database or migration faults are diagnosable.

### Make new chat startup reliable and bound agent tool loops (1.20.26)

- Accept numeric-string revisions and revisionless empty-chat snapshots from the create response, avoiding a failing detail read before the first message.
- Reduce default model/tool rounds from 16 to 6 and cap the supported range at 8 to keep responses from spending excessive time in tool loops.
- Clarify current file extraction support and optional local OCR/conversion requirements.

### Add a privacy-focused local Qdrant deployment profile (1.20.25)

- Provide a persistent Docker Compose setup bound to loopback with Qdrant telemetry disabled.
- Document native Nextcloud connection setup and preserve SQL as the standalone default.
- Record the local adapter health result without claiming generation migration or search cutover.

### Refresh new chat history from the server when requested (1.20.24)

- Use the create response only for the first render of a new chat; explicit refreshes and conflict recovery read the canonical server state.

### Start new chats without a redundant history read (1.20.23)

- Initialize a new conversation from the successful create response so the composer is immediately ready.
- Refresh the sidebar in the background; existing conversation loads retain their normal retry flow.

### OCR modern phone photo formats (1.20.22)

- Index HEIC, HEIF and AVIF photos when local OCR is enabled and ImageMagick provides the codec.
- Convert a single image to a bounded PNG locally; cap source/converted pixels, bytes, ImageMagick resources and runtime.
- Show available image conversion codecs in native Knowledge settings.

### OCR sparse pages in mixed PDFs (1.20.21)

- Keep normal PDF text extraction and add local OCR for up to eight pages with little or no extractable text.
- Preserve the extracted PDF text if optional sparse-page OCR is unavailable; interactive chat still interrupts OCR promptly.

### Index more Office and OpenDocument variants (1.20.20)

- Include macro-enabled Word, Excel and PowerPoint templates/slideshows in the supported ZIP/XML extraction path.
- Extract text from OpenDocument graphics and formula files using their `content.xml` text.

### Yield OCR indexing to interactive chats (1.20.19)

- Check for active chat requests before changed-file extraction and while local OCR subprocesses run.
- Terminate OCR promptly when a chat starts, keep the previous indexed version and retry later.
- Defer incremental file claims without spending their transient-failure retry budget.

### Recover SQL chats and restore the rate-limit fallback (1.20.18)

- Use the correct Nextcloud query-builder interface so the SQL rate-limit fallback works when the configured cache is unavailable.
- Allow administrators to inspect and clear an individual SQL-backed conversation lock after confirming no request is still running.
- Show the underlying history request error alongside the in-place retry control.

### Index text embedded in Office images (1.20.17)

- When local OCR is enabled, extract text from up to four embedded images in DOCX, PPTX and OpenDocument files.
- Bound embedded image OCR to 5 MiB and 10 seconds per image, four images and 10 MiB total per document; continue indexing document text if an image cannot be recognized.
- Keep OCR local and expose its scope and limits in native knowledge settings and configuration docs.

### Restore image attachments in the native chat composer (1.20.16)

- Add bounded PNG, JPEG and WebP attachments to the main Nextcloud chat composer, including local previews, removal controls and a provider privacy note.
- Send images through the existing validated multimodal chat request and preserve attachment names in chat history.
- Allow image-only prompts and stop cleanly when creating a server chat fails.
- Include BMP and GIF files in optional local OCR indexing, matching the formats already supported by the OCR service.

### Recover chat history during brief storage contention (1.20.15)

- Retry idempotent chat reads briefly when Nextcloud reports lock contention, rate limiting, or a transient network failure; model requests and writes are never replayed.
- Allow a user to retry loading a conversation in place after repeated history failures, while keeping sending disabled until its revision is restored.
- Extend shared chat-lock retries so short overlapping history writes are less likely to surface as a failed conversation load.

### Isolate background indexing lifecycle (1.20.14)

- Move index start, stop, reset and queue admission into a focused user-scoped controller while preserving the existing OCS paths, bounded worker lifecycle and lock ownership.
- Keep the new generation-based SQL indexing path as the default; this refactor does not introduce an external database requirement.

### Separate selected-file chat and clarify optional Qdrant setup (1.20.13)

- Move selected-file chat and its live-access status endpoint into a focused controller while keeping the existing API URLs and shared per-user chat admission.
- Make the administrator UI state clearly that built-in Nextcloud SQL works without Qdrant and that configuring Qdrant does not switch search.

### Use Nextcloud VFS for personal EVA knowledge (1.20.12)

- Move personal knowledge-file reads and writes into a focused controller with injected Nextcloud VFS and initialization services, preserving the existing endpoint URLs and response contracts.

### Isolate queued-chat request lifecycle (1.20.11)

- Move queued chat admission, status, cancellation, pause, resume and retry into a focused controller while retaining the existing URLs and shared rate-limit fallback.

### Separate connector and plugin API endpoints (1.20.10)

- Move connector configuration, discovery, diagnostics and plugin toggles into a focused authenticated OCS controller while preserving endpoint URLs and the shared tool-policy executor.

### Separate SQL index inspection endpoints (1.20.9)

- Move document and chunk inspection into a focused user-scoped OCS controller while preserving endpoint URLs, ETags, pagination, and live file-access checks.

### Keep optional Qdrant settings reactive (1.20.8)

- Expose the approved private-origin field to the settings template so administrators can edit and save private Qdrant endpoints without a broken Vue binding.

### Keep request limits available during cache outages (1.20.7)

- Fall back to instance-keyed HMAC fixed-window counters in Nextcloud SQL when the shared locking cache is unavailable.
- Keep chat and image availability behavior when both counter backends fail; return a controlled 503 for external API keys instead of an internal server error.
- Expire SQL fallback counters through Nextcloud's scheduled cleanup job.

### Simplify optional storage administration (1.20.6)

- Keep the built-in SQL path visible while moving queue and synchronization detail behind a native disclosure.
- Load generation-account controls only after an administrator opens the advanced section.

### Rank native Nextcloud file search results by relevance (1.20.5)

- Combine bounded lexical content scores with filename and path matches, prioritizing exact and leading filename matches.
- Preserve a matching content excerpt when the same file also appears through its name or path.

### Configure and prepare optional Qdrant from native admin settings (1.20.4)

- Add exact private-origin approvals to the encrypted Qdrant connection form and let administrators create a Qdrant generation from the account's active SQL generation.
- Add explicit empty-collection preparation and keep backfill consent, SQL default, verification, canary activation and SQL rollback as separate steps.

### Allow larger extracted documents in SQL generation builds (1.20.3)

- Raise the bounded per-document chunk ceiling to 10,000 while retaining the 16 MiB text limit and 256-chunk worker batches.

### Prevent stale async Vue chunks after app updates (1.20.2)

- Add content hashes to webpack's lazy-loaded chunks so updated main bundles cannot load a cached chunk from an earlier app version.

### Use active generations in Nextcloud Unified Search (1.20.1)

- Route native global file search through the same active verified generation as EVA chat, with bounded local SQL lexical retrieval and safe fallback during source changes.
- Keep global search provider-free and recheck file access against the live Nextcloud VFS before returning results.

### Move storage administration into native settings (1.20.0)

- Put optional vector-storage and generation controls behind a disclosure in Nextcloud's native Eva AI administration settings.
- Load the administration bundle only when the optional tools are opened; the default SQL settings stay lightweight.
- Redirect the legacy `/apps/eva_ai/admin` page route to the native settings section.
- Apply a changed background-indexing cron interval immediately when the administrator saves it.

### Coordinate chat priority across accounts (1.19.1)

- Mark RAG conversations with a shared Nextcloud lock so indexing yields across accounts using the same Ollama service.
- Keep chat concurrent and retry briefly around the indexer's short priority probe; coordination outages do not reject chat.
- Preserve the per-user chat claim for duplicate-request protection and as a fallback.

### Yield indexing to active chat requests (1.19.0)

- Defer new embedding batches while this account has an active chat request, and resume queued indexing on a later background tick.
- Show the waiting state in personal indexing settings and the document library.
- Discard unembedded replacement rows so the previous indexed document remains available.

### Confirm provider settings against the server (1.18.103)

- Confirm provider actions against the saved settings response before showing success.
- Update the shared settings form from confirmed values without discarding unrelated edits.

### Show the effective search path in personal indexing settings (1.18.102)

- Report whether EVA currently searches the verified SQL generation, optional Qdrant generation or built-in SQL fallback.
- Add a lightweight refresh action that does not contact an embedding or vector provider.

### Update SQL chat folders without loading messages (1.18.101)

- Rename and delete folder assignments through bounded encrypted metadata pages and one SQL transaction.
- Restore the AppData folder registry if the SQL reassignment fails.

### Update SQL chat settings per conversation (1.18.100)

- Persist pinned/archive/folder/tag/scope/instruction/persona changes in the affected encrypted SQL conversation without materializing the user's chat history.
- Preserve atomic folder creation and correctly recheck the SQL/AppData mode after taking the user fence.

### Prepare chat regeneration from one SQL conversation (1.18.99)

- Validate the selected user message and revision, then persist its regeneration marker without loading other conversations or message bodies.
- Keep the marker encrypted and atomically update the conversation revision under its per-chat lock.

### Keep optional server settings out of the normal admin view (1.18.98)

- Present built-in Nextcloud SQL and the optional vector-storage link first.
- Move server-wide indexing limits and shared web-search configuration into native Nextcloud disclosures; keep browser-rendering paths nested under their optional setup.

### Recheck chat storage mode after acquiring its lock (1.18.97)

- Refresh the SQL/AppData read mode under the user fence so a concurrent migration cutover cannot send one operation down a stale storage path.
- Release a SQL shared fence before retrying an AppData operation under its required user-wide lock.

### Update SQL chat conversations without loading account history (1.18.96)

- Persist chat titles, message edits and message truncation directly against the affected encrypted SQL conversation.
- Keep message-count and revision metadata consistent in the same database transaction as message mutations.

### Save only the settings needed by each action (1.18.96)

- Make connection checks and indexing actions save only fields the user actually changed, so unrelated invalid or stale values do not block them.
- Save folder exclusions as a focused update instead of resubmitting the full settings form.

### Scope SQL chat locks to each conversation (1.18.96)

- Let SQL-backed reads, appends and deletes coordinate per conversation while sharing a user-level fence against whole-store and migration operations.
- Keep AppData mutations user-wide and fail SQL operations closed when either coordination lock is unavailable.

### Report SQL dense scan volume (1.18.94)

- Count SQL vector rows loaded for exact dense scoring and expose bounded p50/p95/p99 values in account metrics and OpenMetrics.
- Keep the measurement separate from physical database I/O and exclude Qdrant retrievals.

### Measure query embedding latency by provider (1.18.93)

- Store the fixed embedding provider type alongside existing retrieval timings and expose bounded p50/p95/p99 query-embedding stage durations in account metrics and OpenMetrics.
- Exclude frozen benchmark vectors, lexical-only requests and mixed Qdrant fallback time from provider comparisons; no prompts, endpoints, profile IDs, models or credentials are added to labels.

### Show server validation details in settings (1.18.92)

- Surface field-level validation errors returned by Nextcloud when settings are rejected, instead of showing only a generic invalid-settings message.
- Keep provider dialog errors consistent with the same detailed API error text.

### Correct chat lock contention labels (1.18.91)

- Preserve shared versus exclusive mode when a lock acquisition ultimately fails, so the new lock-wait metrics classify read contention correctly.
- Document the bounded account and OpenMetrics quantiles and their fixed labels.

### Show provider connection results in settings (1.18.90)

- Add a direct connection check for the active chat provider and show its result in the provider settings section.

### Measure contended chat-store lock waits (1.18.89)

- Record wait duration and outcome only when a shared or exclusive chat lock collides; uncontended chat operations add no telemetry write.
- Show bounded p50/p95/p99 lock-wait quantiles in personal metrics, CSV and Nextcloud OpenMetrics using fixed mode/outcome labels.

### Preserve unsaved settings while navigating (1.18.88)

- Keep settings mounted after the first visit so changing to another EVA view does not discard pending edits.
- Warn before leaving or reloading Nextcloud while settings are still unsaved, and stop hidden-page indexing polls.

### Measure background indexing performance (1.18.87)

- Record bounded per-run duration, outcome, processed item count and successfully written file chunks without storing file paths or content.
- Show run percentiles and file-phase chunk throughput in the existing usage metrics view and CSV export.
- Export seven-day run-duration and file-chunk throughput quantiles through Nextcloud OpenMetrics.

### Make pending settings changes explicit (1.18.86)

- Keep core settings and account tokens pending until the user selects the native Save changes action.
- Show dirty, saving and confirmed states accurately; keep provider profiles on their own explicit Save action.

### Expose end-to-end EVA request latency (1.18.85)

- Record bounded, content-free durations for completed, failed and interrupted EVA requests, including retrieval, model and tool work.
- Show per-outcome p50/p95/p99 values in the existing usage metrics view and CSV, and export seven-day aggregate quantiles through Nextcloud OpenMetrics.
- Keep samples bounded to 5,000 and retain them under the existing 365-day usage-metrics cleanup and account-erasure path.

### Propagate chat correlation to configured services (1.18.84)

- Send W3C `traceparent` headers with model inference, embeddings and optional Qdrant operations, and include request span IDs in EVA debug events.
- Keep the header unsampled and baggage-free; this adds correlation context without claiming OpenTelemetry spans or an exporter.

### Ship the serialized provider settings fix (1.18.83)

- Regenerate the committed frontend bundles so provider selection uses the serialized settings writer in installed Nextcloud deployments.

### Expose bounded indexing queue-age distributions (1.18.82)

- Export fixed, privacy-safe wait-age buckets for queued indexing requests and vector outbox events, alongside existing queue depth and oldest-age metrics.
- Use gauge bucket distributions because Nextcloud's OpenMetrics family interface exposes scalar samples and its renderer does not serialize histogram buckets.

### Serialize chat provider selection with settings saves (1.18.81)

- Route provider switches through the same serialized settings queue as autosaves and provider profile changes, preventing overlapping writes from restoring an older selection.

### Avoid loading chat history when creating a SQL conversation (1.18.80)

- Reuse empty SQL chats through bounded, keyset-paginated metadata reads and create new chats directly in SQL without decrypting existing messages.
- Add a matching owner/count/time index for the empty-chat lookup; AppData chat behavior is unchanged.

### Complete provider profile removal (1.18.79)

- Add a confirmation flow to remove custom AI providers and their encrypted API keys; switching an active chat provider falls back to Ollama.
- Prevent removing a provider while it is selected for file indexing, and serialize provider changes with automatic settings saves.
- Keep native provider actions visible in the list so they are discoverable on touch and desktop layouts.

### Measure embedding batches and cache reuse (1.18.78)

- Record successful and failed indexing/generation embedding batches with provider type, bounded duration and cache hit/miss counts; do not add a write to chat query embedding.
- Export approximate seven-day latency quantiles, sampled outcomes and cache hit ratio through Nextcloud OpenMetrics with fixed provider labels.

### Simplify the native admin overview (1.18.77)

- Remove duplicate instance, scheduler and vector status tables from the native admin landing page; the optional storage page remains available on demand.
- Drop the empty Tools section and its unused status styling, and avoid the aggregate account and scheduler queries on admin page load.
- Validate a replacement web search API key before persisting any other admin fields, so an invalid key cannot produce a failed save with partially updated settings.

### Export bounded provider completion quantiles (1.18.76)

- Export successful chat-completion p50/p95/p99 latency by fixed provider type from up to 5,000 recent rows per type; custom profile IDs and model names are not exposed.

### Make saved AI providers selectable for chats (1.18.75)

- Add an explicit action to switch chats to an existing provider profile and show a result only after the server confirms the change.
- Keep provider-switch errors visible in the settings section and document the action.

### Bound retrieval metric reads to the latest chat sample (1.18.74)

- Read at most 5,000 recent chat rows before filtering for retrieval backends, so OpenMetrics scrapes stay bounded when most chats have no retrieved documents.

### Use a valid default for retrieval metric backend (1.18.73)

- Use a non-empty `none` sentinel for chat usage rows without retrieval measurements so the additive schema migration is accepted by Nextcloud.

### Export retrieval stage latency (1.18.72)

- Store bounded retrieval stage durations on the existing chat usage row, without saving query text, identifiers or document data.
- Export approximate seven-day p50/p95/p99 values by fixed backend and stage labels from at most 5,000 recent requests.

### Load shared scope validation in the offline retrieval benchmark (1.18.71)

- Make the documented exact and evaluation commands self-contained without Nextcloud's runtime autoloader.
- Reuse EVA's production search-scope validator for benchmark input validation.

### Remove saved provider credentials when authentication is disabled (1.18.70)

- Clear a profile's encrypted API key when its API-key authentication switch is turned off.
- Explain the credential removal before the user saves the provider.

### Save API keys to the selected provider profile (1.18.69)

- Include the profile ID with custom provider credentials so editing an inactive profile stores its encrypted key on that profile instead of the active chat provider.
- Validate explicit credential targets against the saved or same-request provider profile list.

### Show when personal settings are saved (1.18.68)

- Make loading, unsaved edits, queued saves, completed saves and unavailable settings visible in the page header.
- Include pending credential changes in the unsaved state.

### Serialize overlapping settings saves (1.18.67)

- Queue settings writes so autosave and explicit actions cannot silently discard a save while another request is still in flight.
- Keep the form in its saving state until all queued writes finish, and calculate changed fields when each write starts so it includes the latest values.

### Move incremental file changes to a recoverable SQL queue (1.18.66)

- Coalesce file and folder changes in an indexed Nextcloud SQL queue, claim work with expiring leases, and acknowledge only the source revision actually processed.
- Retry failures in bounded batches, recover claims after worker crashes, and import legacy AppData queue files incrementally without losing progress if a migration write is interrupted.
- Add separate per-user processing indexes and cross-user lease-recovery indexes so both hot-path claims and scheduled recovery stay bounded.

### Retry failed incremental file indexing (1.18.64)

- Restore failed file and folder-change entries instead of losing them when a bounded worker batch encounters a transient error.
- Back off incremental retries, let newer filesystem events replace older queued work, and cap each entry at five attempts while retaining the periodic full index as recovery.

### Normalize Mail search case across database collations (1.18.63)

- Lowercase the search term and Mail text fields for consistent case-insensitive matches across Nextcloud database backends.

### Use the DBAL type object in the usage migration (1.18.62)

- Pass the integer DBAL type object to Nextcloud's schema wrapper when normalizing existing usage tables.

### Normalize the usage estimate column (1.18.61)

- Align existing usage tables with the integer 0/1 type used by portable aggregate queries.

### Use portable SQL in Activity and Mail integrations (1.18.60)

- Replace MySQL-specific identifier quoting in the optional Nextcloud Activity and Mail reads; Activity feed pagination now uses Nextcloud's QueryBuilder.
- Keep Mail values bound or integer-constrained and preserve its user/mailbox ownership checks.

### Retain usage metrics for one year (1.18.59)

- Delete a user's usage rows as part of account erasure and purge records older than the longest supported 365-day report window once per day in bounded batches.
- Add an index for portable, ordered expiration scans.

### Export recent operation duration quantiles (1.18.58)

- Expose approximate p50/p95/p99 chat and slow-tool durations from the existing usage records through Nextcloud OpenMetrics.
- Bound the sample to 5,000 recent records in a seven-day window, use only fixed operation/quantile labels, and add a matching SQL index.

### Keyset-paginated SQL chat history (1.18.57)

- Load normalized SQL chat metadata a page at a time using the existing updated-time/chat-ID keyset, instead of decrypting every conversation before slicing the sidebar page.
- Keep offset pagination for AppData and older clients; remove the sidebar count badge that required a full-history scan to report an accurate active-only total.

### Compact existing local generation vectors (1.18.56)

- Add a recurring, keyset-paged Nextcloud job that rewrites historical SQL-generation JSON vectors into the compact format when it is smaller.
- Keep the rewrite bounded and guarded by the original embedding and generation ID so concurrent indexing wins; no embedding calls or vector semantic changes are involved.

### Compact local SQL generation vectors (1.18.55)

- Store new built-in SQL-generation vectors as versioned, network-order float64 data when it is smaller than JSON, reducing bytes transferred and JSON decoding during exact dense scans.
- Keep legacy and Qdrant JSON vectors readable; no schema migration or external service is required.

### Simplify the administrator landing page (1.18.54)

- Replace the metric dashboard with a native Nextcloud SQL-default summary and an optional collapsed section for external storage and generation tools.
- Remove the redundant dashboard summary request so admin page load does not query instance-wide index and scheduler totals.

### Keep chat and embedding provider choices independent (1.18.53)

- Editing an existing inactive provider now saves its profile without switching the active chat provider.
- Document the separate, explicit embedding-profile selection and file-text transfer.

### Configurable automatic SQL generation embeddings (1.18.52)

- Keep Ollama as the default automatic file-search embedding provider.
- Allow compatible provider profiles to define and explicitly opt into a separate embedding model and vector dimension for automatic SQL generations.
- Pin provider, endpoint, model and dimensions to each generation and prevent legacy Ollama vectors from seeding another provider's generation.

### Complete native search pagination (1.18.51)

- Return a complete Nextcloud Unified Search result when the last accessible page has been reached, instead of advertising an endless empty next page.

### Preserve configured SQL embedding provider (1.18.50)

- Prevent automatic Ollama SQL-generation provisioning from replacing an explicitly active SQL generation that uses an OpenAI-compatible embedding profile.

### Default local generation maintenance (1.18.49)

- Make recurring local indexing and SQL-generation maintenance the personal default after the user starts indexing, while preserving explicit per-user pause and the install-without-scan behavior. Qdrant remains separately configured and consented.

### Live Qdrant generation benchmark (1.18.48)

- Add explicit OCC export and recording for one active, verified Qdrant generation. Snapshots pin generation/target identity and tenant-owned SQL rows; runs use generation-pinned embeddings, dense or opted-in hybrid Qdrant search, and revision-validated SQL hydration. No automatic chat or indexing traffic is added.
- Document the timing boundary and operational requirements. Representative live quality, latency and load evidence remains pending.

### Lexical indexing OpenMetrics (1.18.47)

- Export aggregate chunk counts by lexical posting state through Nextcloud OpenMetrics. Labels contain only the fixed state vocabulary; no account, file, path or content identifiers are exposed. The metric performs one grouped read at scrape time and adds no writes to chat or indexing requests.

### Lazy advanced generation controls (1.18.46)

- Keep the standard admin landing page focused on aggregate indexing status. Load account identities and expose generation preparation, verification and optional vector migration controls only when an administrator opens the advanced section.
- Restore access to the existing generation-management interface without adding startup account enumeration or optional service probes.

### Mixed-state lexical retrieval (1.18.45)

- Use indexed token postings immediately while lexical backfill is running; query the prior `LIKE` path only for chunks whose postings are pending or unsupported, then merge and bound the tenant-scoped candidates.
- This makes catch-up progress useful to search before the final chunk is indexed. Exact-token semantics apply as individual chunks become indexed; representative quality and latency comparisons remain open.

### Off-path lexical index backfill (1.18.44)

- Keep file and generation indexing free of synchronous term-posting expansion. Chunk writes mark derived lexical state pending; a bounded, batched Nextcloud background job builds postings after the source write commits.


### Portable SQL lexical postings (1.18.43)

- Add an indexed, exact-token posting table for SQL lexical candidates and BM25 term frequencies. A bounded Nextcloud job builds postings off the file-index write path; source deletion removes derived rows.
- Gradually backfill existing chunks. Search combines indexed exact-token candidates with the prior SQL `LIKE` query for rows not yet indexed.
- Frozen-corpus quality, cross-database migration, and representative latency evidence remain pending.


### Compact native admin dashboard (1.18.42)

- Replace the account-by-account admin landing page with aggregate SQL index and scheduler counts; preserve the legacy overview endpoint for existing clients.
- Load optional vector-storage administration only after the native disclosure is opened, avoiding account enumeration and storage-status work on initial page load.


### One-pass lexical BM25 scoring (1.18.41)

- Tokenize each bounded candidate once and reuse exact Unicode term frequencies across query terms, avoiding repeated substring scans and partial-word matches.
- Frozen-corpus quality and latency comparison remain pending.

### Cached per-chunk vector magnitudes (1.18.40)

- Persist exact vector magnitudes beside chunks and reuse them during SQL cosine ranking; backfill existing rows gradually in bounded background work.
- Preserve exact ranking and the prior calculation for rows without valid cached metadata. Full-index dot-product cost and measured latency remain open.

### Durable account-erasure retries (1.18.39)

- Persist an encrypted cleanup identity and retry incomplete local erasure steps through a bounded Nextcloud background job. The owner write fence is established before index cleanup; retries continue to cover SQL, cache, AppData and per-user configuration failures.
- Report the aggregate retry backlog through Nextcloud OpenMetrics; successful local cleanup removes the retry record while remote generation deletion remains on its existing outbox.

### Reuse query-vector norm during SQL ranking (1.18.38)

- Validate and normalize the query-vector magnitude once per retrieval, then reuse it for each SQL cosine comparison. Dense rankings remain exact; this removes repeated query-side norm work from large-index scans.

### Native OpenMetrics backend gauges (1.18.37)

- Export aggregate index totals, vector generation counts, and durable vector outbox depth/age through Nextcloud's OpenMetrics exporter. Labels exclude account IDs, file metadata, prompts, provider URLs, and credentials.

### Lighter SQL dense candidate scans (1.18.36)

- Fetch only chunk IDs and embeddings while scanning large SQL indexes for dense candidates. Hydrate content, document IDs and provenance only for the bounded top set; ranking behavior and the full-coverage scan remain unchanged.

### Native admin overview simplification (1.18.35)

- Replace the instance-wide per-account indexing table with aggregate Nextcloud SQL totals and active search-path status. Per-account indexing controls remain in personal EVA settings; optional storage administration stays in its separate advanced page. Opening native administration no longer pings Ollama, materializes account names, or includes scheduler account identifiers.

### Generation-aware indexing reuse (1.18.34)

- Reuse a matching active SQL generation for normal file changes instead of provisioning a redundant full rebuild. Keep a deliberately selected Qdrant generation untouched. Seed generation-scoped embedding cache entries only from vectors just validated by the configured provider and only under the exact pinned model, endpoint, dimension and chunk identity, so bounded build and mutation workers can skip duplicate embedding requests.

### Legacy index SQL generation bootstrap (1.18.33)

- Automatically bootstrap the default SQL generation for enrolled accounts with an existing legacy index, even when no files changed during the current pass. A public-text probe pins the real embedding model and dimensions; existing file content is processed only by the bounded SQL background builder. Respect explicit opt-outs and Qdrant selection, and retry provider failures after a six-hour cooldown.

### Correlated chat timings (1.18.32)

- Generate a short-lived trace ID for each normal, streamed, and queued chat request and attach it to privacy-preserving chat, retrieval, provider, and slow-tool timing events. No prompts, file paths, account identifiers, or trace IDs are stored in long-lived history.

### Compact administration overview (1.18.31)

- Keep the default admin view focused on the Nextcloud SQL default and a short indexing summary. Move per-user reindex/reset controls, generation configuration, and optional external vector storage into a native disclosure.

### Resilient embedding cache (1.18.30)

- Temporarily bypass the distributed embedding cache for 15 seconds after a cache failure, avoiding repeated slow cache calls during an outage. Indexing and retrieval continue through uncached embeddings; cached values are retried automatically after the cooldown.

### Automatic encrypted chat SQL rollout (1.18.29)

- New and empty accounts enter the verified SQL chat path automatically. A scheduled Nextcloud background job migrates existing accounts in checkpointed batches, verifies each encrypted history, then enables SQL reads per account without requiring administrator setup.
- Keep the per-user AppData restore command as rollback. Existing encrypted sources remain in place; Qdrant remains optional and is not part of chat storage.

### Per-user encrypted SQL chat read pilot (1.18.28)

- Add a separate per-user SQL read flag. The migration command can enable SQL reads only after import and source verification, or restore AppData from SQL before disabling the flag.
- Route enabled chat reads through owner-scoped SQL; metadata lists use indexed keyset pages and chat content is decrypted only for the requested conversation or explicit content search. SQL remains encrypted and AppData can be restored for rollback.
- Add a paginated chat-list endpoint and native Nextcloud sidebar “Load more chats” action while preserving the existing full-list API for older clients.

### Encrypted SQL chat storage foundation (1.18.27)

- Add additive, owner-scoped tables for encrypted chat metadata, encrypted messages, and per-user migration checkpoints. The `occ eva_ai:migrate-chat-storage <user>` command imports in resumable batches and verifies SQL against the source snapshot without deleting or switching from AppData.
- Mirror current ChatStore changes transactionally into SQL at message granularity after AppData is saved; failed mirror writes leave AppData authoritative and invalidate the migration checkpoint.
- Add encrypted repository primitives for atomic chat snapshots, individual message writes, metadata pagination, and owner-scoped account erasure. No plaintext title, role, or message search indexes are introduced.

### Native Qdrant BM25 opt-in (1.18.26)

- Add per-generation native BM25 full-text indexing and dense+BM25 RRF for Qdrant 1.20+, while keeping the built-in SQL index and dense-only generations text-free by default.
- Require a generation-level text-payload opt-in plus a separate confirmation for every build start/resume; show that search queries are sent to Qdrant.
- Verify opted-in remote text against the exact SQL chunk before activation; chunk tombstones and generation erasure remove the remote text.
- Preserve filename/path context, quoted-phrase boosts, source/scope filters, exact SQL hydration, document diversification and SQL fallback.
- Update native settings, built bundles and privacy/operations/API docs. PHP tests and CI remain skipped per user instruction; frontend production build and PHP syntax checks passed.

### Optional Qdrant retrieval canary (1.18.25)

- Allow an administrator to explicitly activate a fully verified Qdrant generation for an enrolled account, with a one-action rollback to built-in SQL.
- Widen the persisted retrieval-mode column so the Qdrant canary survives Nextcloud upgrades on existing installations.
- Query Qdrant with tenant, generation and folder-scope filters; hydrate only current, exact-revision chunks owned by that account from Nextcloud SQL.
- Keep active source mutations on the legacy SQL fallback until their generation points are synchronized; remote search failures also fall back to SQL.
- Keep Qdrant optional and opt-in. SQL generation retrieval remains the automatic default; full performance, shadow/soak and database-matrix evidence remain open.

### Keyset dense retrieval scans (1.18.24)

- Replace large-index cosine scan offsets with stable chunk-ID keyset pages for both legacy SQL and active SQL generations.
- Keep scan work bounded to the snapshot's initial row count and stop when a page is empty, avoiding offset shifts when rows are concurrently deleted.
- Preserve exact full-coverage cosine ranking and candidate limits; this reduces database paging cost but does not remove PHP vector scoring or the full scan.

### SQL generation search cutover (1.18.23)

- Automatically activate a fully built, currently verified SQL generation for explicitly enrolled users.
- Route retrieval to ready generation chunks with the generation-pinned embedding model; use the legacy index whenever generation metadata is unavailable or source mutations are pending.
- Keep the previous generation and legacy chunks available for fallback; optional Qdrant generations are not activated by this SQL cutover.
- Show the effective SQL search path and active enrolled-account count in Nextcloud administration.
- Full-database performance, quality, cross-database, shadow/soak and rollback drills remain open.

### Active generation mutation worker (1.18.22)

- Consume active-generation source changes in bounded, resumable background slices with expiring leases and retry backoff.
- Reuse the generation-pinned embedding configuration and existing SQL/Qdrant chunk delivery safeguards.
- Keep changed documents hidden from a future generation read until their coalesced mutation completes; account erasure removes journal rows.

### Active generation mutation journal (1.18.21)

- Add a transactional, coalesced SQL journal for source creates and metadata changes affecting an active vector generation.
- Cancel queued generation upserts when their canonical source is deleted.
- Keep embedding and vector delivery out of the source mutation transaction; the bounded consumer is the next stack step.

### Automatic SQL generation verification (1.18.20)

- Automatically queue local verification when an enrolled SQL generation build is staged.
- Recover a missed build-to-verification handoff without retrying failed or cancelled verification.
- Keep verification bounded and SQL-only; this does not activate the generation or change search results.

### Automatic SQL generation bootstrap (1.18.19)

- Queue a bounded local SQL generation backfill after a successfully embedded batch for users explicitly enrolled in indexing.
- Record only the exact model used by a successful uncached embedding request; cache-only runs never infer generation identity.
- Keep legacy indexing and search active while the additive generation backfill runs asynchronously.

### Source metadata mutation recovery (1.18.18)

- Serialize indexed-source metadata updates through the owner fence before locking source rows, preserving the build worker lock order.
- Rewind eligible generation builds and revoke stale leases when an already indexed source changes; remove its prior generation chunks and manifest so verification only accepts the rebuilt source stamp.
- Preserve explicit pause/cancel/failure states while keeping completed-document progress accurate.

### Late source ordering during generation builds (1.18.17)

- Rewind a generation build when a late-committing source ID falls before its current in-flight document, even when it is still ahead of the last completed cursor.
- Revoke the active lease before the worker can advance past that source.

### Live generation build watermarks (1.18.16)

- Extend owned generation build snapshots when normal Nextcloud indexing creates a document during backfill; preserve an in-flight document and embedding lease when the new row is beyond the current cursor.
- Rewind and reclaim a build when a late-committing row falls behind its cursor, and re-open a staged build when new indexed content arrives.
- Recheck for work under the owner fence before marking a build staged, closing the race between finalization and concurrent document creation.
- Keep document contents out of the mutation metadata and perform no additional embedding work on chat requests.

### Canonical indexing deletions (1.18.15)

- Route normal stale-file, excluded-file, folder-prefix and successful replacement cleanup through the vector source deletion service.
- Commit Qdrant generation tombstones with canonical SQL deletion and remove SQL generation chunks with their source, while retaining the legacy-only fallback for isolated Indexer fixtures.
- Keep reset behavior and generation activation unchanged; indexing and chat do not make remote calls during cleanup.

### SQL generation builds (1.18.14)

- Add an app-local SQL backend for generation builds, with stable local target fencing, ready chunk revisions, SQL-only source cleanup and no Qdrant outbox writes.
- Verify SQL generations from their stored vectors, content hashes and source manifests without requiring a vector service; retain remote reconciliation for Qdrant generations.
- Default new OCC generation metadata to SQL and keep Qdrant explicit and optional. Normal indexing/search cutover remains a later stack stage.

### Bounded shadow comparison (1.18.13)

- Add an administrator-started, read-only comparison for already verified generations; SQL dense ranking remains the baseline and chat/search never call the shadow path.
- Reuse the generation-pinned embedding identity, enforce tenant/generation/scope filters, compare only IDs and revisions, and return aggregate overlap/latency metrics without persisting sample text or vectors.
- Bound query size, embedding/vector timeouts, concurrent probes, SQL rows and wall time; log aggregate metrics only and keep all retrieval/activation settings unchanged.

### Persisted generation verification (1.18.12)

- Add a resumable, owner-scoped background reconciliation for staged SQL chunks and exact Qdrant point identities, revisions, dimensions, source manifests, sampled vectors and live counts.
- Keep every network request outside SQL transactions, bound each tick and batch, and issue a persisted certificate only after the complete snapshot matches.
- Invalidate certificates atomically on source insertion, mutation or deletion; fence source writes against account erasure and expose native administrator progress plus an OCC command.
- Keep verification read-only: SQL remains the search path, no embedding request is made, and verification never activates a generation.

### Vector inventory contract (1.18.11)

- Add exact tenant/generation-scoped live counts and bounded point retrieval for the upcoming generation verification worker.
- Validate returned point ownership, revision, dense-vector dimension and finite vector values before a verifier can consume them.
- These APIs do not enable point delivery, search or generation activation.

### Background generation builds (1.18.10)

- Add explicit native administrator/OCC start, progress, pause/resume and cancel controls with durable document/chunk checkpoints and exclusive SQL leases.
- Keep source extraction and eight-input embedding batches outside SQL transactions; atomically commit chunks, journal intent and progress, preserving the legacy SQL index.
- Recheck native source access, generation/target/lease identity and personal index enrollment; reject stale processes and erase/export owned build metadata with the account lifecycle.
- Bound local PDF/Office conversions and stop Mail attachment work once the canonical index prefix is full. A staged pass does not activate search or replace full generation verification.

### Generation embedding identity (1.18.9)

- Add exact, bounded Ollama/OpenAI-compatible generation embedding requests with fresh SQL endpoint/key snapshots, transfer-time guards and strict model/vector validation.
- Reuse proven vectors across matching owned generations through a versioned cache family; never infer provenance from legacy/fallback entries.
- Add native administrator generation selection and an explicit public-text model/dimension check, plus an OCC equivalent. Metadata reads do not probe providers; backfill and retrieval activation remain unavailable.

### Chat persistence corrections (1.18.8)

- Save completed questions and answers in one revision-guarded, idempotent request and one protected encrypted-file write, including confirmation placeholders and stopped partial answers.
- Bound history-write waits to 15 seconds and show an explicit warning when persistence cannot be confirmed; keep the composer busy until regeneration and stopped-answer saves settle.
- Reject late regeneration tokens instead of appending their answers after newer messages.
- Restore copy/regenerate actions immediately after streamed completion and prevent the copy button from intercepting regeneration clicks.

### Backend migration foundations (1.18.0–1.18.3 schema)

- Add immutable, user-owned vector-generation metadata and an explicit OCC preparation command.
- Keep SQL retrieval and legacy embeddings as the installation default; no external database is activated.
- Add optional vector-store/filter contracts and account cleanup for local generation metadata.
- Add an opt-in generation-erasure consumer with fresh instance flags, grace deferral and transfer-time lease/status checks; leave chunk writes disabled.
- Add a durable vector-intent journal and encrypted target registry; retain original target identity for account-erasure work without enabling remote chunk replication.
- Bound per-user chunk cleanup and fix reset ownership ordering.
- Add an optional, disabled Qdrant dense adapter with encrypted instance credentials, bounded operations and generation/tenant filters; SQL indexing and reads remain active.
- Fence generation creation/binding before account erasure, preserve the block across cleanup failures and expose ownership state in both native administration surfaces.
- Add native optional-storage connection configuration and explicit checks through a dedicated administrator page; keep search cutover unavailable.
- Require point revisions and terminal chunk tombstones in the optional adapter; point producers/consumers and rollout verification remain pending.
- Add an isolated building-generation SQL writer with atomic upsert intent, current-source stamps and an indexed unique chunk slot; preserve legacy read/count isolation and show the offline preparation count in both admin surfaces. Backfill and automatic point delivery remain unavailable.

### Reliability and documentation

- Share canonical Files/Mail/Talk text extraction between indexing and generation planning; require exact source hashes, bounded file-stream reads and immutable chunk settings before rebuilding.
- Stream chunk construction, stop excessive overlap at an explicit generation budget and keep oversized headings/retained overlap within the model input size.
- Skip optional PDF/Office converters cleanly when no executable is installed.

- Fix native account/index cleanup aborting on an unsupported SQL QueryBuilder method; leave deleted-home removal to Nextcloud core and add a real account-delete/retry drill.

- Add opt-in prepared-vector point delivery with native admin consent, fresh source/owner/target/lease guards, terminal tombstones and revision-bound acknowledgement; keep backfill and search cutover unavailable.

- Preserve successful nullable-error response bodies instead of turning them into failures; render structured file-context errors as readable messages.

- Keep chat busy until ordered history writes finish, preserve bounded writes across navigation and warn before leaving unfinished work; prevent a completed response from being queued again as background generation.

- Keep browser API and streaming endpoints on the current origin, including trusted local aliases and subdirectory installations, and restore missing storage-settings translation keys.

- Invalidate prepared vector entries atomically when source metadata changes, including folder renames and forced reindexing, without re-embedding or interrupting legacy SQL retrieval.

- Journal optional vector-point deletions atomically with canonical chunk/document removal, including replacements and deferred index reset; preserve SQL-only installation and keep remote point cleanup queued until its consumer is available.

- Keep prompt-library dialogs reusable, retain unsaved provider model edits, announce indexing progress and ignore stale chunk responses after document refreshes.
- Persist generation-erasure grace independently of retries and register optional-storage targets safely under concurrent requests.
- Record benchmarks with the exact checked query vector, accept source-aware Mail/Talk paths and preserve timings for failed retrieval stages.
- Restore the background-runs page route and retain the backend analysis with a page-by-page implementation map.

- Fix oversized chat request lock keys and release coordination before terminal stream events; distinguish genuine contention from coordination failures.
- Remove superseded dated reviews, the old 2.0 roadmap and duplicate RAG baseline document; consolidate current guidance and remove stale passing-test counts.

### Dependency security

- Update DOMPurify, Markdown-it, follow-redirects and fast-uri to patched versions, and raise the direct Markdown-it and DOMPurify minimums.

### Focused workspace

- Replace the dashboard with a direct message input and shared recent chats.
- Move chat exports and prompt history into native Nextcloud dialogs and actions.
- Split settings into task-based sections with deferred integration loading.
- Add a provider profile form with service templates and separate encrypted keys.
- Support explicit no-key authentication for local compatible AI servers.
- Add a lightweight index-progress endpoint and release chat resources on navigation.
- Remove obsolete navigation handlers and restore metrics/background-run rendering.
- Add user, provider, performance, migration and troubleshooting guides.


### Image generation

- Generate up to four images from an OpenAI-compatible image model, then preview or download them from the user's EVA Files folder.
- Add per-user request limits and keep generated images scoped to their owner.

### Chat exports

- Store message timestamps and the model used for assistant replies, with export controls to include or omit those details across Markdown, text, HTML, DOCX, PDF and batch archives.
- Filter single-chat and batch exports to an inclusive date range; messages without timestamps are omitted when a date filter is active.
- Let users optionally include their Nextcloud display name in exported conversations; it is excluded by default.

### Usage metrics

- Estimate model costs from per-user USD rates entered per provider and model; leave the estimate unconfigured when rates are unknown. Print the dashboard as a PDF report.
- Include estimated costs in metrics CSV exports and document the calculation and its limits.

### EVA tool plugins

- Let each user enable or disable discovered third-party EVA tools from Settings; disabled tools are removed from model discovery and rejected at execution.

## [1.17.12] - 2026-09-29

### Tool executor architecture

- Move time, server status, weather, web discovery, activity, and sticker tools into dedicated registry executors.
- Keep sticker files in the user's EVA folder and remove a duplicate weather-code assignment.

## [1.17.11] - 2026-09-29

### Tool executor architecture

- Move Nextcloud capability discovery, route learning, and confirmation-gated app API calls into a dedicated executor.
- Preserve same-origin route checks, credential redaction, and external connector alias routing.

## [1.17.10] - 2026-09-29

### Tool executor architecture

- Move comments, system tags, and file version operations into a dedicated metadata executor.
- Keep comment bounds, tag visibility and assignment checks, and file ownership checks inside the domain executor.

## [1.17.9] - 2026-09-29

### Tool executor architecture

- Move external connector discovery, configuration, diagnostics, and bounded calls into a dedicated executor.
- Preserve connector aliases used by the generic Nextcloud app API tools.

## [1.17.8] - 2026-09-29

### Tool executor architecture

- Move file, notes, bounded search, learned file locations, ownership checks, and personal knowledge updates into a dedicated executor.
- Keep file search bounds, ownership safety, and content size limits in the domain executor.

## [1.17.7] - 2026-09-29

### Tool executor architecture

- Move CardDAV contact and Nextcloud profile tools into a dedicated domain executor.
- Preserve writable address book checks, shared/system book protection, and account property verification behavior.

## [1.17.6] - 2026-09-29

### Tool executor architecture

- Move Nextcloud Talk and explicitly enabled terminal tools into dedicated domain executors.
- Preserve per-user room access, terminal opt-in, and the existing command safety boundaries.
- Add focused dispatch and disabled-by-default regression coverage.

## [1.17.5] - 2026-09-29

### Tool executor architecture

- Move calendar/task, mail, and share tool dispatch into domain-specific executors registered through the tool registry.
- Add focused domain dispatch and error-boundary regression coverage.

## [1.17.4] - 2026-09-29

### Scheduled briefings

- Add editable briefing types and delivery through notifications, the instance mailer, or a user-authorized Talk room.
- Add queued run-now actions and a private 50-entry delivery history with partial/failure outcomes.

## [1.17.3] - 2026-09-29

### Prompt templates

- Add encrypted per-user prompt templates with variable substitution, personas, usage counts, editing, import, and export for sharing.
- Add the Nextcloud Browserslist config as a direct build dependency so clean installs can run the frontend build.

### Compatibility and CI

- Add pull-request app lifecycle tests against real Nextcloud 30, 33, and 35
  installations, including `occ app:enable`, `occ app:check-code`, route
  registration, and the PHPUnit suite.
- Keep the npm package version synchronized with the current app version and
  use the pinned Node version for release builds.
- Document the complete CI matrix and local equivalents in `docs/CI.md`.

## [1.17.2] - 2026-09-29

### Chat feedback

- Add persistent helpful/not-helpful reactions and bookmarks to assistant
  answers, plus bookmark filtering, feedback metrics, and export support.

## [1.17.1] - 2026-09-29

### Chat organization

- Add chat tags with folder and tag filters, drag-and-drop folder assignment,
  folder colors, and folder rename/delete controls.

## [1.17.0] - 2026-09-29

### API integrations

- Add user-managed, hash-only API keys with one-time secret display, scopes,
  optional expiry and IP restrictions, revocation, and per-key usage/rate limits.
- Add a bearer-authenticated external API scoped to the key owner; external chat
  cannot execute tools or mutating actions.

## [1.16.99] - 2026-09-22

### Milestone 1.7.0: Security and product boundaries

- Encrypt new and updated chat-history payloads at rest with Nextcloud's
  `ICrypto` service, while keeping legacy plaintext stores migratable.
- Validate and import chat-history backups without overwriting existing chats.
- Add per-user chat and indexing safeguards, bounded retrieval behavior, and
  clearer operational documentation across the completed milestone work.
- Close the milestone's remaining enhancement proposals with documented
  architecture decisions where the current provider and UI contracts do not
  support a safe partial implementation.

## [1.16.98] - 2026-09-22

### Milestone 1.6.0: Performance and reliability

- Bound document and chunk state reads with deterministic pagination and retrieval limits.
- Serialize dirty-index queue mutations and surface background-chat lock failures instead of silently dropping work.
- Add chat-store recovery from the last valid payload after an interrupted write.
- Bound Ollama process-local caches and handle concurrent Talk room state creation safely.
- Escape user-provided LIKE wildcards in document and chunk search.
- Bound calendar task results and add the composite chunk pagination index migration.
- Improve AppConfig counter increments with shared locking to prevent lost updates.

## [1.16.97] - 2026-09-22

### Maintenance and reliability

- Complete Milestone 1.5.0 fixes across indexing, Talk, provider diagnostics, bootstrap handling, API logging, Docker installation guidance, and PageController maintenance.
- Add structured logging for optional bootstrap failures, Assistant tool failures, Ollama, Groq, OpenAI-compatible providers, and dashboard summary errors.
- Improve Docker installation guidance for unwritable Nextcloud temporary directories.
- Deduplicate shared PageController bundle and metadata setup.


All notable changes to **EVA (eva_ai)** are documented here.
Format: [Keep a Changelog](https://keepachangelog.com/en/1.1.0/); the project
follows [Semantic Versioning](https://semver.org/).

## [1.16.96] - 2026-09-17

### Hotfix: Restore native Nextcloud Assistant integration

- Fix `AgentInteractionProvider` using wrong tool surface (`SURFACE_WEB`
  instead of `SURFACE_TASKPROCESSING`), which caused the LLM to receive tools
  not allowed in the TaskProcessing context on NC35.
- Add missing `output_attachments` key to `MultimodalChatWithToolsProvider`
  required by the NC35 multimodal chat task type.
- Add missing `output_attachments` and `sources` keys to
  `MultimodalContextAgentProvider` required by the NC35 multimodal agent
  task type.

These three issues collectively broke the native Nextcloud Assistant
integration with EVA AI on Nextcloud 35.

## [1.16.95] - 2026-09-14

A major release that transforms EVA from a RAG chat tool into a full multimodal
AI assistant with vision, speech, audio, image generation, a plugin system, and
deep Nextcloud integration.

### Multimodal & Vision

- **Image analysis in Assistant tasks.** A new bounded `core:analyze-images`
  provider reads Nextcloud image files and sends them to the configured Ollama
  vision or OpenAI-compatible model. Native Ollama image messages are preserved
  and translated to OpenAI-compatible format for remote providers.
- **Image generation.** A bounded `core:text2image` provider for configured
  OpenAI-compatible image APIs. Generated images are stored in the user's `EVA`
  folder with returned Nextcloud file IDs.
- **Sticker tool.** A confirmation-gated `create_sticker` chat tool generates
  PNG stickers from text prompts and saves them to the user's `EVA` folder.
- **OCR.** A local OCR provider for image/PDF TaskProcessing inputs, reusing
  EVA's Tesseract safeguards and per-user file permissions.
- **Multimodal chat.** `core:text2text:multimodal-chatwithtools` supports
  bounded image attachments (up to 4 files, 12 MB total) with the central EVA
  tool policy.
- **Multimodal ContextAgent.** `core:contextagent:multimodal-interaction` with
  bounded, permission-checked image attachments while preserving EVA's
  confirmation workflow.

### Audio & Speech

- **Audio transcription and subtitles.** `core:audio2text` and
  `core:audio2text:subtitles` providers using configurable OpenAI-compatible
  audio endpoints, with a 25 MB input limit and per-user file permissions.
- **Text-to-Speech.** Configurable OpenAI-compatible TTS output stored as a
  Nextcloud audio file.
- **Audio-to-audio translation.** Transcribe, translate, and synthesize with
  bounded provider calls.
- **Audio chat.** `core:audio2audio:chat` transcribes a voice message, answers
  with the configured chat model, and saves the spoken response.
- **ContextAgent audio.** `core:contextagent:audio-interaction` routes bounded
  voice input through the confirmation-aware EVA agent.

### Provider Configuration

- Modality-specific profile fields (`image_model`, `audio_model`,
  `tts_model`, `tts_voice`) are now surfaced in Settings so image/audio
  providers can be configured without guessing JSON keys.
- Guard native TaskProcessing provider registration by the availability of the
  corresponding Nextcloud core task type, preventing Nextcloud 34 dashboard
  failures on newer optional task types.

### Terminal & Tool System

- **Native confirmation forms** for terminal commands and command sequences with
  bounded interactive `stdin` input and per-command prompt support.
- **Terminal command sequences** can run up to five bounded commands in order,
  with redacted per-command results and timings in Agent runs.
- **Terminal traces** expand automatically in live chat so confirmed commands
  are easier to audit, with exposed execution timeouts.

### Connector & Plugin System

- **Generic connector discovery** probes common OpenAPI and Swagger YAML paths
  in addition to JSON descriptions, without requiring PHP `ext-yaml`.
- **Schema-free GraphQL connectors** are discovered through safe GET probes and
  learned as confirmation-gated POST operations.
- **OpenAPI YAML discovery** works without the optional PHP `ext-yaml`
  extension through the bundled Symfony YAML parser.
- **Plugin safety hardening.** Mutating or destructive plugins are always
  confirmation-gated. Duplicate plugin tool names can no longer silently
  replace earlier implementations. All five execution surfaces are now
  supported, including RAG and task-processing proposal runs.
- **Plugin metadata** is exposed in Settings: risk level, execution surfaces,
  and confirmation requirements.
- **Connector presets** for Immich (X-API-Key) and Vaultwarden (Bearer) with
  security-focused documentation and recipes.
- **Connector route learning** with automatic refresh of stale discovery,
  validated path variables, and authenticated endpoint probing.
- **Custom OpenAPI schema URLs** for connectors with safe path parameter
  resolution.

### Talk Integration

- **Read and write Talk conversations** via `list_talk_rooms`,
  `read_talk_chat`, and `send_talk_message` tools. Messages are posted as the
  signed-in user with no bot label.
- **Focused Talk bots** for research, calendar, mail, and files, preventing
  duplicate responses.
- **Email summarization** through the Nextcloud Mail app.

### Search & Indexing

- **Nextcloud Unified Search integration.** EVA's indexed file knowledge is
  searchable from the Nextcloud search bar with live VFS permission checks and
  direct links back to Files.
- **Direct file search** now searches unindexed Office documents and reports
  bounded diagnostics (nodes visited, documents extracted).
- **Index lock recovery** prevents stale worker locks from blocking indexing.
- **Partial results** on folder errors: accessible folders are returned even
  when a nested remote folder cannot be listed.

### Dashboard

- **EVA starters** on the Nextcloud Dashboard with focused entry points for
  common tasks.

### Performance & Security

- Memory bounds on index traversal, connector batches, and background queue
  scans.
- CPU spike prevention for local embeddings on cloud chat requests.
- Session lock release during long chat requests.
- Bearer token and credential handling hardened: secrets are encrypted and
  never returned in settings or exports.
- CSP-compatible native Nextcloud controls throughout Settings.
- Third-party plugin output centrally bounded with credential redaction.

### Bug Fixes

- Talk chat histories are now properly indexed (previously threw silently on
  every room).
- Long Talk messages no longer break room indexing.
- Google News redirect links are filtered to prevent consent interstitials.
- Browser renderer now correctly reports availability and searches the right
  directory.
- Connector credentials are preserved on blank edits and properly
  re-discovered on reconfiguration.
- Shared calendars are included through canonical CalDAV ACLs.
- Stale chat locks are recovered reliably.
- Settings controls remain visible after rebuild.

### Documentation

- Complete external service plugin recipes for Immich and Vaultwarden with
  ACL, secret-handling, and test guidance.
- Terminal prompt guidance and connector quick-setup labels in both modern
  JSON and legacy JavaScript translation catalogs.
- App store screenshots and polished listing.

## [1.16.82] - 2026-09-14

### Image analysis in Assistant tasks

- Add a bounded `core:analyze-images` provider that reads permitted Nextcloud image files and sends them to the configured Ollama vision or OpenAI-compatible model.
- Preserve native Ollama image messages and translate them to OpenAI-compatible vision content for remote providers.

## [1.16.83] - 2026-09-14

### Image generation in Assistant tasks

- Add a bounded `core:text2image` provider for configured OpenAI-compatible image APIs.
- Store returned images in the user's `EVA` folder and return their Nextcloud file IDs to the Assistant.

## [1.16.84] - 2026-09-14

### Audio transcription and subtitles

- Add `core:audio2text` and `core:audio2text:subtitles` providers using configurable OpenAI-compatible audio endpoints.
- Enforce per-user file permissions and a 25 MB input limit; subtitle files are stored in the user's `EVA` folder.

## [1.16.85] - 2026-09-14

### Speech generation and audio translation

- Add configurable OpenAI-compatible Text-to-Speech output stored as a Nextcloud audio file.
- Add audio-to-audio translation by transcribing, translating, and synthesizing the result with bounded provider calls.

## [1.16.86] - 2026-09-14

### Audio chat

- Add `core:audio2audio:chat`: transcribe a voice message, answer with the configured chat model, and save the spoken response in the user's `EVA` folder.

## [1.16.87] - 2026-09-14

### Multimodal tool chat

- Add `core:text2text:multimodal-chatwithtools` with bounded image attachments and the existing central EVA tool policy.
- Non-image attachments remain auditable filename/type context; image bytes are limited to four files and 12 MB total.

## [1.16.88] - 2026-09-14

### ContextAgent audio

- Add `core:contextagent:audio-interaction` by routing bounded voice input through the existing confirmation-aware EVA agent, then returning a spoken response and action metadata.

## [1.16.89] - 2026-09-14

### Multimodal ContextAgent

- Add `core:contextagent:multimodal-interaction` with bounded, permission-checked image attachments while preserving EVA's confirmation workflow.

## [1.16.90] - 2026-09-14

### Provider configuration

- Document and surface modality-specific profile fields (`image_model`, `audio_model`, `tts_model`, `tts_voice`) in Settings so image/audio providers can be configured without guessing JSON keys.

## [1.16.91] - 2026-09-14

### Sticker tool

- Add the confirmation-gated `create_sticker` chat tool for configured OpenAI-compatible image providers.
- Generated stickers are saved as PNG files in the user's `EVA` folder with a returned path and file ID.

## [1.16.81] - 2026-09-14

### OCR in Assistant tasks

- Register a bounded local OCR provider for image/PDF TaskProcessing inputs, reusing EVA's existing Tesseract safeguards and per-user file permissions.

## [1.16.80] - 2026-09-14

### More Assistant task types

- Add a local emoji-generation provider alongside the new improve, simplify and formalize providers.

## [1.16.79] - 2026-09-14

### More Assistant task types

- Register local EVA providers for text improvement, simplification and formalization so the Assistant can use these Core task types without an external provider.

## [1.16.78] - 2026-09-14

### Index lock recovery

- Recover a future-TTL lock when the user has an idle, explicitly cancelled run, preventing a stale worker lock from blocking indexing until its TTL expires.

## [1.16.77] - 2026-09-14

### Tool visibility

- Open terminal tool arguments and bounded results automatically in the live chat trace so confirmed commands are easier to audit.

## [1.16.76] - 2026-09-14

### Terminal confirmations

- Expose the bounded timeout in terminal confirmation forms so users can
  review the per-command execution limit before approving it.

## [1.16.75] - 2026-09-14

### Terminal confirmations

- Added native confirmation forms for terminal commands and command sequences.
- Users can review or provide bounded interactive `stdin` input before EVA
  executes a confirmed command; sequences accept JSON arrays for commands and
  per-command prompt input.

## [1.16.74] - 2026-09-14

### Documentation and localization

- Added the terminal prompt guidance and connector quick-setup labels to both
  modern JSON and legacy JavaScript translation catalogs.
- Corrected the architecture documentation to describe the implemented web
  search providers and their explicit opt-in and source-grounding behaviour.

## [1.16.73] - 2026-09-14

### Documentation

- Added concrete, security-focused Immich person-search and Vaultwarden
  metadata-plugin recipes, including ACL, secret-handling and test guidance.

## [1.16.72] - 2026-09-14

### Added

- External connector settings now include native quick-setup presets for
  Immich (`x-api-key`) and Vaultwarden (Bearer), alongside existing examples.

## [1.16.71] - 2026-09-14

### Added

- Settings now explicitly explain bounded `stdin` support for confirmed
  interactive terminal prompts.

## [1.16.70] - 2026-09-14

### Fixed

- Direct file search now preserves matches from accessible folders when a
  nested remote or permission-restricted folder cannot be listed, reporting a
  bounded partial result instead of failing the whole search.

## [1.16.69] - 2026-09-14

### Added

- Generic connector discovery now probes common OpenAPI and Swagger YAML paths
  in addition to JSON descriptions.

## [1.16.68] - 2026-09-14

### Fixed

- Connector discovery now resolves safe OpenAPI `servers.url` path variables
  from declared defaults, while rejecting unresolved or unsafe values.
- Added regression coverage for templated API prefixes.

## [1.16.67] - 2026-09-13

### Fixed

- Third-party EVA plugin results are now centrally bounded and credential-shaped
  fields are redacted before chat or Agent-run persistence.
- Added regression coverage for oversized and sensitive plugin output.

## [1.16.66] - 2026-09-13

### Fixed

- Direct search now reads unknown octet-stream text files once, avoiding
  duplicate remote-storage reads and reducing peak memory during unindexed
  searches.

## [1.16.65] - 2026-09-13

### Added

- Terminal command sequences can now provide one bounded prompt input per
  command, with the same EOF, timeout, allowlist and confirmation safeguards.

## [1.16.64] - 2026-09-13

### Added

- Confirmed terminal commands can receive bounded prompt input through
  `stdin`; input is closed with EOF and redacted from persisted traces.
- Documented terminal input safety limits and confirmation requirements.

## [1.16.63] - 2026-09-13

### Fixed

- GraphQL discovery now takes precedence over generic runtime-route detection, so a `405` probe persists the validated POST body schema instead of a misleading GET route.

## [1.16.62] - 2026-09-13

### Added

- Schema-free GraphQL connectors are now discovered through safe GET probes and learned as confirmation-gated POST operations with validated query bodies.
- Added regression coverage and connector documentation for GraphQL services.

## [1.16.61] - 2026-09-13

### Documentation

- Documented direct unindexed search bounds, cache refresh behavior and coverage diagnostics.

## [1.16.60] - 2026-09-13

### Documentation

- Documented the upgrade invariant: stale EVA runtime jobs are stopped, while existing documents, chunks, embeddings, settings and original files are preserved.

## [1.16.59] - 2026-09-13

### Fixed

- Third-party EVA plugins can now explicitly support all five execution surfaces, including RAG and task-processing proposal runs; unsupported surfaces remain rejected centrally.
- Added regression coverage for surface registration and documented the complete surface model.

## [1.16.58] - 2026-09-13

### Improved

- The EVA extensions panel now exposes each plugin's risk level, execution surfaces and confirmation requirement alongside its schema.

## [1.16.57] - 2026-09-13

### Improved

- Agent Runs now show each tool invocation as a structured trace with step number, phase, status, timestamp, duration, arguments and bounded result/error blocks.
- Trace summaries include the total tool execution time, making slow commands and connector calls easier to identify.

## [1.16.56] - 2026-09-13

### Improved

- Direct searches now report how many filesystem nodes were visited and how many unindexed documents were extracted, making bounded or incomplete searches diagnosable.

## [1.16.55] - 2026-09-13

### Fixed

- External connector calls now refresh stale or incomplete endpoint discovery once before reporting an unknown route, while retaining exact-route matching and confirmation gates.
- Added regression coverage for the self-learning connector refresh path.

## [1.16.54] - 2026-09-13

### Fixed

- Plugin tools with mutating or destructive risk are now always confirmation-gated, even if a third-party definition incorrectly opts out.
- Duplicate plugin tool names no longer allow a later app to silently replace the first registered implementation.
- Added regression coverage for the plugin safety boundary and deterministic registration order.

## [1.16.53] - 2026-09-13

### Added

- OpenAPI YAML discovery works without the optional PHP `ext-yaml` extension
  through the bundled production Symfony YAML parser.
- Connector discovery status is visible in Settings, including the learned
  source and timestamp.
- Generic connectors honor learned JSON, URL-encoded form and multipart request
  bodies while retaining confirmation and host-boundary checks.
- Confirmed terminal command sequences can run up to five bounded commands in
  order, with redacted per-command results and timings in Agent runs.
- Tagged releases now build a production `eva_ai-X.Y.Z.tar.gz` archive with
  Composer runtime dependencies and the compiled frontend.

## [1.16.4] - 2026-09-13

### Fixed

- Includes the complete activation/boot performance fixes and all post-1.16.3 improvements.

## [1.16.3] - 2026-09-13

### Added

- Native XLSX generation from CSV/tabular content.

## [1.16.2] - 2026-09-13

### Added

- Safe agent execution traces, Nextcloud file picker support and valid DOCX generation.
- Connector route learning and expanded API discovery fallbacks.

### Fixed

- App activation no longer performs large synchronous index-table deletes.

## [1.16.1] - 2026-09-13

### Improved

- Reorganised Settings into clearly separated, linkable sections with a sticky quick navigation.
- Clarified connector fields and bearer-token handling; secrets remain encrypted and are never returned.

### Fixed

- On upgrade, EVA-owned queued jobs, scheduler state, index claims and agent snapshots are reset so stale work from an older version cannot continue.
- EVA background jobs are re-registered with the current configuration after deployment.

## [1.16.0] - 2026-09-13

### Added

- **Multiple AI provider profiles:** configure up to 20 OpenAI-compatible
  endpoints with independent IDs, names and models, then select them directly
  in EVA Settings. API keys remain encrypted per user and are never returned
  in settings or exports.
- Provider profile validation, documentation and localized settings labels.

### Fixed

- Background agent runs now reschedule themselves while work remains, and the
  status poll wakes a missed worker tick so queued messages continue promptly.

## [1.12.0] - 2026-09-12

### Added

- **EVA can read and write Nextcloud Talk conversations on request.** Three new
  tools work from the web chat and from the Nextcloud Assistant:
  `list_talk_rooms` (the conversations the signed-in user is in, most recently
  active first), `read_talk_chat` (the recent messages of one room, oldest first,
  dated and attributed) and `send_talk_message` (posts a message into one of
  those rooms **as the signed-in user**, with no bot label). The index is a
  snapshot; these tools answer "what did we agree in the project room?" from the
  conversation as it is now, including parts that were never indexed.
- `talk_write_enabled`: a per-user switch (personal settings, "Let EVA post to
  Nextcloud Talk for me") that allows posting. Off by default, because a message
  written in somebody's name is an act rather than a lookup. Reading a chat needs
  no switch.
- The system prompt describes the Talk tools, so a chat question reaches for
  `read_talk_chat` instead of guessing from the index, and it mentions posting
  only once the user has enabled it.

### Security

- **A room reference is never a room lookup.** A name, a token or an id from the
  model is matched against the rooms Talk reports for that user, so a prompt
  naming somebody else's conversation resolves to nothing. An ambiguous name
  returns the candidates instead of picking one; reading re-checks membership at
  read time and fails closed; posting resolves the user's participant record and
  is refused when they are not in the room.
- Posting is gated at the policy boundary (`ToolPolicy`), not only in the
  service: while the switch is off the tool is absent from every surface, blocked
  at dispatch and skipped in the agent proposal phase. It is also not offered on
  the Talk surface itself, where the bot would otherwise post into the room as the
  person who just asked it a question.
- The Talk tools are hidden entirely on an instance without Talk, instead of
  being offered and failing at call time.

### Documentation

- [docs/TALK-INDEXING.md](docs/TALK-INDEXING.md): a section on the live read and
  write path - how a room is resolved, why posting is opt-in, and the `occ`
  commands that read a room and post a message by hand.
- [TOOLS.md](TOOLS.md): the three Talk tools with their parameters, and a note
  that `send_talk_message` is the only tool that acts in the user's name in a
  place other people can see.

## [1.11.0] - 2026-09-12

### Fixed

- **Talk chat histories were never indexed.** Every transcript threw
  `Call to a member function getInt() on null` (a configuration read from a
  property that does not exist), the pass caught it per room and reported
  "processed: 0" without an error, so the feature looked enabled and had never
  stored a single message. Found on a live instance; the log line was
  `Undefined property: TalkTranscriptService::$config`.
- **A room with one long message was unreadable.** The transcript was built
  through Nextcloud's Comments API, which validates a comment against a
  1000-character limit *while reading it*, while Talk accepts much longer
  messages - EVA's own Talk answers already exceed it. One such message made the
  whole room throw and be skipped. The rows are now read directly, with the same
  filters, so no message length can silence a room.
- **A room with nothing but machinery is no longer stored.** A changelog room or
  a room holding only the "conversation created" line produced a header-only
  document that was searchable as an empty room.
- **An abandoned index run blocked indexing for good.** A worker killed mid-run
  leaves its claim behind, and every later manual run and cron pass answered
  "already running" while nothing was running. The rule that ends such a run now
  lives in one place (`AppConfig::recoverAbandonedRun()`) and is used by every
  entry point; it used to be written out four times with different details.
- **Pictures from the web were shown as links.** Nextcloud's own image policy is
  `img-src 'self' data: blob:`, so a correct markdown image in an answer was
  blocked by the browser and degraded to a link. Both pages that render answers
  now allow remote pictures - an image the answer embeds is the whole point of
  the picture feature - while the pictures themselves stay constrained: no
  referrer is sent and they load lazily.

### Added

- `occ eva_ai:talk <user>` reports Talk availability, the effective settings,
  every room with its readable message count and its stored document, and can
  run the pass (`--index`) and prove recall (`--room <id> --ask "<question>"`).
- [docs/TALK-INDEXING.md](docs/TALK-INDEXING.md): the whole path - live context
  versus indexed history, what is deliberately left out, where the data is
  stored, how membership is enforced at answer time, and what each failure looks
  like.
- The assistant now shows pictures without being asked when the topic is
  something visible (a product, device, place, building, event, person, animal,
  dish or artwork): a web search about such a subject also looks for pictures and
  embeds two to four of them.

## [1.10.2] - 2026-09-12

### Fixed

- **Google News links are no longer fetched or rendered.** They are redirect
  links that resolve to Google's consent interstitial, not to the article: a live
  probe returned `consent.google.com`, titled "Before you continue", with ~1,400
  characters of cookie notice. Three such results in one news search consumed the
  entire 26-second render budget and produced nothing, and the interstitial text
  could otherwise have been quoted as if it were the article. They stay in the
  result list as headline references - the publication and date are real
  information - but the URL policy now refuses aggregator and consent hosts on
  every fetch and render path, including a redirect that lands there.

## [1.10.1] - 2026-09-12

### Fixed

- **Browser rendering reported itself ready when it could not work.** Playwright
  ships as an npm package that downloads its browsers separately, so installing
  the package alone leaves a feature that looks available, is silently never
  used, and costs a process spawn per page for nothing. The settings page now
  checks for a Chromium build as well and reports the one missing piece, and
  `web_search_browser_browsers_path` points the app at a browser installed
  somewhere other than the web server account's home directory.
- **The renderer now searches the directory that was actually checked.** The web
  server's environment usually has no `HOME`, so a child process could look in a
  different place than the app had just verified. The browsers path is pinned for
  the renderer, which makes the diagnosis and the execution agree by construction.

### Added

- `occ eva_ai:browser` reports what the server has (Node.js, renderer script,
  browsers path, Chromium build, page timeout) and renders the URLs it is given,
  so "can this server read JavaScript pages" is answerable from the shell and
  usable as a deployment check; it exits non-zero when rendering is not usable.
- The admin test search states how many of its result pages needed the browser,
  which is the one thing a result list cannot show: a setting that is on and
  never used looks exactly like one that is working.
- [docs/BROWSER-RENDERING.md](docs/BROWSER-RENDERING.md): the install commands
  for Node.js, Playwright and Chromium, how to verify each step, and what each
  failure message means.

## [1.10.0] - 2026-09-12

### Added

- **Web search reads pages that need JavaScript.** A plain HTTP request reads the
  bytes a server sends; it cannot run the page's scripts, so for a growing share
  of the web it sees an empty shell - and an answer built from a shell is a guess
  presented as a quotation. With the new `web_search_browser` setting on, a page
  whose text did not arrive is loaded in a headless Chromium
  (`bin/render-page.mjs`) and read through the same extraction as any other page.
  Measured on real sites: `reddit.com/r/nextcloud/` returns no readable text at
  all statically and 20,177 characters through the browser, while a site that
  already delivers its article is never rendered at all. To stay inside a chat
  turn, only pages under 400 characters of static text are rendered, at most four
  per search, in a single browser process.
- The admin settings page reports whether the server can actually run it, and
  names the missing piece (Node.js, the Playwright package, or the executable
  path) instead of offering a switch that would quietly do nothing. `occ`
  config keys: `web_search_browser`, `web_search_browser_node`,
  `web_search_browser_timeout`.

### Security

- Browser rendering is held to the same URL policy as every other fetch, applied
  on the way in *and* to the address the browser finally settled on: a public URL
  that redirects to an internal address has its content discarded, and a page
  that cannot load is not a way to reach the local network. Content is only ever
  read after both checks pass.

## [1.9.1] - 2026-09-12

### Fixed

- **An answer source with nothing to open no longer looks like a link.** An
  indexed mail message or Talk room has no page in the file tree, so the source
  list fell back to `href="#"` - a link that appears clickable and only jumps to
  the top of the page. Such a source is now named as plain text, while files and
  web pages keep their link and the web badge.
- **Indexed mail and indexed Talk histories can no longer delete each other.**
  Both live in a synthetic negative file-id space, so a reconciliation pass that
  selected every negative id handed one producer's rows to the other; each pass
  now selects its own `source`. Related boundaries: an empty mailbox is no longer
  read as "every message was deleted" (which would wipe the mail index when the
  Mail app is merely unreachable), and a pass bounded by `talk_index_max_rooms`
  no longer drops rooms outside the bound.
- **A Talk transcript stops being quoted the moment the user leaves the room.**
  Room membership is re-checked at answer time, not only at index time, and an
  unverifiable membership fails closed and purges the stale transcript.
- **The Talk bot no longer goes silent on a decorated answer.** The yes/no
  classification now reads the word rather than the first characters, so
  `**Ja**`, `"yes"` and `1. Yes, ...` are answers instead of refusals, while a
  clear no still keeps the bot quiet.

## [1.9.0] - 2026-09-12

### Added

- **Image search.** Asking to see pictures ("zeig mir Bilder von X", "show me
  pictures of X", "what does X look like") now returns and embeds real pictures.
  A dedicated `search_images` tool finds them in a keyless image index, ranked so
  a title that mentions what was asked for wins over engine order, and the pages
  the pictures come from are added to the Sources list. A text search is the
  wrong instrument for a picture request, which is how the model used to end up
  telling users it cannot display images; it is now told explicitly that it can,
  and refusal is named as wrong.
- **A picture that cannot be loaded degrades to a link** with its caption instead
  of leaving a broken-image icon, because remote hosts block hotlinking and move
  files. Both chat surfaces install the fallback.
- **Nextcloud Talk chat histories can be indexed** and answered from. A new
  button in the settings and the documents view (
  `POST /ocs/v2.php/apps/eva_ai/api/talkIndex`) indexes the conversations the
  user is a member of, one document per chat, with its own switch
  (`talk_index_enabled`), room and message bounds
  (`talk_index_max_rooms`, `talk_index_max_messages`) and a Notes-app-style
  "only index chats now" action that runs regardless of the switch.
- **Answers in Talk use the indexed history.** When the bot is addressed in a
  room, it still sees the recent messages live, and now also the older passages
  of *that same room* that match the question - so "what did we decide about X
  last month?" can be answered. Rooms are checked against Talk's participant
  list at answer time, and the lookup is scoped to the room, so one conversation
  can never surface in another.
- **The Assistant uses the same history.** Its Talk context now verifies room
  membership instead of trusting the room ids it is handed, and adds the
  indexed older passages for the question on top of the recent window.
- Index entries carry a **source** (`files`, `mail`, `talk`). The mail and Talk
  indexes both live in the synthetic negative file-id space, so reconciliation
  now filters by source - otherwise a mail cleanup pass would have deleted the
  Talk rooms (and vice versa).

### Fixed

- The Assistant answered **without any file context** whenever the run-status key
  behind the RAG gate had been reset, even though the user's documents were
  indexed: the gate now counts the real documents.
- The Talk bot answered in hardcoded German regardless of the conversation's
  language, including its system prompt, slash-command replies, summary prompt
  and fallback errors. All of them are English now and the answer follows the
  language of the message; the regression guard covers this file too.
- The Talk bot's response pre-filter only knew German trigger words, so an
  English conversation that asked a question in plain words was classified as
  small talk. It now recognises both languages.

## [1.8.0] - 2026-09-12

### Added

- Answers now list the **web pages they were built from**. Until now a web
  answer only carried the URLs the model chose to write into its prose, so a
  user could not check a claim whose link the model omitted. Every page a
  `web_search` or `open_website` call really retrieved is attached to the
  answer and shown in the Sources list, labelled "Web" with the site it came
  from and an excerpt, after the cited files. Only successful, http(s) results
  count, and a page reached by several searches is listed once.
- Indexing reads **saved mail, web archives, mailboxes and notebooks**: `.eml`,
  `.mht`/`.mhtml` (MIME containers), `.mbox` and `.ipynb`. A mail yields its
  envelope (subject, sender, recipients, date, including MIME encoded-word
  subjects) plus the readable body; a multipart mail uses its plain-text part
  rather than indexing the same sentence twice as HTML, a mailbox contributes
  every message instead of only the first, and a notebook keeps markdown and
  code cells apart. Bodies in ISO-8859-1 or Windows-1252 are converted to UTF-8
  instead of failing the insert.
- Around 35 further text formats are recognised by extension - `patch`, `diff`,
  `json5`, `hjson`, `tf`/`hcl`, `proto`, `graphql`, `svelte`, `astro`, `dart`,
  `nix`, `rss`, `atom`, `kml`, `gpx` and more - so they are indexed instead of
  being skipped as binary.

### Changed

- The Assistant task providers send **English** instructions to the model. They
  used to send German prompts for summarise, reformulate, proofread, reformat,
  headline, topics, tone, context-write and translate, which pushed German
  phrasing into answers for every user regardless of their language. The
  "answer in the language of the input" rule is preserved, and the language
  picker keeps showing each language in its own script.
- User-visible messages from the code are English, so they can be translated by
  the catalog instead of appearing in German for an English user: task and chat
  errors, tool errors (mail, weather) and the Assistant's action-confirmation
  prompt. `tests/EnglishOnlyMessagesTest` guards this.

### Fixed

- A MIME boundary is no longer compared case-insensitively. Lowercasing the
  `Content-Type` header before reading the boundary made every multipart mail,
  web archive and newsletter index as an empty body with only its headers.
- A multipart message that declares no usable boundary, and a message nested
  deeper than five levels, are handled without recursion into the file.

## [Unreleased]

### Generation embedding identity (1.18.9)

- Add exact, bounded Ollama/OpenAI-compatible generation embedding requests with fresh SQL endpoint/key snapshots, transfer-time guards and strict model/vector validation.
- Reuse proven vectors across matching owned generations through a versioned cache family; never infer provenance from legacy/fallback entries.
- Add native administrator generation selection and an explicit public-text model/dimension check, plus an OCC equivalent. Metadata reads do not probe providers; backfill and retrieval activation remain unavailable.

### Chat persistence corrections (1.18.8)

- Save completed questions and answers in one revision-guarded, idempotent request and one protected encrypted-file write, including confirmation placeholders and stopped partial answers.
- Bound history-write waits to 15 seconds and show an explicit warning when persistence cannot be confirmed; keep the composer busy until regeneration and stopped-answer saves settle.
- Reject late regeneration tokens instead of appending their answers after newer messages.
- Restore copy/regenerate actions immediately after streamed completion and prevent the copy button from intercepting regeneration clicks.

### Added

- Web search can search the **news** as well as the web. The `web_search` tool
  gains a `mode`: `web` (the configured provider), `news` (Bing News and Google
  News RSS, no API key) or `all` (both merged). News items carry their
  publication date and source name, and the feed language follows the asking
  user's own language. A news search works with every provider, because it reads
  the free feeds rather than the web index.
- A second no-key web provider: `bing`, which is read through Bing's RSS
  endpoint and returns real titles, direct result URLs and descriptions. Google
  offers no such endpoint — its result page is a JavaScript application that
  cannot be read server-side without the paid API — so `bing` is the honest
  no-key alternative, not a Google scraper that would silently return nothing.
- New `open_website` tool: the model can open one http(s) page and read its full
  text (up to 20000 characters) plus the passages matching its query, the page
  images and the publication date. This is what turns "a page mentions X" into
  an answer that actually quotes the source.
- Results are ranked with recency as a tie-breaker: a dated, current page
  outranks an undated one of equal relevance.

### Changed

- The assistant may now run several searches for one question: the tool loop
  allows eight rounds instead of four, and if the budget is spent entirely on
  tools the model is asked once more with the tools disabled, so a completed
  tool chain produces an answer instead of an empty reply. The system prompt
  tells it to refine the query, switch to news for current topics and read a
  promising page in full before giving up, and that the search results are
  newer than, and therefore outrank, its own memory.

### Fixed

- Images in answers are displayed. The chat renderer deliberately downgraded
  every Markdown image to a text link, so the figures a web search returns never
  appeared. They now render as pictures, with `referrerpolicy="no-referrer"` (the
  image host learns nothing about the instance) and `loading="lazy"`, wrapped in
  a link to the full-size original; `data:`, `javascript:` and every other unsafe
  scheme still fall back to text.

- A news search answers with current coverage. Age used to count only -1 for
  anything older than three years, which a single matching word (+1 to +3)
  outweighed, so `mode: news` returned 2016 and 2018 pages above this year's
  articles. Currency is now weighted by mode: a plain web search still treats
  age as a tie-breaker (the 2019 article that explains a topic can still win),
  while a news search ranks a three-day-old item far above an old one and
  demotes an undated item, because an undated news item cannot be shown to be
  current. A future date is treated as a wrong date, not as freshness.
- Web search now picks the best results instead of the first ones. Every
  provider is asked for more hits than are returned, the candidates are read,
  and a second ranking pass scores them on what their pages actually say
  (term coverage in the body, exact phrase matches) before the best are kept.
  A hit that could not be read is demoted below one that was, and repeated
  domains are demoted so five hits from one site cannot crowd out other
  sources. `web_search_candidates` (3–20, default 12) sets the field size.
- Web search results carry `highlights`: the passages of the page that mention
  the query, so a long page's answer survives the per-page text limit instead
  of being cut off after the introduction.
- Web search can return images from the result pages (the page's own preview
  image plus pictures inside the article, up to three per result) and the
  assistant can embed them in its answer. The images come from the pages that
  are already being read, so they cost no extra request. Icons, logos,
  spacers, tracking pixels and any non-http(s) URL are filtered out.
  Controlled by `web_search_images` (default on).
- The admin page configures how often the background indexer runs
  (`index_job_interval_minutes`, 1–60, default 5 instead of 15).
- The admin page shows how many files the last indexing pass had to skip, both
  per account and in total.

### Security

- `open_website` and every other server-side page fetch can no longer be pointed
  at the local machine or the internal network. The new tool lets the *model*
  choose a URL, which made URL validation a security boundary rather than a
  formatting rule: `http://127.0.0.1`, the cloud metadata service
  (`169.254.169.254`), `192.168.x.x`/`10.x.x.x`, `[::1]`, `localhost` and
  `.local`/`.internal` names are now refused before any request is made, a host
  is refused when **any** of its addresses is private, and a name that does not
  resolve fails closed. Redirects are followed by hand instead of by cURL
  (`CURLOPT_FOLLOWLOCATION` off), so every hop is validated too — otherwise a
  public URL could simply redirect to `127.0.0.1` and bypass the check.
  URLs that are only displayed (search hits, result-page images the browser
  loads) are deliberately exempt: resolving them server-side would drop images
  whenever an unrelated lookup failed.

### Changed

- A single unreadable or unembeddable file can no longer end an indexing pass.
  The batch is halved until the offending input stands alone, that one document
  is skipped (its previous index entry stays searchable) and the rest of the
  batch is indexed as usual. A failing extraction is counted as skipped rather
  than as a run error, so the background index no longer stops on one bad file.
- A model server that is genuinely unreachable still reports an error instead
  of silently skipping every document, and a malformed batch response still
  falls back to the per-text endpoint.
- Indexing a large library issues far fewer database round trips: the per-file
  index state is read in one query instead of one query per file, and a file
  whose metadata is unchanged is no longer rewritten on every pass.

## [1.5.0] - 2026-09-12

### Added

- The admin page now configures indexing throughput: how many index passes run
  in parallel (`index_max_concurrent`, 1–16) and how many seconds one cron run
  may spend indexing (`index_job_max_seconds`, 10–600). Both keys were
  previously only settable through `occ config:app:set`.
- Per-account indexing can be switched on or off directly in the admin account
  table, and the account table now shows the indexing state, document and chunk
  counts and the last error at a glance.

- Optional per-user web search grounding: DuckDuckGo (free, no API key),
  self-hosted SearxNG, Brave or Tavily. It is off by default and the model only
  calls it when the indexed files cannot answer a question (#187).
- Web search now answers from the sources themselves: all search endpoints are
  merged, the hits are re-ranked by how well they match the query, and the top
  pages are fetched in parallel so their readable text reaches the model as
  `content` instead of a search-engine teaser. Sponsored/internal links and
  navigation, script and footer markup are stripped. Up to 20 results and up to
  8000 characters per page can be configured (`web_search_fetch_content`,
  `web_search_content_chars`).
- Optional Groq chat with encrypted per-user API keys, GPT-OSS 20B/120B selection,
  streaming and tool calls, explicit quota errors and no automatic model fallback.
- Optional bounded Tesseract OCR for images and scanned PDFs (#84).
- Chunk provenance for headings, pages, slides and sheets; migration in 1.4.8 (#147).
- The chat header now shows the real conversation title (restored from storage or
  auto-derived from the first question) instead of a static placeholder, and
  untitled chats display a translated "New chat" label instead of a hardcoded
  German default that leaked into the English UI.
- User messages get a copy button in the web and standalone chat, matching the
  assistant answers.
- `occ eva_ai:repair-chats <user>` inspects a corrupt chat store and - after
  explicit `--yes` - backs the damaged file up and reconstructs a minimal valid
  store that keeps every parseable chat (#184).
- A pending tool confirmation in the web and standalone chat is persisted with
  the assistant message, so a reload rebuilds the inline panel instead of
  leaving a dangling question; approving after a reload replaces the placeholder
  (no duplicate answer) and a claim token prevents the same action from running
  twice (#185).
- Ownership markers are written before the filesystem action they record and
  finalized with the resulting node afterwards, so an interruption between the
  two leaves a pending record that the next ownership check reconciles into a
  grant instead of a silently missing one (#183).
- Browser tests exercise the standalone chat end-to-end against a mocked API:
  streaming render + ordered persistence, the confirmation panel with its
  idempotency token, duplicate-approve rejection after a reload, and the stop
  button (abort + partial-answer persistence) (#133).
- The RAG quality methodology and CI thresholds are documented in
  `docs/QUALITY.md` (#146); historical measured reports remain in Git history.
- Controlled-backend tests cover the Ollama streaming client: malformed lines,
  tool-call arguments split across chunks, UTF-8 split at read boundaries and
  connection errors, all deterministic without a live server (#134).
- Faster incremental indexing: every document now stores the indexed file's
  modification time, and full passes skip files whose mtime+size fingerprint is
  unchanged without re-reading or re-parsing them - renames and touches still
  refresh the stored metadata, and the content hash stays authoritative for
  changed files (migration in 1.4.9).
- Filename/path-aware retrieval: a query that names a file (e.g. "Budget
  2026.xlsx") now matches lexically via the stored name/path even when the
  chunk text never repeats the name, while literal body matches always
  outrank the name bonus.
- Deeper extraction: PDF text keeps the physical layout (`-layout`) so tables
  and columns stay structured; HTML/EPUB titles and `h1`-`h6` headings become
  markdown section anchors that the chunker carries into every chunk.

### Changed

- The admin settings page was rebuilt with native Nextcloud elements only
  (section, grid tables, native inputs and buttons) and no inline styles, so it
  follows the active theme including dark mode. Feedback is shown inline and as
  a native notification.
- Background indexing makes real progress on large libraries: the periodic job
  now drives bounded passes for each selected account until its fair share of
  the run budget is spent, instead of stopping after a single pass. On a settled
  library an unchanged file is also skipped without fetching its file node, so
  the per-file cost of a full scan drops to the metadata check.
- Liveness heartbeats are throttled to a short interval instead of being written
  once per indexed file, removing a database write and a global scheduler lock
  per file.
- The home/start page no longer shows the quick prompt input field: it belongs
  to the chat view, while the overview keeps its action buttons and stats.
- Streaming no longer yanks the scroll position: while an answer streams, the
  chat only follows the bottom when the user is already near it, so reading
  earlier context is not interrupted (web and standalone chat).
- Regenerate/edit no longer truncates the stored history before the model
  responds: the truncation and the optional user-text edit are committed
  atomically with the persisted answer, so a failed model call or a reload
  during regeneration never destroys the previous answer (#182). Regenerate
  requests validate against the chat's revision, so two tabs editing the same
  chat cannot silently overwrite each other - the stale tab gets an inline
  "modified in another tab" notice instead.

### Fixed

- The admin settings save endpoint did not exist as a route, so every "Save"
  button on the admin page hit a 404 and silently changed nothing. The settings
  routes are registered again.
- Save feedback on the admin page no longer reports success when the request
  failed: HTTP errors and validation errors are surfaced with the concrete reason.
- DuckDuckGo web search returned no results: requests were sent without the
  headers and gzip support a browser sends, so DuckDuckGo answered with its
  anti-bot interstitial instead of results. The result parser also assumed a
  single attribute order. Both are fixed, sponsored and internal DuckDuckGo
  links are filtered out of the results, and an empty result set now reports
  the concrete reason instead of silently claiming success (#187).
- Chat storage failures now distinguish a corrupt store (actionable message
  pointing to `occ eva_ai:repair-chats`) from generic persistence errors (#184).
- Use a shared Markdown parser for tables, nested lists/emphasis, safe links and
  streamed code fences, with matching chat styles and desktop/mobile browser checks.
- Run Groq contracts against real Nextcloud interfaces in the PHP 8.2–8.4 CI matrix.
- The app page no longer fails with an intermittent HTTP 500 when the chat store
  is briefly locked: page-load reads now take a shared lock, retry on contention
  and degrade to a lock-free read of the intact file, while mutations still
  require the exclusive lock and report a friendly 503 "busy" instead of a 500.
- The App Store listing renders as text again: the `info.xml` description is
  flush-left, because CommonMark turned its four-space indentation into a code
  block.
- App version bumped to 1.4.9 so the new mtime migration actually runs on
  update; `tests/ReleaseMetadataTest` now fails when a migration targets a
  version above `info.xml`, and `docs/VERSIONING.md` documents the rules.

- Bound Groq request history, avoid background greeting/follow-up API calls, and
  report actual token limits/retry timing instead of a generic Free Plan error.

- Atomically claim confirmed actions before execution and retain durable receipts
  so concurrent confirmations cannot execute the same proposal twice (#179).


### Fixed (September 8 review)

- Correct regenerate/edit streaming responses and reject invalid message targets before changing history (#170).
- Bound citation ranges and preserve first-mention order (#171); fix fenced-code boundaries and literal inline code/URLs (#172).
- Preserve corrupt chat/folder storage instead of overwriting it, and serialize getChat reads (#173).
- Keep archived/customized/scoped empty chats separate from New chat (#174).
- Share a UTF-8-safe NDJSON reader between chat frontends, including final unterminated events and explicit parse errors (#175).
- Serialize ownership-marker reads and updates with Nextcloud's shared locking provider (#176).
- Use the longstanding callback response API for streaming on supported Nextcloud versions (#177).
- Align frontend metadata with app version 1.4.7 and derive webpack's version from package metadata (#178).
- Add frontend behavioral tests to npm test and CI, including native confirmation concurrency (#179). Historical validation details remain in Git history; current coverage guidance is in docs/DEVELOPMENT.md.

### Added (1.4.7)

- **Provider capability layer (Issues #86/#148/#151):** EVA now reads each
  installed Ollama model's declared capabilities from `/api/tags` instead of
  classifying models by their names alone. Older Ollama servers without the
  capabilities field fall back to a conservative name/family heuristic that
  is explicitly marked as such.
- **Model fallback chains (Issue #86):** new per-user settings
  `chat_model_fallback` and `embedding_model_fallback` (comma-separated).
  When the primary model is not installed, EVA resolves the first installed
  candidate with the matching capability; if no candidate is usable it fails
  with a clear error that lists what is actually installed. A dedicated
  optional `summary_model` lets heavy text tasks (summarize, translate,
  proofread, …) use a separate model while chat keeps the lightweight one.
- **Versioned provider snapshot (Issue #151):** the status endpoint now
  reports `provider` with version, online state, snapshot age, request
  latency, capability availability, per-model roles and the resolved model
  including whether a fallback was used - all metadata, never content.
- **Capability-aware settings (Issue #148):** the model picker separates
  embedding and chat models by provider capability, shows installed status
  next to the configured model, explains fallback usage, and rejects a
  role-mismatched model selection before it is saved.
- Index config hashes include the embedding fallback chain so a changed
  fallback re-indexes automatically.

### Changed
- **Issue #143:** retrieval ranking is now deterministic for identical inputs and bounds repeated chunks per document (diversity cap), so one document cannot crowd out all other relevant evidence while a single-document query still fills the full window.
- **Issue #77:** the Talk bot no longer sends every room message to the LLM for classification. A deterministic heuristic pre-filter (bot name/trigger, question mark, assistant-directed phrasing) decides first; only plausibly-addressed messages reach the classifier. New `talk_classify_all` setting (default `0`) restores the legacy classify-everything behaviour.
- **Issue #112:** the periodic `IndexJob` now has a bounded wall-clock budget (`index_job_max_seconds`, default 50) and continues round-robin from the last processed user (`index_job_last_user`), so one slow user can no longer starve every other user's index pass.
- **Issue #118:** `docs/CONFIGURATION.md` is now a complete configuration reference (every AppConfig key with scope, default, limits, unit and `occ` examples) guarded by a documentation-sync unit test.
- **Issue #150:** mutating/destructive tool calls now write a per-user, privacy-conscious action history (time, surface, tool, sanitized parameters, outcome) to AppData; passwords, tokens, message bodies and other sensitive values are redacted. Users can inspect and clear their history in Settings.
- **Issue #83:** GDPR support: a **Download my data** action in Settings exports chats, personal knowledge and index metadata as JSON, and a `UserDeletedEvent` listener removes every eva_ai row, AppData folder, KNOWLEDGE.md and per-user config when an account is deleted.
- **Issue #91/#140:** inspecting a document's chunks is now bounded and paginated (`limit`/`offset` on `documentChunks`); the Documents view loads large documents in pages with a "Load more chunks" button instead of one huge response.
- **Issue #69:** the weather tool (external Open-Meteo API calls) can be disabled via a new **Allow weather forecasts** setting in Settings, keeping all tool traffic on your own server.
- **Web chat:** complete, explicit tool calls (shares, calendar events, tasks, files, contacts, profile, knowledge) now execute directly without a confirmation dialog; the dialog is only shown when required data is missing or ambiguous. Missing fields are highlighted right away, the prompt instructs the model to never invent missing values, and the dialog copy now explains what is missing. Newly created shares still show the copyable-link chip after direct execution.
- **Issues #60/#66:** the indexer extracts the complete content of office documents instead of partial sections. DOCX now includes headers, footers, footnotes, endnotes, comments and tables; XLSX covers shared and inline strings sheet by sheet with cell references and sheet names; PPTX adds speaker notes and numbers each slide; ODS sheet names are preserved as boundary markers. Legacy binary `.doc`/`.xls`/`.ppt` files are converted via LibreOffice headless when installed (otherwise skipped with a logged reason, never silent).

### Added
- Confirmation requests in the web chat now render a native, editable form for every tool that requires confirmation (shares, calendar events, tasks, files, notes, contacts, profile and knowledge) instead of raw JSON; destructive actions get a red warning style, unknown tools still fall back to readable JSON, and successful share creations show a copyable link chip.
- **Issue #145:** user-isolated, content-addressed embedding cache with 30-day bounded retention, model/endpoint/schema metadata validation, duplicate-miss coalescing, reset cleanup, and index-status hit/miss/request counters.
- **Issue #109:** English and German translation bundles for the Vue workspace, file actions and standalone chat.
- Opt-in single-process frontend build for memory-constrained hosts (`EVA_LOW_MEMORY_BUILD=1`).
- **Issue #99:** calendar event listing and free-slot detection now expand recurring events with bounded support for RRULE, RDATE, EXDATE, and RECURRENCE-ID.

### Changed
- **Issue #63:** file-context chat now budgets the document excerpts against the configured model context instead of truncating every document at a fixed 12000 characters. A single large document may use most of the window; several documents share the budget fairly (unused share of short documents is redistributed).
- **Issue #96:** chat conversations keep up to 1000 messages (was 200) and trimming is no longer silent: every dropped message is counted on the chat and the chat view shows a notice that the oldest messages were trimmed.
- **Issue #152:** the chat list search now also finds chats by their message content, not only titles. Content hits show an excerpt around the first match and the number of matching messages.

### Fixed
- Indexing can no longer be permanently blocked by the per-user index lock. Two related defects are fixed: the lock key is now bounded to 40 hex chars (the full sha256 exceeded the varchar(64) key column of Nextcloud's file_locks table, so acquire/release silently failed and stale rows collided with every later attempt), and when a worker still crashes while holding the lock, the queue endpoint and the indexer reclaim the expired row once the tracked run state is idle or stale - never while a live worker with a fresh heartbeat is running. Previously such a row blocked "Indexing could not be queued" forever on instances whose cron never ran the file-lock cleanup job.
- **Issue #62:** the chunker no longer runs `array_unique()` on its output, so genuinely repeated passages and overlap-induced duplicate chunks stay in the index; `chunk_index` stays sequential and the stored `chunk_count` always matches the number of written chunks.
- **Issue #73:** a personal setting now falls back to the admin-configured instance value (`occ config:app:set eva_ai …`) when the user has no explicit personal value; explicit choices still win, and per-user runtime state never inherits instance values.
- **Issue #92:** non-streaming chat calls are bounded (default 120 s total with an idle read timeout) instead of holding a PHP-FPM/TaskProcessing worker for up to 600 s; TaskProcessing generation providers now stream internally and report progress while generating, and timeouts surface as clear errors.
- **Issue #61:** once an index exceeds the candidate pool, the dense (semantic) candidate set is built by scanning the entire index in fixed pages and keeping the best cosine scores - no more query-derived random window that silently skipped semantic-only matches.
- **Issue #74:** the Documents summary (`totalChunks`, `totalSize`, `total`) is computed from full-index SQL aggregates with the same search filter, so paging with "Load more" no longer changes the totals.
- **Issue #78:** chat mutations are serialized through Nextcloud's shared locking provider (oc_lock) instead of a node-local `flock()` file, so concurrent writes cannot race on clustered multi-node deployments.
- **Issue #113:** the activity tool only queries when the Activity app is enabled for the user, uses a defensive stable read instead of a hard-coded column list, no longer hides the app's own entries, and formats timestamps in the requesting user's timezone.
- **Issues #115, #97 and #76:** validate and normalize `exec_write_types` before saving, log and propagate Mail database failures instead of treating them as empty mailboxes, and reuse one short-lived Ollama `/api/tags` status result for repeated UI polls.
- **Issue #104:** calendar event listing and free-slot searches now use CalDAV time-range queries instead of loading every object from every selected calendar.
- **Issue #132:** bind EVA-created file grants to file IDs; reject legacy path grants, prune stale IDs, preserve grants across renames, and do not claim existing files or folders.
- **Issue #72:** move personal knowledge out of privileged system prompts and mark retrieved context as untrusted data.
- Persist native confirmation results before optional model summaries; failed summaries retain truthful results without leaving completed actions pending.
- Native Assistant proposal tools and confirmed execution use separate policy surfaces; plain Assistant chat remains read-only.
- Enforce per-document context limits with interleaved chunks, bound mail searches and escape literal search wildcards, and initialize the authenticated user for model lookup.
- Generate file-action links through the Nextcloud router for subdirectory installations and load translations in the Files entry point.
- Align the build environment with the Node.js 24 requirement of `@nextcloud/files`.
- Restore standalone empty-chat state and connect its Markdown export button.
- Remove obsolete reflection calls from tests for PHP 8.5 compatibility.
- **Issue #71**: `RagService` now receives a `LoggerInterface` through
  constructor injection, so the access-revocation purge path no longer
  throws an undefined-property error that was silently swallowed by the
  surrounding `try`/`catch`; the audit log entry is now actually written.
- **Issues #108, #114 and #117**: Ollama URLs reject credentials/query/fragment components individually, connection checks stop after an unreachable server or missing model instead of waiting through multi-minute model timeouts, and chat pairs are persisted strictly as question then answer.
- **Issues #95, #100 and #103**: Talk blocks sensitive profile/share/server-status tools, existing share listings redact link capability secrets and URLs, and TaskProcessing only injects explicitly supplied Talk rooms with caps of three rooms and 20 messages per room.
- **Issues #102, #105 and #98**: the `chatwithtools` TaskProcessing provider now ignores caller-supplied tool definitions and keeps the application-owned policy prompt, abandoned agent state is pruned after 30 days, and a tool-only streaming round completes with a truthful summary instead of a false no-text error.
- **Issues #67 and #68**: mutating and destructive model tool calls now stop at a central confirmation gate; the web chat displays the exact pending call with Confirm/Cancel controls and executes it only through the authenticated confirmation endpoint. Nextcloud Talk is read-only, so room members cannot create, modify or delete files, shares, contacts, calendar events or tasks.
- **Issues #65 and #94:** stopping an index run now leaves cancellation and terminal state ownership with the worker, so the UI shows `stopping` instead of a false completion; embedding requests have bounded read timeouts, staged replacement rows are discarded when cancellation arrives, and a restart requested during stopping is queued behind the old worker.
- **Issue #70:** `search_files` now searches bounded readable text content as well as names, returns short content snippets, reports when traversal/result limits were reached, and skips binary or oversized files without aborting the search.
- **Issue #93:** Knowledge-base trimming now removes only the oldest non-profile lines, preserves the automatic first-run identity section, logs the trim, and reports the warning in the tool result.
- **Issues #101 and #106:** calendar event timestamps returned by `list_calendar_events` are now converted to UTC before the `Z` suffix is emitted, and share updates/deletes resolve the provider-aware share ID directly instead of scanning only the first 500 shares of each type.
- **Issue #110:** large queued indexing jobs now enqueue a continuation after the bounded pass budget instead of stopping with a misleading safety-limit error.
- **Issue #111:** legacy app-ID migration now copies each user's settings during the user-manager callback instead of collecting every UID in memory first.
- **Issue #116:** legacy `ragchat_*` tables are now explicitly removed when their current `eva_ai_*` counterparts already exist after a partial upgrade.
- **Indexing API**: use native Nextcloud request parameters with a single non-recursive JSON fallback instead of a recursively named input wrapper; duplicate starts now remain idempotent while genuine worker-lock conflicts still return an actionable 409.
- **Frontend**: the main Vue bundle is now emitted as `eva_ai-main.js` (was
  `eva-ai-main.js`), matching the name the page controller looks up. The app
  page no longer renders as an empty shell after the app-ID migration.
- **Issue #16**: calendar/task defaults now use the user's timezone and the
  weekday calculation is correct on Sundays (was off by one for `date('w')`).
- **Issue #15**: deleted emails are removed from the RAG index during
  reconciliation instead of lingering in retrieval results.
- **Issue #14**: every indexed document is re-checked for read access before
  its chunks are returned to the model; stale documents are purged.
- **Issue #13**: dense (semantic) candidates are no longer gated behind the
  keyword `LIKE` filter, preserving retrieval quality on large indexes.
- **Issue #11**: writes to shared calendars and address books are rejected
  unless the user holds an explicit write grant (DAV permission checks).
- **Issue #10**: file tools work again in `occ taskprocessing:worker` (CLI) by
  setting up the user filesystem before resolving the home folder.
- **Issue #8**: AppData namespaces for chats and AI marks are derived from a
  SHA-256 hash of the user ID, eliminating cross-user collisions.
- **Issue #7**: background indexing runs independently per user instead of
  being blocked by other users' partial indexes.
- **Issue #6**: an incomplete (bounded) index scan can no longer delete valid
  documents that were simply not visited yet.
- **Issue #5**: global configuration and index management endpoints are
  restricted to administrators.

### Changed
- **Responsive workspace and providers**: the New chat action now uses a block-level full width with Nextcloud's native wide modifier, exactly matching the Documents/Settings navigation-item width, shared chat content expands on large screens, notification entries use the EVA app icon, and Assistant provider labels are standardized as `Eva · Local`, `Eva · RAG`, `Eva · Tools`, and `Eva · Agent`.
- **Frontend navigation**: the native chat search now has the primary **New chat** action directly below it, and per-chat rename/delete actions use Nextcloud's native icon wrapper for stable alignment.
- **Issue #2**: the app ID is migrated from `eva-ai` to `eva_ai` (info.xml,
  namespaces references, routes, AppData folder, DB rows, Talk bot URL, JS
  bundles and docs). Existing installs keep their data; the Talk bot was
  re-registered under the new URL.

### Reliability and bug fixes
- Index cancellation is now bounded at the Ollama embedding boundary and does not publish staged chunks after a stop request; the worker alone records the real finish time and releases the run claim.
- **Issue #49:** background indexing now persists per-user enrollment, including empty or reset indexes, with an explicit Settings opt-out.
- **Issue #57:** abandoned streaming requests now stop when the client disconnects and close the Ollama response stream without starting another tool round.
- **Issue #58:** frontend API failures now preserve HTTP status and bounded server messages instead of becoming silent null responses.
- File-context chat now includes the current user's personal `KNOWLEDGE.md` as personal context while keeping selected-file excerpts as the only document evidence.

### Added
- On first use, EVA creates an editable, per-user `KNOWLEDGE.md` profile section from the Nextcloud user ID, display name and optional email without overwriting existing knowledge or importing sensitive profile fields.
- **Issue #3**: automated test asserting every TaskProcessing provider ID is
  unique and prefixed with the app ID.

- **Security**: external HTTP calls (Open-Meteo weather) now enforce TLS
  certificate verification (`CURLOPT_SSL_VERIFYPEER`/`SSL_VERIFYHOST` were
  disabled, enabling man-in-the-middle attacks). Fixes issue #9.
- `TalkSetup` command and `TalkBotRegistrar` no longer hard-depend on the
  optional Talk app: `occ` works again even when Talk (spreed) is not enabled.
  The `BotServerMapper` is resolved lazily at runtime after checking that Talk
  is active.
- Tool policy surfaces: read-only tools are now correctly allowed on the RAG
  surface; the `AgentInteractionProvider` switches to the `web` surface after
  user confirmation so mutating tools keep working in the confirmation flow.
- `AgentInteractionProvider::injectRagContext()` used an undefined `$this->config`
  property instead of the injected `AppConfig` — fixed.
- `indexEmails()` was missing the `oldDocId` key in a batch array, which could
  crash on "Undefined array key" — fixed.
- Removed a stray NUL byte in `Indexer.php` that made tooling treat the file as
  binary.
- `info.xml` metadata cleanup (author, bug tracker URL) and `package.json`
  version sync.

### Added
- Central tool permission policy (`lib/Service/ToolPolicy.php`) with risk
  classification (readonly/mutating/destructive), surface isolation
  (web/talk/rag/taskprocessing) and enforcement in `ActionExecutor::run()`.
- Automated test suite: `tests/ToolPolicySecurityTest.php`,
  `tests/TaskProcessingContractTest.php`, `composer.json` (PHPUnit), bootstrap
  and `phpunit.xml.dist`.
- GitHub Actions CI (`tests.yml`) running PHPUnit on PHP 8.2/8.3/8.4, PHP
  syntax checks, frontend builds, generated-bundle emission checks and migration/provider
  regression tests; composer install retries on transient SSL failures.
- Privacy documentation (data lifecycle, retention, reset commands) in the
  README and `docs/PRIVACY.md`.
- `Indexer` now streams file discovery via a generator instead of materializing
  the whole tree in memory.
- Docs: `docs/SECURITY.md`, `docs/CONFIGURATION.md`, `docs/ARCHITECTURE.md`,
  `docs/DEVELOPMENT.md`.

### Housekeeping
- Pending regression contracts for open issues #99–#106
  (`tests/OpenIssuesPendingContractTest.php`): each test documents the fix
  contract and is skipped until the issue is implemented, so CI stays green.
- New CI workflows: `quality.yml` (composer/npm dependency security audits on
  push and pull requests) and `nightly.yml` (nightly `occ app:check-code` and
  the test suite against every supported Nextcloud release line and `latest`).
- New documentation: `docs/FAQ.md` (setup, indexing, chat, Talk, Assistant and
  privacy troubleshooting).
- Issue and pull-request templates (`.github/ISSUE_TEMPLATE/*`,
  `.github/PULL_REQUEST_TEMPLATE.md`) matching the repository issue format.
- Backlog grooming: related open issues are cross-linked and small, isolated
  fixes are labelled `good first issue`.

## [1.4.0]

### Fixed
- Repair migration for legacy hyphenated index names (`eva-ai_*` → `eva_ai_*`)
  so the schema works on MySQL/MariaDB and PostgreSQL; obsolete `ragchat_*`
  indexes are dropped idempotently.
- Indexing reconciliation now removes stale entries for deleted or unreadable
  files and re-chunks modified files based on content hash.

### Added
- Nextcloud 35 compatibility (`max-version` 35).
- Email indexing toggle (`mail_index_enabled`) with per-pass limit
  (`mail_index_max`).
- TaskProcessing providers for the Assistant app, including an agent with a
  confirmation flow for mutating tools.
- File-context chat from the Files app ("Open with EVA" / multi-select).

> **Note:** Entries for versions before 1.4.0 are reconstructed from the current
> codebase and migration history and may not exactly match the original release
> notes.

## [1.3.0]

### Added
- Talk bot integration (automatic registration, `eva_ai:talk:setup` command).
- Shares tool (list/create/update/delete), tasks tool (VTODO), profile tool.
- Notifications "AI answer ready" (Notifier).

## [1.2.0]

### Added
- Hybrid retrieval (vector + BM25, RRF fusion).
- Weather, server status, activity feed and current-time tools.
- Free-slot search for calendars.

## [1.1.0]

### Added
- Calendar tool (create/update/delete events, reminders, German/ISO/relative time
  formats).
- Contacts tool (own, shared, group and Circles address books).
- Mail app integration (search/list/read/unread) and initial email indexing.

## [1.0.0]

### Added
- Initial release: RAG indexing of files, hybrid search, chat with source
  citations, file tools (list/create/rename/delete/read/search/notes), knowledge
  base (`KNOWLEDGE.md`).
## 1.14.0 - 2026-09-13

### Agentic Nextcloud integration and reliability

- Fixed background Agent Runs remaining permanently queued: the worker now
  enumerates users with per-user queues correctly and newly queued work wakes
  the background job on the next cron cycle.
- Added resilient API learning for unfamiliar enabled Nextcloud apps. EVA now
  remembers successful request shapes without storing credentials, arguments or
  response values.
- Hardened the generic app API adapter so every route must come from a recent
  discovery snapshot, while credential-shaped response fields are redacted
  before they reach the model.
- Added app metadata to capability discovery, helping EVA adapt to installed
  apps it has not used before.
- Kept a legacy lazy-loaded Vue chunk for already-open browser tabs.
- Switched Webpack lazy chunks to an automatic public path, fixing Vue
  ChunkLoadError on Nextcloud installations hosted below a subdirectory such
  as `/nextcloud`.

### Verification

- 539 PHPUnit tests passed (8 skipped for unavailable optional OCP services).
- 23 frontend tests passed.
- Production Webpack build passed.
- Main-branch CI passed across PHP syntax, PHPUnit, provider contracts,
  migrations, frontend build and dependency audit.
## 1.15.0 - 2026-09-13

### Multi-step agent integrations

- Added `call_app_api_batch` for up to ten discovered, read-only Nextcloud API
  calls in one agent step. EVA can now gather related data from unfamiliar
  installed apps efficiently before planning an action.
- Added `call_external_connector_batch` for up to eight discovered GET routes
  across configured external services.
- Generic Nextcloud app API calls now require an exact match in a recent route
  discovery snapshot, including the HTTP method. This prevents arbitrary route
  probing while preserving support for apps EVA has learned.
- External connector calls use discovered OpenAPI endpoints when available and
  reject routes outside that learned contract.
- Credential-shaped fields (`token`, `password`, `secret`, API keys and session
  headers) are redacted recursively from generic app and connector responses.
- App capability discovery now includes display names, versions and bounded
  descriptions, allowing the agent to adapt to newly installed apps.
- Agent Runs now show accurate local dates for Unix-second timestamps and the
  elapsed queue age, making stalled worker conditions immediately visible.

### Verification

- 540 PHPUnit tests passed (8 optional-service tests skipped).
- 23 frontend tests passed.
- Production Webpack build passed.
- Main-branch CI and dependency security checks passed for the preceding
  production fixes.
## [1.16.5] - 2026-09-13

- Defer destructive reset during activation/update to a background tick.
- Recover cancelled or stale background agent runs and reduce queue DB writes.
- Use the modern Nextcloud file picker with a legacy fallback.
- Show safe tool argument summaries in agent execution traces.
- Test learned connector GET routes instead of assuming `/`.
