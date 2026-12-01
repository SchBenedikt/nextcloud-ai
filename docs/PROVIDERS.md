# AI providers

Chat providers and the Ollama embedding service are separate. Changing the chat
provider does not migrate or rebuild the document index.

## Configure a profile

1. Open **Settings → Models → Add AI provider**.
2. Choose a template. It fills the API base URL, not a model or pricing tier.
3. Enter a display name and exact chat model ID.
4. Enter an API key, or explicitly disable authentication for a server that
   accepts unauthenticated requests. Saving with authentication disabled also
   removes any API key previously stored for this profile.
5. Choose **Save & use provider**. In the provider list, open its actions and
   choose **Check connection** to verify the saved endpoint, credentials and
   selected model. EVA shows the result and any provider error in Settings.
   A successful connection check confirms the provider's model-list endpoint;
   send a short chat to verify inference and model-specific features.

Provider actions are confirmed against the settings returned by Nextcloud before
EVA shows a success notice. The shared Settings form updates from that confirmed
response immediately, while unrelated edits remain pending for the main **Save
changes** action. If the server response omits or disagrees with a changed
setting, EVA reports the save as unconfirmed instead of showing a success notice.

Editing an existing inactive profile saves its configuration without changing
the active chat provider. This lets you configure a dedicated embedding profile
without redirecting chat. Its API key is stored against that exact profile ID,
even while another provider remains active. A newly added profile is still
selected for chat when it is saved; you can switch chat back independently afterward.

Store up to 20 compatible profiles, including multiple profiles for one service.
Each has an independent encrypted key. Ollama and Groq are built-in providers;
their IDs cannot be reused by custom profiles.

An OpenAI-compatible profile may also define an exact `embedding_model` and
`embedding_dimension`. In its **Document embeddings** section, opt it into
automatic file indexing to send indexed file text to that endpoint. This choice
is separate from the active chat provider; changing a chat model does not change
the embedding destination.

## Templates and protocol

Compatible profiles use `POST {base URL}/chat/completions` with bearer
authentication unless `auth` is explicitly `none`. Templates cover these
services; consult their documentation for current model IDs and account access:

| Template | Documentation |
| --- | --- |
| OpenAI | [Chat Completions](https://platform.openai.com/docs/api-reference/chat) |
| Google Gemini | [OpenAI compatibility](https://ai.google.dev/gemini-api/docs/openai) |
| Mistral | [Migration and compatibility](https://docs.mistral.ai/resources/migration-guides) |
| DeepSeek | [API setup](https://api-docs.deepseek.com/) |
| OpenRouter | [API overview](https://openrouter.ai/docs/api/reference/overview) |
| Together AI | [OpenAI compatibility](https://docs.together.ai/docs/openai-api-compatibility) |
| xAI | [API reference](https://api.x.ai/docs/) |
| LM Studio | [OpenAI compatibility](https://lmstudio.ai/docs/developer/openai-compat) |
| vLLM | [Compatible server](https://docs.vllm.ai/en/latest/serving/openai_compatible_server.html) |

A custom template supports other servers with the same contract. Ollama uses
its native API; Groq has its existing dedicated adapter. This is protocol
compatibility, not a claim that every model supports every tool or modality.
Anthropic's native Messages API and Azure's deployment-specific authentication
are not separate native adapters here. A compatible gateway may expose those
models; review that gateway's own data flow.

## Local servers

LM Studio and vLLM templates use localhost examples and default to no key.
Change these settings to match your deployment. Localhost means the Nextcloud
server, or its container, rather than your laptop. With authentication disabled,
EVA omits Authorization instead of sending a placeholder secret. Existing
profiles without `auth` keep API-key authentication.

## Images and audio

Optional `image_model`, `audio_model`, `tts_model` and `tts_voice` fields select
the existing image-generation, image-editing, transcription and speech
endpoints. On Nextcloud 36, EVA uses `/images/edits` for the native image edit
TaskProcessing type. Configure these fields only when the provider implements
the corresponding contract. Chat compatibility alone does not establish image
or audio compatibility.

## Data and keys

The active provider receives prompts, relevant conversation context, retrieved
excerpts and tool results needed for the request. Keys are encrypted in
Nextcloud user configuration, separate from profile JSON. A blank key field
keeps a stored key while authentication remains enabled; turning authentication
off removes that profile's stored key. The status response exposes only
`providerKeys` presence flags.

Base URLs must be plain HTTP(S) URLs without embedded credentials, query strings
or fragments. Review [Privacy](PRIVACY.md) and [Security](SECURITY.md) before
changing providers.

## Endpoint redirects and network access

OpenAI-compatible model discovery, chat completions (including server-sent event
streaming when requested), image generation/editing, transcription/translation
and speech requests do not follow HTTP redirects.
A 3xx response is handled as a provider error. Configure the final API base URL
in the profile rather than relying on an HTTP-to-HTTPS or host redirect. This
also prevents a 307/308 from forwarding a request body to another destination.
Returned image downloads already reject redirects and continue to do so.

Requests continue through Nextcloud's HTTP client, preserving its certificate,
proxy and remote-host validation. EVA does not set `allow_local_address` to bypass
those checks. On the inspected Nextcloud 35 installation, system-wide
`allow_local_remote_servers` can permit local destinations; this is broader than
an EVA-specific endpoint allowlist. Redirect rejection alone is not a complete
SSRF policy or DNS-rebinding defense. EVA's own provider endpoint policy adds
exact administrator-approved private origins, reserved and metadata address
rejection, bounded DNS resolution and transfer-time DNS pinning, as described
below. Adversarial and live transport verification of that policy remains
pending; see the [backend migration ledger](BACKEND-ROADMAP.md).

## EVA-owned destination policy

Custom OpenAI-compatible requests now also pass `ProviderEndpointPolicy` at the
actual HTTP transport boundary. The policy applies to model checks, chat, images,
all audio operations and provider-returned image downloads. It resolves and
classifies all addresses, rejects ambiguous CNAME responses and excessive DNS
work, and replaces the cURL DNS mapping immediately before transfer with the
validated addresses. Credentials in URLs, fragments, encoded/noncanonical hosts,
link-local, metadata, multicast and reserved targets are rejected. Public
connections require HTTPS. IPv4-mapped IPv6 addresses receive IPv4 classification.
The DNS pin uses the exact hostname from the outgoing request URI so cURL applies
the validated address set when a URL uses a case variant or a trailing dot.

Private/loopback endpoints require an exact administrator-owned origin, including
scheme and effective port, in the app configuration `provider_private_origins`:

```sh
php occ config:app:set eva_ai provider_private_origins --value='["http://127.0.0.1:1234","https://models.internal:443"]'
```

The setting is read directly from instance IConfig, never personal settings.
Omitting the port in the allowlist does not grant access. HTTP also requires an
approved origin. Link-local and metadata destinations remain blocked even when
listed. Nextcloud's own local-address policy still applies, so an approval here
alone does not override a stricter core policy. Existing private custom providers
need this explicit approval when upgrading. Built-in Ollama is unchanged by this
custom-provider policy, preserving the app's default installation behavior.

Transport uses Nextcloud's HTTP client and certificate checks with a guarded
cURL handler. Explicitly configured proxies are rejected: proxy-side DNS cannot
be proven to use the locally checked destination. Implicit environment proxies
are disabled for these requests. Deployments that require a proxy need a reviewed
proxy-side egress policy and a future compatible transport mode; do not disable
this guard to make a proxy work. DNS names defined only in `/etc/hosts` are not
resolved by this policy; use a literal approved address or a DNS record. No
connection or transfer to a hosted provider is performed during app installation.

## Live contract smoke tests

`tools/provider-smoke.php` verifies a *configured* provider end to end. It is
opt-in and operator-run — CI never executes it, so offline builds stay
independent of any account or network.

```sh
# Groq (key read from the environment, never printed)
EVA_SMOKE_GROQ_KEY=gsk_... php tools/provider-smoke.php \
    --provider=groq --model=openai/gpt-oss-20b --cases=models,chat,stream,tools

# Any OpenAI-compatible endpoint, including Ollama's /v1 surface
php tools/provider-smoke.php --provider=ollama --model=qwen3 --cases=chat,stream
php tools/provider-smoke.php --provider=openai \
    --base-url=https://your-gateway.example/v1 --model=your-model \
    --key-env=EVA_SMOKE_KEY --cases=chat,tools,images,audio
```

Cases map to the supported task types: `models` (discovery), `chat`
(completion), `stream` (SSE, including an abort-after-750 ms cancellation
probe), `tools` (function calling), `images` (`/images/generations`) and
`audio` (`/audio/transcriptions` with a generated silence WAV). Providers or
models that lack a modality report the case as `unsupported` rather than
failing — the capability matrix is per endpoint, not assumed. Each report
records the provider, base URL, model, per-case status
(`pass`/`fail`/`unsupported`), answer previews, token usage, stream delta
counts and cancellation behavior as JSON on stdout or `--out=file.json`.
Authentication failures, rate limits and provider 5xx are `fail`; missing
endpoints are `unsupported`.

Keys are read only from the environment variable named by `--key-env`
(`EVA_SMOKE_GROQ_KEY`, `EVA_SMOKE_OPENAI_KEY` by default) and are never
printed or written to the report. Redirects are not followed, so credentials
cannot leak to a different host. Run `php tools/provider-smoke.php
--self-test` for the offline fixture checks; `tests/ProviderSmokeTest.php`
covers the same path in CI.
