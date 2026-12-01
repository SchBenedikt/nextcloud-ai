# EVA AI – Features, How It Works, and Limitations

EVA (`eva_ai`) is a self-hosted AI assistant for Nextcloud. The app combines a
chat interface with local Ollama, a searchable knowledge base derived from
Nextcloud content, and controlled Nextcloud actions. This document describes what
EVA can do, which interface provides each feature, and where deliberate security
boundaries exist.

## 1. Interfaces

### EVA Web App

The web app is the full-featured workspace. Users can create, search, rename,
delete, and export chats. Exports support Markdown, plain text, safe HTML, and
DOCX; selected messages can be exported on their own, and an inclusive date
range can limit a single chat or batch export. Multiple chats can be packaged
into a ZIP. A single conversation can be printed to PDF from its
print-ready HTML view. Responses are streamed; loading, empty, error, and retry
states are reflected in the UI. Exports can include or omit per-message
timestamps, model names, and the current user's display name. The document view lets you browse your personal
index page by page. Settings expose Ollama, models, index, retrieval quality,
and tool configuration. See [Workspace settings](WORKSPACE.md) for the task-based
layout and [Providers](PROVIDERS.md) for the profile form.

The primary workspace uses the active provider and model configured in
Settings. Answers record the model that handled them, and usage metrics keep
that model context. Its native composer accepts up to four PNG, JPEG or WebP
attachments (4 MB total); vision-capable configured providers can analyze them.
The standalone compatibility chat retains the same attachment limits and can
select an Ollama model per message.

The image generator accepts up to four outputs per prompt from the selected
OpenAI-compatible provider, stores them in the user's `EVA` Files folder, and
shows a gallery with in-place previews and downloads. Ollama and Groq do not
provide this image-generation endpoint.

EVA may only suggest changes in an interactive, authenticated context. Before
execution the UI shows the exact tool name and its arguments. Only **Confirm and
execute** carries out the action; **Cancel** changes nothing.

### Native administration settings

Administrators get a native **Eva AI** section in Nextcloud administration.
Built-in SQL is the default and needs no service setup. A TaskProcessing status
panel shows which EVA providers are registered, whether each task type is
enabled, and which provider Nextcloud currently prefers. Provider assignment
stays under Nextcloud's **Administration settings → AI → Unified task
processing** page. Optional vector-storage and generation controls appear only
after opening their disclosure. The old `/apps/eva_ai/admin` route redirects to
this section. Admin APIs remain administrator-only and expose generation
metadata without file names, paths or content.

### Nextcloud Files

Via **Open with EVA** a single file can be passed to EVA. With a multi-file
selection EVA opens a shared file context. Answers are derived solely from the
selected, already-indexed files and are not supplemented by other index hits.
This makes the feature suitable for comparing multiple documents or summarising a
specific folder.

EVA also registers a native Unified Search provider. Global Nextcloud searches
match indexed file names, paths, and bounded text snippets without starting an
AI request. Content candidates follow the same active, verified generation as
chat retrieval, with the legacy SQL index used while generation metadata is
missing or source changes are pending. The search stays on bounded local SQL;
typing does not contact an embedding provider or optional vector service.
Results are limited to the signed-in user's file-source documents, re-checked
against live VFS permissions, and link back to the original file. Mail and Talk
index rows are never presented as Files search results.

For agent workflows, the same live Nextcloud home is available through bounded
tools: `list_files`, `search_files`, `read_file`, `read_files`, and
`extract_file_text` discover and read content; `create_file`/`create_files`,
`rename_file`, `move_file`, and `copy_file` change it only through the central
confirmation policy. `file_checksum` provides a SHA-256 integrity check after
important writes or copies. Searches can be narrowed to a known folder and
extension, and identical searches use a short per-user cache to avoid repeated
VFS scans; cached results expire quickly and are never used as an authority for
permissions.

### Nextcloud Assistant / TaskProcessing

EVA registers providers for chat, summarisation, headline, topics, translation,
rephrasing, correction, formatting, improvement, simplification, formalization,
emoji generation, image analysis, image generation, audio transcription,
subtitles, speech generation, audio translation, audio chat, multimodal tool
chat, ContextAgent audio, multimodal ContextAgent, OCR, tone adjustment, and
context-aware writing. When the official Assistant app is enabled, EVA also
supplies its `assistant:text2sticker` task using the configured OpenAI-compatible
image provider. Ollama and Groq do not expose the image-generation endpoint EVA
uses for this task.
For `core:text2text:chat` and ContextAgent interactions, EVA honors the
Assistant's session instructions as bounded preferences appended to EVA's own
system prompt; they do not change authorization or action-confirmation rules.
When the official Assistant app is enabled, EVA's `core:text2text:chat` and
ContextAgent providers list the signed-in user's skills from the Assistant's
configured `Context Agent/Skills` folder and the administrator's configured
global skills folder. Personal skills take precedence when names collide. EVA
loads only bounded names and descriptions initially; the chat reads personal
files through its normal user-scoped file tool and global files through a
bounded, read-only skill tool. Skill content is treated as untrusted task
guidance and cannot change tool permissions or confirmation rules.
EVA also accepts the Assistant's opted-in remembered conversation summaries as
untrusted personalization context. Assistant history is normalized to user
and assistant roles, with unrecognized roles and oversized entries discarded.
When RAG context contributes sources, standard chat plus text, multimodal, and
audio ContextAgent tasks return up to eight distinct source names through
TaskProcessing's optional `sources` output. The official Assistant then
displays them in the message's information-source panel with an `EVA:` prefix.
Multimodal ContextAgent conversations retain at most the four newest image
file IDs in per-user agent state and re-resolve them from that user's Nextcloud
home for follow-up questions. Multimodal chat-with-tools also restores the file
parts supplied in Nextcloud Assistant history. Image bytes are sent to the
configured model when needed; they are not copied into the agent-state database.
These providers use the configured local or OpenAI-compatible backends.
On Nextcloud 35+, EVA streams intermediate text for the official Assistant's
`core:text2text:chatwithtools` and `core:multimodalchatwithtools` tasks when the
Assistant requests streaming. Tool calls remain buffered until model generation
finishes and are filtered against EVA's TaskProcessing tool policy before they
are returned. Older supported cores continue to use the synchronous provider.
TaskProcessing resolves uploaded file IDs to Nextcloud `File` objects before
calling a synchronous provider; EVA reads those objects directly across audio,
OCR, image, and multimodal chat tasks. Inputs remain scoped to the authenticated
user's files. Audio inputs are bounded to 25 MB; image analysis and editing
keep their existing per-file and aggregate size limits. Generated images and
audio/subtitle outputs are returned as native TaskProcessing file data (with
extensions on Nextcloud 35+) and copies are stored in the user's `EVA` folder.
The audio-translation provider supplies native source and target language
choices, defaults the source to automatic detection and the target to English,
and uses both selected languages when preparing the translation. On Nextcloud
35+, it streams transcript and translated text as they become available and
honors the Assistant's watermark option; older cores keep the synchronous path.
Audio TaskProcessing providers stop between transcription, model, synthesis,
and file-write stages when Nextcloud reports that a task was cancelled; the
audio ContextAgent forwards cancellation into its confirmation-aware agent.
Other EVA synchronous TaskProcessing providers also stop when Nextcloud reports
cancellation, including during streamed model progress. Confirmed agent
workflows check between actions and keep a durable receipt if cancelled after
some actions have already completed.
The confirmation-gated `create_sticker` tool creates a single bounded sticker
image in the same folder when an image provider is configured. Text and vision
providers run through Ollama models or the optional local Tesseract integration, so
the common Assistant tasks work without a hosted provider or API key.
Additional providers exist for chat with shared tools and for multi-step agent
interactions. Provider execution requires a running Nextcloud TaskProcessing
worker. On Nextcloud 35 and newer, EVA's text and multimodal ContextAgent
providers implement the native options-aware synchronous contract and report
intermediate replies while generation continues, including the summary after
confirmed actions finish. Older supported core versions use the same providers
through the compatible synchronous interface. EVA's `core:text2text:chat` RAG
provider also streams intermediate answers and preserves structured sources
when a TaskProcessing caller requests streaming. In the
official Assistant, rejecting a pending agent proposal clears
that proposal and returns a cancellation response without calling the model or
executing any action; a new user message still starts a fresh proposal.
The agent accepts only explicit TaskProcessing confirmation values `0` and `1`
as integers or exact strings; malformed or truthy values are rejected.

Registering a provider makes it available to Nextcloud; it does not
automatically make EVA the active provider. Administrators choose providers per
task type under **Administration settings → AI → Unified task processing** and
can disable task types there. The available list depends on the Nextcloud
version and installed provider apps. See [Get started](QUICKSTART.md#connect-eva-to-the-nextcloud-assistant).

On Nextcloud 36, EVA also registers the native `core:image2image`
provider. It accepts up to four PNG, JPEG, or WebP images from the current
user's Files, sends
them only to the selected OpenAI-compatible image-edit endpoint, and stores the
edited result in that user's `EVA` folder. Ollama and Groq do not expose this
image-edit endpoint through EVA.

Tool definitions or system instructions passed by the caller do not widen
permissions. EVA uses its own central tool policy. Write actions are only
executed in the dedicated confirmed Assistant step. When the caller asks for a
Talk conversation as context, each room id is verified against Talk's
participant list before a single message reaches the model, and the indexed
older history of those rooms supplements the recent messages.

The `rag_enabled` TaskProcessing input is a text field in Nextcloud's public
task shape. Send `true` or `false` as text to control indexed-file retrieval;
EVA parses that value explicitly so the string `false` disables retrieval.

### Nextcloud Talk

Optionally EVA can be registered as a Talk bot and enabled per conversation. The
bot answers questions using the index of the user who added it. Talk is
deliberately **read-only**: file, contact, calendar, share, and task changes are
not offered there. Particularly sensitive read tools such as profile,
share-listing, and server-status access are also blocked. Automatically included
Talk history is capped in size.

The bot reacts when it is addressed (`@Eva` mention, configured trigger, or a
message that really is a question to it) and stays silent otherwise. Besides the
few most recent messages of the room, it uses the **indexed history of that same
room**: the older passages matching the question are retrieved and added as
context, so an answer can refer to something said weeks ago. Only rooms the user
is a member of are indexed and retrieved, the lookup is scoped to the room, and
membership is checked again at answer time.

Indexing the chat histories is a separate, per-user decision. A switch includes
them in the regular indexing pass, and a dedicated button ("Only index Nextcloud
Talk chats") indexes them immediately, with bounds on how many chats and how many
messages per chat are read. How the whole path works, what is deliberately left
out, and how to verify it on a live instance:
[TALK-INDEXING.md](TALK-INDEXING.md) and `occ eva_ai:talk <user>`.

#### Reading and posting in a chat on request

The index is a snapshot; a question like "what did we agree in the project room?"
is answered from the conversation as it is now. Three tools do that, and they are
usable from the web chat as well as from the Nextcloud Assistant:

| Tool | What it does | When it is offered |
| --- | --- | --- |
| `list_talk_rooms` | The signed-in user's conversations, most recently active first | Talk is installed |
| `read_talk_chat` | The recent messages of one room, oldest first, dated and attributed | Talk is installed |
| `send_talk_message` | Posts a message into one of those rooms **as the signed-in user** | The user enabled `talk_write_enabled` |

A room named in a prompt ("the project room") is matched against the user's own
room list - name, token or id - and never looked up directly, so a conversation
the user is not in cannot be read or written. An ambiguous name returns the
candidates instead of picking one, and membership is checked again when the room
is read. Posting goes through Talk itself with the user as the author, so the
message appears exactly as if they had typed it; the switch for it is per user
and off by default, the tool is not offered on the Talk surface, and it is
described to the model only once it is on.

### Command Line and Background Jobs

`occ` commands support setup, indexing, resetting the index, mount overviews,
direct tool diagnostics, and Talk bot registration. A background job processes
enrolled user accounts incrementally. Large collections are continued across
multiple bounded runs instead of launching a single unbounded process.
File-change events are debounced and processed off the user's upload path. A
coalesced Nextcloud SQL queue uses expiring worker leases and revision-checked
acknowledgements; transient failures retry with backoff, while the periodic
index remains the recovery path after the bounded retry budget.

## 2. Local Knowledge Search (RAG)

### Indexable Content

EVA can process plain text, Markdown, source code, CSV/TSV, HTML, JSON, XML,
YAML, TOML, RTF, SQL, PDF, Microsoft Office files (including macro-enabled
Open XML documents, templates, slideshows and presentations), OpenDocument text,
spreadsheets, presentations, drawings and formulas, and EPUB. It also reads saved
mail (`.eml`), web archives (`.mht`/`.mhtml`),
mailboxes (`.mbox`) and Jupyter notebooks (`.ipynb`): a mail contributes its
envelope (subject, sender, recipients, date) and its readable body, and a
mailbox contributes every message it contains. Roughly 35 further text formats
are recognised by extension, among them `patch`, `diff`, `json5`, `tf`,
`proto`, `graphql`, `svelte`, `dart`, `rss`, `kml` and `gpx`. Emails from the
Nextcloud Mail app are included in the index when that app is installed, and so
can be the user's Nextcloud Talk chat histories (see above). Each of these
non-file sources is stored under its own source marker, so a cleanup pass for one
of them can never remove entries of another. Size, path, and count limits prevent
a single run from consuming unbounded resources, and a file that cannot be read
is skipped instead of stopping the run.

When local OCR is enabled, EVA also reads text from standalone raster images.
HEIC, HEIF and AVIF are included when the server's ImageMagick build has those
codecs. EVA can also read up to four embedded images in DOCX, PPTX and
OpenDocument files, and up to eight sparse pages in mixed text/scanned PDFs.
This work is local to the Nextcloud server and has per-image size and runtime
limits.
If a chat starts during OCR, EVA stops the OCR subprocess promptly, keeps the
previous indexed version available, and retries the changed file later.

On first authenticated launch EVA may create a clearly marked, editable profile
section in `KNOWLEDGE.md`. It contains only the intended baseline data and does
not overwrite existing notes. Personal facts mentioned explicitly later can be
added via `update_knowledge`.

### Processing Pipeline

1. The indexer walks the permitted portion of the personal file tree.
2. Supported content is extracted and split into overlapping chunks. A file
   that fails halfway - a corrupt container, an unsupported encoding, a
   password protected document - is skipped with a logged reason, and the rest
   of the batch is indexed normally.
3. Ollama generates embeddings for these chunks.
4. EVA stores document metadata, text chunks, and vectors in the Nextcloud
   database.
5. Deleted, changed, or no longer readable sources are updated or removed during
   reconciliation.

When a question is asked EVA combines semantic vector search with lexical BM25
search. Reciprocal Rank Fusion merges both rankings. Only a limited number of
matching chunks reach the model prompt as unprivileged context. The answer cites
the source paths used. Found document text is treated as data, not as system
instruction; prompt injections hidden in documents therefore receive no elevated
permissions.

### Index Control

Users can manually start, stop, and reset the index as well as set included
paths, exclusions, maximum file size, and files per run. Starting enrolls the
account for periodic runs; this enrollment can be disabled again. A stop remains
visible as `stopping` until the worker has actually finished. Partial results
prepared before an abort request are not published.

Deleting the index removes only derived document entries, chunks, and vectors.
Original files and chat histories are preserved.

## 3. Available Tools

The following groups describe the capabilities. Exact parameter names, limits,
and return formats are documented in [`TOOLS.md`](../TOOLS.md).

### Files and Knowledge

- List files and folders with bounded results.
- Open readable text files.
- Search file and folder names as well as limited text content; hits include the
  match reason, a snippet, and a flag for truncated searches.
- Create text files and Markdown notes, create folders, and rename entries.
- Delete files or empty folders when the configured delete mode allows it. In the
  default mode EVA may only delete entries marked as self-created via stable file
  IDs; renaming does not remove that association.
- Append explicitly stated personal facts to `KNOWLEDGE.md`. When the limit is
  reached old regular notes are removed while the auto-created identity section
  is preserved.

### Contacts and Profile

- Search reachable address books by name, email, or organisation.
- Create, update, or delete contacts with name, email, phone, and organisation
  when the address book grants write access.
- Read your own Nextcloud profile and update selected fields such as display
  name, email, phone, website, address, organisation, role, headline,
  biography, and pronouns.

### Calendar and Tasks

- List calendars and retrieve events within a bounded time window. Repeats with
  RRULE, RDATE, EXDATE, and RECURRENCE-ID are expanded with limits; timed events
  are emitted correctly as UTC.
- Create, update, or delete events with location, description, categories,
  duration, and reminders. Local times are interpreted in the user's timezone;
  date-only values produce all-day events. Explicit ISO 8601 offsets, including
  `Z`, are preserved as absolute instants; only timestamps without an offset
  are interpreted in the user's timezone. Impossible calendar dates and times
  (for example February 30 or hour 25) are rejected instead of being silently
  normalized.
- Recurring events are listed per occurrence; each occurrence carries an
  `#occ=` suffix in its id so a single occurrence can be updated or deleted
  without touching the rest of the series (an occurrence update writes a
  RECURRENCE-ID override, an occurrence delete adds an EXDATE). Passing the
  series id or `scope: "series"` targets the whole series.
- Search for free time slots. EVA queries the CalDAV server with the relevant
  time range directly and does not load the entire calendar.
- List, create, update, complete, and delete VTODO tasks; supported fields
  include due date, description, categories, status, and priority.
- Read-only calendars are rejected before any change is attempted.

### Nextcloud Assistant scheduled tasks

When the official Nextcloud Assistant app is enabled, EVA can list, create,
update, and delete the signed-in user's scheduled assignments. Requests use the
Assistant's current OCS API route and the active Nextcloud session; EVA does not
store credentials or send them to a configurable host. API and authentication
failures are reported instead of being presented as an empty schedule. New
tasks include a title (generated from the prompt's first line when omitted) and
run through the AI providers configured for Nextcloud Assistant.

### Email

When the Nextcloud Mail app and its API are available, EVA can list recent or
unread messages, search by subject/sender/preview, read individual messages, and
return the unread count. Search patterns and result sets are bounded. The mail
index can be disabled separately.

### Shares

- List outgoing and incoming shares.
- Create public link as well as user and group shares with optional password,
  expiry date, write permission, and note.
- Update or delete your own shares via their stable provider ID.
- Existing public tokens and URLs are stripped from list results so they never
  reach the model context or chat history. Only a freshly created link is
  returned once as a result.

### Activity, Time, Weather, and Status

EVA can read your personal Nextcloud activity stream, determine the current date
and time in your timezone, provide technical app/Ollama information, and fetch a
three-day weather forecast from Open-Meteo. Before calculations involving
relative date references the model should always use the time tool.

The weather fetch is an optional external network request. It is separate from
the local RAG and Ollama data flow; anyone who does not want any external
request should not use the weather tool or disable it via the policy.

## 4. Security Model

All tools run in the context of the logged-in Nextcloud user. EVA therefore
receives no global file permissions and may not browse other users' data.
`ToolPolicy` is the central allowlist and distinguishes between read, write, and
destructive actions as well as between Web, Talk, RAG, and TaskProcessing.

Key protective measures:

- Write and destructive actions require explicit confirmation on supported
  interactive interfaces.
- Talk and the normal RAG/TaskProcessing suggestion phase remain read-only.
- Paths are normalised relative to the personal home directory; traversal
  outside that scope is rejected.
- Write content, search runs, result counts, context chunks, and agent rounds
  have fixed upper limits.
- EVA re-checks the current read access before a cached RAG hit is used.
  Entries that are no longer accessible are discarded.
- Ollama URLs accept only the intended HTTP(S) components and no embedded
  credentials, query parameters, or fragments.
- Public share tokens are not passed to the model as existing data.
- Orphaned agent states are cleaned up on a timer.

Further details and the threat model are in
[`SECURITY.md`](SECURITY.md); privacy information is in [`PRIVACY.md`](PRIVACY.md).

## 5. Privacy and Data Locations

Files remain in Nextcloud. Index data lives in the EVA database tables, chat
histories in a per-user-hashed AppData namespace, and action flags in AppData.
Model requests go to the configured Ollama URL. When the Ollama service runs on
a different host, prompt and context leave the Nextcloud host accordingly;
operators must secure that connection themselves.

The core features require no commercial AI API key. Optional external features –
currently weather via Open-Meteo in particular – are not equivalent to the local
knowledge search and should be enabled based on your own privacy requirements.

## 6. Deliberate Limitations

- EVA is not an authorisation system: Nextcloud remains the authoritative source
  for identity, shares, and DAV permissions.
- Unsupported, encrypted, or too-large files are skipped.
- Answer quality depends on extraction, index state, search hits, and the
  selected Ollama model. Source citations do not replace expert review.
- File-context chats require already-indexed files.
- Mail, Talk, Notifications, and Assistant only work when the respective
  Nextcloud apps are installed, enabled, and correctly configured.
- TaskProcessing jobs require a worker; without one they remain queued.
- Live web search is opt-in per instance (off until an administrator enables
  it) and works without an API key through DuckDuckGo and Bing. A search query
  leaves the instance, so it must not be used for the user's own data, and a
  page the reader opens is fetched and quoted - including its pictures - which
  makes the source, not the model's memory, the authority for current topics.
- Reading pages that require JavaScript is a separate, admin-only opt-in
  (`web_search_browser`). It needs Node.js, the `playwright` package and a
  downloaded Chromium build on the server; the settings page reports which of the
  three was found and names the missing one, and `occ eva_ai:browser` reports the
  same from the command line (see [BROWSER-RENDERING.md](BROWSER-RENDERING.md)).
  Without it, such a page yields no text at all rather than wrong text - the
  answer simply has less to stand on.
- Confirmed actions are protected against accidental execution but not
  guaranteed as distributed exactly-once transactions. Concurrent requests or
  infrastructure errors may still require a re-check of state.

## 7. Typical Use Cases

- "Summarise the three selected project reports and name the differences."
- "Which of my notes mention the 2027 budget?"
- "Show my appointments for the next seven days and find a free 45-minute slot
  on Wednesday."
- "Draft a meeting minutes file as Markdown." – EVA shows the planned file path
  and content before execution for confirmation.
- "Find Erika's contact and then create an appointment." – Reading can happen
  directly; each change is confirmed separately.
- "Which unread emails are about the invoice?" – available when the Mail
  integration is enabled.
- "Create a download link for the report, valid until Friday." – the new link is
  returned once after confirmation; subsequent listings mask it.
- "What changed in the newest Nextcloud release?" – a web answer, with the pages
  it used listed as sources under the answer so every claim can be checked.

## 8. Further Documentation

- [`TOOLS.md`](../TOOLS.md) – full tool parameters and return values
- [`CONFIGURATION.md`](CONFIGURATION.md) – all settings and defaults
- [`ARCHITECTURE.md`](ARCHITECTURE.md) – components, data flow, and tables
- [`SECURITY.md`](SECURITY.md) – security boundaries and operational measures
- [`PRIVACY.md`](PRIVACY.md) – processed data and privacy
- [`DEVELOPMENT.md`](DEVELOPMENT.md) – development, build, and tests
- [`FAQ.md`](FAQ.md) – common questions and troubleshooting
