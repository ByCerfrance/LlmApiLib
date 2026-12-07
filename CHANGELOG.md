# Changelog

All notable changes to this project will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.0.0] - 2026-12-07

Version 2 separates providers, models and chat execution. It is not compatible with 1.x: follow the [migration guide](MIGRATION-2.x.md).

### Added

**Chat**
- `Chat\Chat` binds a provider to a `Model\Model` and runs conversations. `ChatRequest` carries an immutable `Conversation` and the options; `ChatResponse` gives the final result, every provider turn and the token totals of the call.
- `ChatResponse::reply()` continues a conversation with the options of the original request, `toConversation()` returns the history reached and `getText()` the answer text.
- Defaults for maximum output tokens, sampling and reasoning effort on `Chat`, with per-request overrides.
- `ReasoningEffort::MINIMAL`.
- `Chat\InterruptedChatInterface`: a call that fails after completed provider turns (tool failure, iteration limit, provider failure on a later turn) carries those turns and the history reached, so usage is counted and the application can continue.

**Providers**
- `Provider\ChatProviderInterface`, which executes one turn, implemented by `OpenAi`, `Mistral`, `Google`, `Ovh`, `Generic` and the new `GoogleNative` (Gemini v1beta GenerateContent).
- `RetryProvider`, `FailoverProvider` and `ModelProvider` (a model per failover route), with `Resilience\RetryPolicy`: bounded backoff, `Retry-After` support and injectable waiting.
- Typed failures: `ProviderException::getKind()` returns a `FailureKind` (`TRANSPORT`, `RATE_LIMIT`, `UNAVAILABLE`, `AUTHENTICATION`, `INVALID_REQUEST`, `CONTENT_REFUSED`, `INVALID_RESPONSE`, `UNKNOWN`), with the status code, request ID, retry delay, reported usage, `getProviderReason()` (the provider's error code), `getProviderParameter()` (the rejected field) and `getFinishReason()`. An error object sent with a successful status, in a body or in a stream, gets the kind of its code.
- `FinishReason::RECITATION`.
- `ChatResultInterface::getServiceTier()` reports the tier that processed a turn. `GoogleNative` sends the request `ServiceTier` as the native Gemini tier.
- `ParameterPolicy`: a parameter the model is declared not to support fails by default, or is omitted with a logged warning under `OMIT_UNSUPPORTED`.

**Streaming**
- `Chat\Streaming\StreamingChat::stream()` returns a `ChatStream` of `ChatEvent` objects (`ChatEventType`: text and tool fragments, tool execution, completed response), with explicit cancellation. `OpenAi`, `Mistral`, `Google`, `Ovh` and `Generic` stream; `GoogleNative` does not.
- `Transport\CurlStreamingTransport` delivers the response progressively, with an idle timeout (`idleTimeoutMs`), a connection timeout and an optional limit on the whole transfer. Providers take it through an optional `streamingTransport` argument.
- `stream()` answers in one piece when progressive delivery is not available: without the cURL extension, or when the endpoint answers plain JSON.
- `RetryStreamingProvider` retries a turn only before its first event; `StreamingGuardChat` and `StreamingChatUsage` guard and count streamed chats.

**Tools**
- Tool arguments are validated against the tool's JSON Schema (`opis/json-schema`) before the callback runs.
- `ToolErrorPolicy` (`STOP`, `RETURN_ERROR`) and injectable invocation registries.
- MCP: Streamable HTTP answers in SSE as well as JSON, strict correlation, negotiated protocol version and notification callbacks. An SSE answer is read in one piece by default, or progressively with a streaming transport.

**Images**
- `Image\ImageGenerator` generates images independently of chat, with `RetryImageGenerator`, `FailoverImageGenerator` and `ImageUsage`, and a portable `aspectRatio`.
- `OpenAiImages`: GPT Image generation and editing with reference images.
- `GoogleNative`: generation, editing with reference images, and conversational editing that preserves thought signatures.
- `Image\ImageAsset`, built with `fromBytes()`, `fromBase64()`, `fromUrl()` or `fromLocalFile()`, which reads the file only when the image is needed.

**Usage and pricing**
- `Usage\UsageCollector` with immutable records, snapshots and compact accumulation; `ChatUsage` counts responses, `ObservedProvider` with `UsageObserver` counts every provider attempt, failed ones included. `UsageBoundary` keeps the two from being mixed in one collector.
- `Usage\Pricing\Pricing` estimates costs with cached-input rates, per-unit rates and explicit currencies. Unknown quantities and prices stay unknown.
- Reasoning tokens are included in the output count for Gemini, on the native API and on the compatibility endpoint.
- `Observation\ExecutionObserverInterface` receives provider attempts and tool executions (`ExecutionPhase`).

**Content and normalization**
- Opt-in prompt and response normalization for chats, streams and image requests: `PromptNormalizer` with explicit targets, `ResponseNormalizer`, text cleanup and JSON minification (`TextNormalizer`), image resizing and conversion through GD or Imagick (`ImageNormalizer`).
- `RawJsonContent` for already-encoded JSON, and an optional `Content\TextFormat` on `TextContent`.
- OpenAI receives documents as inline PDF files.

**Documentation**
- Guides in `docs/`, and thirteen examples in `examples/` that run offline.

### Changed

**Structure**
- Namespaces follow responsibilities: `Chat` (with `Conversation`, `Guard`, `Streaming`, `ResponseFormat`), `Content`, `Tool`, `Image`, `Model`, `Usage`, `OpenApi`, and one namespace per provider. The `Completion` and `Guard` root namespaces are gone.
- Providers no longer own a model. Their constructors take `(apiKey, client, id, extraBody, logger, parameterPolicy, streamingTransport)`; `Generic` takes the endpoint first. The default provider ID is the class name, without the model.
- `Retry`, `Guard` and `FinishReasonGuard` become `RetryProvider` and `RetryChat`, `GuardChat` and `FinishReasonGuardChat`. `LlmTool` becomes `ChatTool`.
- Renamed: `RoleEnum` to `Role`, `Model\CapabilityRequirement` to `CapabilityRequirementInterface`, `ResponseFormat\TextFormat` to `TextResponseFormat`, `Capability::IMAGE` to `VISION`, `Mcp\AbstractServer` to `Tool\AbstractLazyToolCollection`, `Usage\Usage` and `UsageInterface` to `Usage\TokenUsage` and `TokenUsageInterface`, `Payload\Builder\MistralCompletionBuilder` to `Provider\Mistral\MistralChatBuilder`.
- Payload builders receive a `Payload\ChatPayload` for the root of a request, where 1.x passed the `Completion`.
- `psr/log` and `opis/json-schema` are runtime dependencies.

**Requests and options**
- No default output limit: 1.x always sent a limit of 1000 tokens. Unset temperature and top-p are not sent.
- The `ChatRequest` constructor argument for top-p is `topP` (`top_p` on `Completion`).
- `chat()` takes only the request; the logger is given to the provider.
- The service tier is set per request, not on the provider.
- `extraBody` cannot replace a field the library sets.
- A parameter the model is declared not to support fails instead of being removed. An unsupported service tier is omitted with a warning.
- Mistral sends `high` for every reasoning effort except `NONE`, with a warning when the level changes; 1.x lowered `MEDIUM` and `LOW` to `none`. Mistral also receives `seed` as `random_seed` and a document URL as a string.
- The Google compatibility endpoint rejects `seed`, and a reasoning effort combined with a thinking level or budget in `extraBody`.

**Responses and failures**
- Token counts are nullable: an unknown count is `null`, not zero.
- Retries and failover act on transient failures only (transport, rate limit, unavailable service). 1.x retried any `RuntimeException` and failed over on any `Throwable`.
- Retry defaults are 3 attempts, a 500 ms first delay doubled at each attempt, and a 30 s maximum delay (1.x: 2 attempts, 5 s, constant). `RetryChat` refuses requests with tools.
- Failover routes are tried in the order given. They are no longer filtered by capabilities: a request that the model of a route is declared not to support fails.
- HTTP 408, 429 and 5xx are transient, except 501, 505, 506, 508, 510 and 511. A 4xx with a moderation code is `CONTENT_REFUSED`.
- A refusal or a token-limit cut before any content is a failure, where 1.x returned an empty answer. So is a Mistral finish reason of `error`. `content_filter: RECITATION` parses to `FinishReason::RECITATION`.
- `GuardException::getMessage()` is a fixed text; the guard's own exception is in `getPrevious()`. It carries a `ChatResponseInterface`. `FinishReasonGuardChat` also rejects `RECITATION` by default.
- The second argument of the `ProviderException` constructor is the code, where 1.x took the body.

**Tools, MCP and OpenAPI**
- A request takes one `ToolCollectionInterface`; `withTools()` is no longer variadic.
- `FilteredToolCollection` takes `include` and `exclude` lists instead of one list with `!` prefixes. An empty `include` list exposes no tool, exclusions always apply, and a name that no exposed tool can have is rejected.
- `ToolCall` exposes `getId()`, `getName()`, `getArguments()` and `getAdditionalFields()` instead of public properties. The arguments of a call received from a provider must be a JSON object. `ToolCollectionInterface::execute()` names its parameter `$call`.
- An exception thrown by a tool callback is wrapped; the original is in `getPrevious()`.
- Tool callbacks keep scalar results instead of casting them to arrays, and serialize objects through their public contracts. Media content is rejected as a tool result. See [callback return values](docs/tools.md#callback-return-values).
- MCP and OpenAPI tool names are exposed with letters, digits, `_` and `-` only, in at most 64 characters; discovery fails when two tools get the same name.
- MCP and OpenAPI discovery and transport failures, and malformed tool definitions, are `RuntimeException`.
- OpenAPI: for POST, PUT and PATCH, arguments the operation does not declare are rejected, unless the body schema allows additional properties or declares no property. An operation without a JSON request body sends no body.
- The MCP client reports the library version read from Composer.

**Messages and content**
- `new Message()` rejects the roles `ASSISTANT` and `TOOL`: use `AssistantMessage` and `ToolResult`. `AssistantMessage` rejects a tool call that is not a `ToolCall`, and keeps its text alongside tool calls.
- `fromFile()` on `TextContent`, `ImageUrlContent` and `DocumentUrlContent` reads local regular files only.
- `TextContent` placeholders are replaced in a single pass.
- `ImageUrlContent::fromGdImage()` treats `maxSize` as an upper bound.
- `TextResponseFormat` is readonly. `Content\FileContentTrait` is internal.

**Models**
- `Model\Model` replaces `ModelInfo`: capabilities left out are unknown, costs move to an optional `Pricing`, `stripFields` becomes `unsupportedParameters`, and the public properties become getters.
- Image input is the capability `VISION`; image generation is `IMAGE_OUTPUT`. A document no longer implies OCR.

### Removed

- `Llm`, `LlmInterface`, `Completion`, `CompletionInterface`, `CompletionResponse`, `CompletionResponseInterface`, `AbstractProvider`, `LlmDecoratorTrait`, the `getExtraBody()` method of providers and their mutable usage counters.
- Labels, quality and cost tiers, scores and selection strategies: the application chooses its models.
- `Completion::withModel()`: a chat has one model.
- `Choice` and `Choices`: a turn returns one assistant message.
- `MessageFactory` and `ContentFactory`.
- `ReasoningEffort::fallback()` and `ServiceTier::fallback()`.
- `Capability::defaults()`, `Capability::multipleFromString()` and the cases `CODE`, `OCR`, `MULTIMODAL` and `VIDEO`.
- `ProviderException::getBody()`: an error body may echo submitted content.
- `Payload\Builder\TuningStripBuilder`.
- `Usage::addUsage()`, `addTokens()` and `jsonSerialize()`: add usages with `TokenUsage::sum()`.

## Older releases

The 1.x release history is archived in [CHANGELOG-1.x.md](./CHANGELOG-1.x.md).
