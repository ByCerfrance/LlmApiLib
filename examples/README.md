# V2 execution examples

## Local image references and editing

`php examples/google-image-inputs.php` runs two simulated Google image calls: reference-guided generation
and one-shot editing. No network or credentials are needed by default.

For two paid calls, set `GEMINI_API_KEY`, `REFERENCE_IMAGE` (a local file), and `REFERENCE_MIME` (for example
`image/png`), then run `php examples/google-image-inputs.php --live`. Optionally set `GOOGLE_IMAGE_MODEL`.
The example prints output MIME types, byte counts and reported usage without saving generated files.
See [image inputs](../docs/images.md#local-image-inputs-references-and-one-shot-editing) for multiple references.

For step-by-step explanations, start with the [documentation index](../docs/README.md). Return to the [project README](../README.md) for installation and the API overview.

## MCP Streamable HTTP SSE

Run `php examples/mcp-sse.php` for an offline Chat → MCP tool conversation with split SSE responses.

Pass `streamingTransport: new CurlStreamingTransport()` to `Mcp\Transport\HttpStreamable` to enable progressive JSON/SSE responses. Its PSR-18 client continues to send notifications and session shutdown requests. Without a streaming transport, requests go through the PSR-18 client, which reads a JSON or SSE answer in one piece.

The progressive path supports protocol versions 2025-03-26 and 2025-06-18. Configure McpServer with the requested version; initialization validates the returned version and subsequent requests include MCP-Protocol-Version. JSON-RPC IDs are matched strictly. Interleaved notifications go to the optional `notificationHandler` callback; server-initiated requests are explicitly unsupported.

The response stream closes on the correlated result/error or any failure. On the progressive path, expired sessions are cleared; call `shutdown()` and explicitly initialize again. Interrupted calls are never automatically replayed. Background GET streams, Last-Event-ID reconnection/resumption and legacy HTTP+SSE endpoint discovery are not implemented. SSE framing is shared with chat; MCP messages are interpreted independently.

OpenAI, OVH, Mistral, Google compatibility, and Generic use the separated provider/executor contracts and share `Provider\OpenAiCompatible\AbstractOpenAiCompatible`.

Run a deterministic conversation without credentials or network traffic:

```shell
php examples/chat.php
```

The example sends two exchanges with a system prompt, then branches from the first response. Expected request history lengths are 2, 4, 4; final histories are 2 (original), 3 (first response), 5 (second response), 5 (branch).

For a real request, replace the example transport with a PSR-18 HTTP client, supply your OpenAI key to `ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAi`, and configure an available model through `ByCerfrance\LlmApiLib\Model\Model`. The provider sends requests to OpenAI's chat completions endpoint. This example's fixture is not a live provider validation.

## Normalization (offline)

Run `php examples/normalization.php` to compare the compact JSON sent to a provider,
the normalized answer displayed to the application, and the unchanged original history.
The example uses a local provider double and requires no credentials or network access.
See [Normalization](../docs/normalization.md) for options, target selection and mixed text/code examples.

`php examples/image-normalization.php` converts a local fixture to WebP using Imagick when
available, otherwise GD. At least one of these optional extensions is required.
To use your own file and force a backend, run
`php examples/image-normalization.php /path/to/photo.jpg gd` (or `imagick`, or `auto`).
It prints dimensions and byte counts without writing an output file or making model calls.

`php examples/image-request-normalization.php` uses the same `PromptNormalizer` with an
offline `ImageGenerator`. It trims the prompt and resizes a reference before the provider call,
then shows that the original request and output fixture remain unchanged. Either GD or Imagick
is required; no credentials or network are used.

## Available contracts

- `Chat` binds the provider and model. `chat()` accepts a string or a `ChatRequestInterface`.
- `Conversation` retains ordered messages and supports immutable append. Supplied custom messages and nested content must themselves be immutable; do not insert v1's mutable `Choices` container.
- `ChatRequest` supports `maxTokens`, `temperature`, `topP`, `seed`, `responseFormat`, `reasoningEffort`, and `serviceTier`, with immutable setters and conversation replacement.
- Request values override Chat constructor defaults. Null means unspecified: inherit executor defaults, otherwise omit the field. Explicit zero is preserved for sampling options.
- `ChatResponse::toConversation()` returns the complete history, while `getResult()` exposes the final message, finish reason, provider ID, reported model, and HTTP request ID.
- `getUsage()` sums all provider turns in this chat call; `getTurns()` exposes their individual results. Missing metrics remain null, not zero. These totals do not include earlier conversation calls or delegated ChatTool usage. No cumulative counter is attached to Chat or the provider.
- Provider extensions cannot replace the model/history, enable streaming/tools/multiple choices, or overwrite configured fields.

## Provider configuration

The OpenAI-compatible chat providers (`OpenAi`, `Mistral`, `Google`, `Ovh`, `Generic`) accept `apiKey`, a PSR-18 `client`, and optional `id`, `extraBody`, `logger`, `parameterPolicy` and `streamingTransport`. Generic takes a full `uri` (string or PSR-7 URI) as its first argument, not a base URL. `GoogleNative` accepts `apiKey`, `client`, and optional `id` and `generationConfig`. `OpenAiImages` accepts `apiKey`, `client` and an optional `id`. The model belongs to `Chat`, not the provider:

The offline example also accepts a provider name, e.g. `php examples/chat.php mistral`. Available values: `openai` (default), `mistral`, `google`, `ovh`, and `generic`. All use the same local transport fixture.

```php
$provider = new \ByCerfrance\LlmApiLib\Provider\Mistral\Mistral(
    apiKey: $apiKey,
    client: $client,
);
$chat = new \ByCerfrance\LlmApiLib\Chat\Chat(
    provider: $provider,
    model: new \ByCerfrance\LlmApiLib\Model\Model('your-model-id'),
);
```

- Mistral maps `max_completion_tokens` to `max_tokens`. It only switches reasoning on or off: every reasoning effort except `NONE` is sent as `high`, with a logged warning when the level changes. This applies even when the Model restricts `reasoning_effort` to `high`/`none`, because the mapping runs before the Model constraints. Mistral has no service tier: a requested `service_tier` is omitted and logged as a warning. Do not configure both maximum-token spellings.
- Google uses its OpenAI compatibility endpoint. Unspecified sampling options are omitted; explicit options for models with unknown capabilities are preserved, including those in `extraBody`, except `seed`: it is rejected with an `InvalidArgumentException` (`Google compatibility endpoint does not accept seed; use GoogleNative for a seed.`), or omitted with a logged warning under `ParameterPolicy::OMIT_UNSUPPORTED`. Known constraints configured in Model are enforced. Competing `reasoning_effort` and Google thinking level/budget are rejected.
- Payload builders receive the configured provider and selected Model in BuildContext. Root adaptations use ChatPayload so nested schema fields are preserved.
- `OpenAiCompatibleChatTest` covers the shared OpenAI-compatible protocol through `Generic`, without credentials. Each adapter's own test (`OpenAiTest`, `MistralTest`, `GoogleTest`, `OvhTest`, `GenericTest`) extends `OpenAiCompatibleTestCase`, which runs the shared conformance checks. Obsolete 1.x provider fixtures have been removed.

## Current scope

Chat handles text/structured JSON responses, tools, resilience, accounting, standalone images, native Gemini conversational images and text/tool streaming on the OpenAI-compatible providers. Multiple chat choices and generated audio are not supported. Unsupported output parts fail explicitly. A requested JSON format is sent to the API; this is not a local schema-validation guarantee for its response.

Invalid local input uses SPL exceptions. Provider failures reuse ProviderException with FailureKind, HTTP status in getCode(), retry delay, provider/request IDs, finish reason, native error or finish code, and previous causes. Raw provider error bodies are never retained; only short codes are. Underlying transport exceptions may contain sensitive diagnostic context; decorators do not log exception chains.

## Resilience and ordering

Run `php examples/resilience.php` for an offline rate-limit recovery with a simulated wait.

- `RetryProvider` wraps a ChatProviderInterface and retries only a failed model turn. Tools already executed by Chat remain in the request history. Transport failures, HTTP 408/429 and most 5xx responses (including 520 and 529) are transient. See [Failure kinds](../docs/errors.md#failure-kinds) for the non-retryable 5xx exceptions. Refusals, authentication failures, invalid requests, malformed responses and unknown failures are not retried automatically.
- RetryPolicy defaults to three total attempts, 500ms initial delay, multiplier 2, and a 30s maximum delay. Retry-After seconds and HTTP dates are honored. If the server's minimum delay exceeds the configured bound, retry stops rather than sending early. No sleep occurs after the final failure. RetryRunner accepts a millisecond sleeper for deterministic tests.
- `FailoverProvider($first, $second)` tries routes in application-supplied order on transient failures only. It reuses the current turn, including completed tool results. Wrap a route with `ModelProvider($provider, $model)` to bind a different model. The result reports the actual provider and reported model; no ranking or scoring is performed. Its provider ID is `failover`; use `withId()` to change it.
- Each turn starts with the first route. Opaque tool-call continuation fields require a pinned provider: multi-route failover rejects such histories before sending anything. Ordinary text/tool-result histories can cross compatible endpoints; per-route model and payload validation still applies.
- `FailoverProvider(new RetryProvider($a), new RetryProvider($b))` exhausts retries per route. `RetryProvider(new FailoverProvider($a, $b))` repeats the route sequence. Nested attempt budgets multiply; choose deliberately.
- `RetryChat` explicitly regenerates whole tool-free chat calls. It rejects configured tools and tool history; use RetryProvider for tool conversations. Wrapped custom executors must honor the tool-free contract and must not hide side effects. Partial tool-conversation failures never trigger an implicit whole-chat restart.
- `GuardChat($chat, $callback)` validates a completed response and retains it in GuardException. `FinishReasonGuardChat` rejects LENGTH, CONTENT_FILTER and RECITATION by default. RetryChat does not retry guard failures unless `retryOnGuard: true`; even then it does not retry responses containing tool turns.
- `RetryChat(new GuardChat(...))` can retry rejected tool-free responses when enabled. `GuardChat(new RetryChat(...))` validates only the final returned response and cannot trigger the inner retry. Explicit whole-chat retries report usage only for the successful execution; track attempts with ObservedProvider when discarded/failed consumption matters.
- These decorators expose only synchronous chat/provider contracts. They do not advertise streaming support.

## Usage, pricing and observation

Run `php examples/usage.php` for immutable cumulative snapshots and a cache-sensitive price estimate.

- UsageRecord is an immutable leaf with an ID, provider/model metadata, and Measurement values (metric name, unit, nullable value). `fromTokens()` copies measurements from TokenUsageInterface; subsequent external mutations cannot alter the record.
- UsageComposite retains nested entries, exposes deduplicated `getRecords()`, and produces immutable snapshots. Reusing a leaf in a child and its parent counts once; conflicting values for the same ID fail. Totals are computed from leaves only, never by adding an aggregate to its details.
- A UsageTotal exposes `getKnownValue()` and `getUnknownCount()`. `getValue()` is null if any included measurement is unknown. Missing metrics return null from snapshot lookup. Input/output/total tokens are separate metrics, not quantities to sum together; cached input is already included in input.
- UsageCollector retains detail by default. `retainDetails: false` uses compact accumulation with memory proportional to distinct metric/unit pairs and no retained history; snapshots remain immutable. Feed each provider event exactly once in compact mode: it deliberately does not retain an unbounded ID deduplication set. Compact accumulation accepts leaves only, not aggregates.
- `ObservedProvider($provider, $observer)` emits `ExecutionPhase::PROVIDER_STARTED`, `PROVIDER_COMPLETED` and `PROVIDER_FAILED` events (`provider.started`, `provider.completed`, `provider.failed`) with a shared attempt ID. Place it **inside RetryProvider** and on each failover route to observe every attempt. Share a UsageObserver/collector across delegated chats to capture their actual provider consumption once.
- Failed attempts use reported standard `usage` fields when available; unreported metrics are unknown, not zero or an assumed refund. Observing outside retry sees only the overall operation and misses intermediate failures. Successful response totals still describe successful turns only.
- `ChatUsage($chat, $collector)` tracks returned turns, guard-rejected responses and the turns completed before an interrupted tool loop. It cannot see failed provider attempts: use ObservedProvider for that. Repeated tracking of the same live turn object is deduplicated. Choose one of these two methods for chat accounting. `ImageUsage` can share the collector with either method for standalone image calls.
- ToolExecutor accepts an observer for `ExecutionPhase::TOOL_STARTED`, `TOOL_COMPLETED`, `TOOL_FAILED` and `TOOL_REUSED` (`tool.started`, `tool.completed`, `tool.failed`, `tool.reused`). Tool events are diagnostic and are not added to token totals. Delegated provider events account for ChatTool consumption. Events omit prompts, arguments, results and raw exceptions. Observer implementations must not throw; exceptions propagate and may interrupt execution after a recorded tool result.
- Model optionally carries Pricing through `getPricing()`. Rates are application-supplied amounts per `perTokens` (default one million), with explicit currency and separate input/output/cached-input rates. Unknown is null, free is zero. Cached tokens are subtracted from ordinary input before pricing. Unknown cache counts make a differing cache price unknown; equal explicit input/cache rates do not require a cache count.
- UnitPricing handles other units such as images or seconds and rejects incompatible measurements. Cost values can be converted to Measurement for aggregation: currencies remain distinct units and are never implicitly converted. These floating-point amounts are estimates, not invoice-grade decimal accounting. Apply the actual model's rates per record before aggregating costs across models.
- ModelInterface includes `getPricing()`. Custom implementations return a Pricing, or null when no rate is known.

## Standalone and conversational images

Offline demos:

```shell
php examples/images.php
php examples/images.php google
php examples/google-images.php
```

Add `--live` to opt into actual generation: in `images.php`, OpenAI uses OPENAI_API_KEY and Google uses GEMINI_API_KEY; `google-images.php` reads GEMINI_API_KEY, or GOOGLE_APIKEY when it is not set. The Google conversation example performs four requests: generation, editing, then two independent branches. Offline fixtures verify payloads and continuation, not model availability or visual quality.

- `ImageGenerator` binds an ImageProviderInterface and a Model, independently of ChatInterface. ImageRequest has a prompt, count, a portable aspect ratio, input images and provider-specific options; ImageResponse exposes ImageAsset values, reported token usage and provider metadata. ImageAsset holds inline data with its MIME type, a local file path read when the bytes are needed, or a URL reference that is never downloaded.
- `OpenAiImages` calls `/v1/images/generations`, or `/v1/images/edits` when input images are given, and returns base64 images. Explicit size, quality, output format, compression, background, moderation and complexity settings are supported subject to the actual model. Model unsupported fields/allowed values are checked.
- RetryImageGenerator and FailoverImageGenerator reuse bounded retry rules and supplied fallback order. Place ImageUsage inside retries/on each route to retain attempt-level consumption; missing failed consumption is unknown. Image counts and tokens remain distinct metrics. ImageUsage can share the collector used for chat accounting. A separate image collector is optional; its detail can be combined with other ledgers through UsageComposite.
- `GoogleNative` calls **v1beta/models/{model}:generateContent** with x-goog-api-key authentication. As an ImageProviderInterface, it generates one standalone image per request (`responseModalities: IMAGE`); the portable aspect ratio and the `imageSize` option become its `imageConfig`. `Google` still means the separate OpenAI compatibility endpoint. The configured model remains `gemini-3.1-flash-image` for Nano Banana 2; no compatibility-endpoint parity is assumed.
- Request `outputModalities: [OutputModality::TEXT, OutputModality::IMAGE]` (or IMAGE alone) and optional `imageConfig: ['aspectRatio' => '16:9', 'imageSize' => '1K']`. ChatRequest immutable setters and continuation retain these fields. OpenAI-compatible chat rejects image output rather than pretending to support it.
- Native responses preserve ordered visible text/image parts as ArrayContent; ImageContent exposes its ImageAsset. ProviderAssistantMessage also retains the complete native content, including thought signatures and internal thought parts, for exact replay. Internal thought parts are excluded from visible normalized output. Retain the returned conversation for edits/forks; reconstructing only visible content discards continuation metadata.
- Native history is scoped to the same configured provider ID and model. Cross-model/protocol continuation and multi-route failover of native history are rejected. Independent branches copy the immutable history and retain their own later results.
- Native text, inline image/audio/document inputs, JSON formats and function tools are mapped explicitly. Media input must use base64 data URIs (or ImageContent with inline data); arbitrary remote URLs are not fetched. Returned native file references survive replay. Unsupported native parts and incompatible options fail explicitly.
- `serviceTier` is sent as the native root `serviceTier` field (`FLEX` → `flex`, `PRIORITY` → `priority`, `DEFAULT` → `standard`; `AUTO` lets Gemini choose its standard default). Flex requests may queue for minutes and fail with 503 when capacity is shed: configure a long HTTP client timeout and retries.
- Native reasoningEffort and parallelToolCalls mappings are not enabled; configure native thinking options through GoogleNative generationConfig instead. Core request fields cannot be overridden through that configuration. Model constraints remain enforced. Upload APIs, Interactions API and automatic CONTINUATION-token resumption are not implemented.
- ChatRequestInterface includes the output modality and image configuration accessors (`getOutputModalities()`, `getImageConfig()`) and their `with*()` setters. Custom implementations provide them.

References: [Gemini GenerateContent API](https://ai.google.dev/api/generate-content), [Nano Banana models](https://ai.google.dev/gemini-api/docs/image-generation), [OpenAI image API](https://developers.openai.com/api/reference/resources/images).

## Progressive chat streaming

Run `php examples/streaming.php` offline, or add `--live` with an OpenAI key in OPENAI_API_KEY (OPENAI_APIKEY is read when it is not set) and an optional OPENAI_MODEL (default `gpt-4.1-mini`).

- OpenAi, Mistral, Ovh, Google and Generic stream with the class that completes a chat. They share one implementation (`Provider\OpenAiCompatible\StreamingTrait`, used by AbstractOpenAiCompatible). GoogleNative does not stream.
- `stream()` uses a dedicated StreamingTransportInterface, CurlStreamingTransport unless the optional `streamingTransport` constructor argument gives another one, and `complete()` keeps the PSR-18 client. Without the cURL extension and without that argument, or when the endpoint answers a stream request with a JSON body, the answer is delivered in one piece: one `TEXT_DELTA` event, then `COMPLETED`. CurlStreamingTransport pumps cURL multi progressively; PSR-18 alone does not imply unbuffered delivery. The local HTTP regression server waits for client acknowledgement of the first fragment before generating the next one.
- StreamingChat implements StreamingChatInterface in addition to synchronous ChatInterface. `stream()` returns a single-use ChatStream, yielding events typed by `ChatEventType`: `TEXT_DELTA`, `TOOL_DELTA`, `TOOL_STARTED`, `TOOL_COMPLETED` and one `COMPLETED` event carrying the assembled ChatResponse. The final response retains all tool rounds, history and nullable usage.
- Always use `try/finally { $stream->close(); }`, especially when breaking out of iteration early. Close cancels the active HTTP response immediately; it prevents further tool execution and provider turns. Already completed tool effects cannot be cancelled. A cancelled stream does not fabricate a completed response.
- SSE parsing handles arbitrary network splits, UTF-8 byte boundaries, CR/LF/CRLF, comments, multiline data and multiple events per chunk. Incomplete frames are not dispatched. A streamed OpenAI turn must finish with a finish reason and `[DONE]`; interruption is explicit.
- Tool IDs/names/JSON argument fragments are assembled and validated before execution. Deltas are informational, not executable calls. Usage can arrive in the final usage-only chunk and remains unknown when omitted.
- RetryStreamingProvider may retry a transient failure only before the first event of the current turn. Once a text/tool event is emitted, it propagates failure without replay. Completed tools from prior turns remain in the request. Streaming failover is not provided.
- StreamingGuardChat checks the assembled final response; previously emitted text cannot be retracted. StreamingChatUsage records completed responses, including a response rejected by a streaming guard, whichever of the two wraps the other. Cancelled/partial streams may have unreported billed consumption and do not contribute invented zero measurements.
- Ordinary RetryProvider, FailoverProvider, ChatUsage and GuardChat remain synchronous and do not claim streaming support. Native Gemini image streaming and standalone image streaming are not enabled by these interfaces.

## Tool conversations

Run `php examples/tools.php` for an offline tool conversation.

- Configure `ChatRequest(tools: $collection)` using ToolCollection, FilteredToolCollection, McpServer, or OpenApi. Chat owns the execution loop; providers return one turn with parsed ToolCall objects.
- Arguments are validated with `opis/json-schema` before execution. Original invocation JSON preserves nested object/array distinctions. Malformed JSON and duplicate IDs in one response fail before any tool executes.
- `ToolErrorPolicy::STOP` is the default. `RETURN_ERROR` sends a structured error result for unknown tools, invalid arguments, or execution failures. Invalid schema configuration still stops execution; raw exception details are not sent to the model.
- `maxToolIterations` limits execution rounds (default 10, zero disables execution). Several calls in one round execute sequentially, even when `parallelToolCalls` permits the model to request them together. After a required tool round, tool choice becomes AUTO so the model can finish.
- Completed results are recorded before the next provider turn. Repeated IDs with the same tool/arguments reuse their result; new IDs can invoke the same tool again. Conflicting ID reuse fails. The default registry belongs to one chat execution and is reconstructed from completed conversation history on continuation/forks.
- Inject `Chat(registryFactory: fn() => $registry)` to retain results for explicit recovery. Scope a shared registry to one logical conversation: unrelated conversations may reuse provider-generated IDs. A failure under STOP is not recorded as a completed result. Rebuilding a chat from scratch with a new registry does not retain lost results.
- The registry does not guarantee exactly-once execution across crashes, concurrent workers, or side effects completed before an exception. Those require tool-side idempotency or transactions.
- `ChatTool` delegates to a ChatInterface, with array or named-argument prompt builders. It replaces the removed LlmTool API.
- ChatRequestInterface includes the tool settings (tools, tool choice, parallel calls, error policy, iteration limit), ChatResponseInterface the turn list (`getTurns()`), and ChatResultInterface the parsed invocations (`getToolCalls()`). Custom implementations provide them.

## Model constraints and multimodal requests

Run `php examples/multimodal.php` for a local image-input/JSON-schema example. It prints the exact serialized request without network traffic.

- `capabilities: null` (default) means unknown. An explicit list is exhaustive: listed capabilities are supported, absent ones are unsupported, and `[]` supports none. `supports()` returns `true`, `false`, or `null`.
- `VISION` describes image input. `IMAGE_OUTPUT` describes image generation. `CODE`, `OCR`, `MULTIMODAL` and `VIDEO` are removed; use actual input/output capabilities rather than quality judgments. Documents require `DOCUMENT`, not OCR.
- `maxContextTokens` is descriptive metadata: this library does not pretend to count tokens without a tokenizer. A configured `maxOutputTokens` is enforced against requested limits, including extensions.
- `tunable: false` rejects explicit sampling parameters, including seed and top-k extensions. `null` means unknown; `true` does not waive other parameter constraints.
- `unsupportedParameters` replaces implicit `stripFields` behavior. Root fields and generation-option paths such as `response_format.json_schema.strict` are supported; targeting model/history/tools or schema contents is rejected.
- `parameterValues` lists exact allowed scalar values, e.g. `['reasoning_effort' => ['high', 'none']]`. A value outside the list is rejected, or omitted under `OMIT_UNSUPPORTED`; it is never replaced by an allowed one. Mistral applies its own mapping first: every effort except `NONE` is already `high` when the list is checked, so a Mistral model with this example accepts every level.
- Providers default to `ParameterPolicy::STRICT`. Explicit `OMIT_UNSUPPORTED` removes incompatible parameters and requires an injected logger to report each omission. Missing content capabilities and output-size violations remain errors in either mode. An unsupported `service_tier` is always omitted, never rejected; `ChatResult::getServiceTier()` reports the tier actually applied when the provider returns it.
- Existing ImageUrlContent, InputAudioContent, DocumentUrlContent, ArrayContent, and response-format objects are reused. Protocol support still depends on the actual endpoint/model; capability declarations are caller-supplied facts, not a built-in vendor catalog.
- OpenAI chat PDF input maps inline `data:application/pdf;base64,...` documents to file parts. Remote document URLs are rejected for this adapter: load a PDF using `DocumentUrlContent::fromFile()` first. Mistral receives a document URL as a string; Ovh, Google and Generic receive a `document_url` object.
