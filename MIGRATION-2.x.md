# Migrating from 1.x to 2.x

The `2.x` branch separates provider protocols from execution. See the [Provider support](README.md#provider-support) table for the current support matrix, and the [executable examples](examples/README.md) for verification limits.

## Construction and execution

Providers no longer select or own a model. Bind a provider and a technical Model to a Chat executor:

```php
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\SystemMessage;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAi;

$chat = new Chat(new OpenAi($apiKey, $httpClient), new Model($modelName));
$request = new ChatRequest(new Conversation([
    new SystemMessage('Answer briefly.'),
    'Hello',
]));
$first = $chat->chat($request);
$second = $chat->chat($first->reply('Explain further.'));
$branch = $chat->chat($first->reply('Give a different example.'));
echo $second->getText();
```

Conversation history is immutable. A response is not a mutable request: `reply()` creates the next request from the original request's options, the complete history and the new message. The provider's `complete()` performs one turn; Chat executes the tool loop.

`chat()` takes only the request: the 1.x `$logger` argument is removed. Pass a PSR-3 logger to the provider constructor (`logger:`). To follow provider attempts and tool executions, implement `Observation\ExecutionObserverInterface` and pass it to `ObservedProvider` and `ToolExecutor`.

## API replacements

| 1.x concept | 2.x replacement |
| --- | --- |
| LlmInterface and provider-owned model | ChatInterface + ChatProviderInterface + ModelInterface |
| Completion | ChatRequest + Conversation |
| CompletionResponse | ChatResponse with final result and all provider turns |
| `getLastMessage()` | `getResult()->getMessage()`, or `getText()` for the text of the answer |
| `LlmTool` (`llm:` argument, `getLlm()`) | `ChatTool` (`chat:` argument, `getChat()`) |
| Retry | RetryProvider for individual turns; explicit RetryChat for tool-free whole calls |
| Llm ordered provider fallback | `new FailoverProvider($first, ...$fallbacks)`, renamed with `withId()`; ModelProvider for per-route model binding |
| `Guard` / `FinishReasonGuard` (`provider:` argument) | `Chat\Guard\GuardChat` / `Chat\Guard\FinishReasonGuardChat` (`chat:` argument) |
| Mutable provider usage counter | UsageCollector with ObservedProvider or ChatUsage |
| `Usage\UsageInterface` / `Usage\Usage` | `Usage\TokenUsageInterface` / `Usage\TokenUsage`; the getters return `?int`: an unknown count is null, not zero |
| `Model\ModelInfo` (`inputCost`, `outputCost`) | `Model\Model` for technical metadata, with an optional `Usage\Pricing\Pricing` (`pricing:` argument) |
| Labels, quality/cost tiers, scores, selection strategies | Application-owned model selection |
| `MessageFactory::create()`, `ContentFactory::create()` | Build `UserMessage`, `SystemMessage`, `AssistantMessage`, `Tool\ToolResult` and the content classes directly |
| `ReasoningEffort::fallback()`, `ServiceTier::fallback()` | Removed. Mistral, which only switches reasoning on or off, sends `high` for every level except `NONE`; 1.x lowered `MEDIUM` and `LOW` to `none`. Other providers reject a level they do not support |
| `Capability::defaults()` | Removed: capabilities left as `null` mean unknown |
| `Capability::multipleFromString()` | `array_map(Capability::from(...), $names)` |

`GuardException::getMessage()` is now the fixed text `Chat response rejected by guard.`, not the guard's own message. The exception thrown by the guard is in `getPrevious()`.

ImageGeneratorInterface is independent of ChatInterface. For a standalone edit, pass reference images to `ImageRequest` and use `OpenAiImages` or `GoogleNative` with a model that supports image input and output. See [Images](docs/images.md).

## Namespaces

Namespaces follow responsibilities, and each provider has its own namespace (see [Architecture](docs/architecture.md)). Update your imports (all names are relative to `ByCerfrance\LlmApiLib`):

| Before | 2.x |
| --- | --- |
| `Completion\Message\*` | `Chat\Conversation\Message\*` |
| `Completion\Content\*` | `Content\*` |
| `Completion\Tool\*` | `Tool\*` |
| `Completion\ResponseFormat\*` | `Chat\ResponseFormat\*`; `TextFormat` is renamed `TextResponseFormat` |
| `Model\CapabilityRequirement` | `Model\CapabilityRequirementInterface` |
| `Completion\FinishReason`, `ReasoningEffort`, `ServiceTier`, `ToolChoice` | `Chat\FinishReason`, `Chat\ReasoningEffort`, `Chat\ServiceTier`, `Chat\ToolChoice` |
| `Guard\GuardException` | `Chat\Guard\GuardException` |
| `Provider\OpenAi` | `Provider\OpenAi\OpenAi` |
| `Provider\Google` | `Provider\Google\Google` |
| `Provider\Mistral` | `Provider\Mistral\Mistral` |
| `Provider\Ovh` | `Provider\Ovh\Ovh` |
| `Provider\Generic` | `Provider\OpenAiCompatible\Generic` |
| `Mcp\OpenApi`, `Mcp\OpenApiTool` | `OpenApi\OpenApi`, `OpenApi\OpenApiTool` |
| `Mcp\AbstractServer` | `Tool\AbstractLazyToolCollection` |

Provider payload builders live in their provider namespace (for example `Provider\Mistral\MistralChatBuilder`). OpenAI-compatible providers extend `Provider\OpenAiCompatible\AbstractOpenAiCompatible`.

Removed without replacement:

- `Choice` and `Choices`: multiple chat choices are not supported; a turn returns one assistant message.
- `ProviderException::getBody()`, `truncateBody()` and `MAX_BODY_LENGTH`: provider error bodies are never retained, as they may echo submitted content. Use the kind, status code, request ID, retry delay and reported usage.

## Provider constructors

1.x providers took `(apiKey, model, client, serviceTier, extraBody, capabilities, id, labels, logger)`. The OpenAI-compatible providers (`OpenAi`, `Mistral`, `Google`, `Ovh`) take `(apiKey, client, id, extraBody, logger, parameterPolicy)`; `Generic` takes the endpoint `uri` first. Rewrite positional calls.

- The model and its capabilities moved to `Model`, which is bound by `Chat`, or by `ModelProvider` for one failover route.
- There is no provider-level service tier. Set it per request with `withServiceTier()` or the `serviceTier:` argument of `ChatRequest`.
- `extraBody` can no longer override reserved or configured fields. In 1.x it was merged last and replaced any field. The constructor rejects `model`, `messages`, `stream`, `n`, `tools`, `tool_choice`, `functions` and `function_call`. A field that the request also sets, such as `temperature`, is rejected when the request is built. Both cases throw `InvalidArgumentException`.
- The default provider ID is the class name alone, for example `OpenAi`. In 1.x it also contained the model name (`OpenAi.<model>`). Pass `id:` to choose another one.

## Options and model capabilities

Unset temperature/top-p now remain null and are omitted, letting the provider choose its defaults. Explicit zero is retained. Use `withTemperature(1)` and `withTopP(1)` only when the selected model supports them and those settings are intentional. Request settings override executor defaults.

The 1.x default of 1000 output tokens is gone. 1.x `Completion` had `maxTokens = 1000` and always sent it. In 2.x an unset `maxTokens` is null and the field is omitted, so the provider's own limit applies. To keep a cap, set `maxTokens` on the `ChatRequest` (constructor argument or `withMaxTokens()`), or set the `Chat` default: `new Chat($provider, $model, maxTokens: 1000)`.

Unknown model support preserves explicit parameters. Known incompatibilities fail under the default STRICT policy, except an unsupported service tier, which is omitted with a warning (as Mistral did in 1.x). OMIT_UNSUPPORTED must be explicitly chosen with logging; consult ParameterPolicy for the supported policy names. Context limits are metadata, not automatic token counting.

VISION denotes image input; IMAGE_OUTPUT denotes image generation. CODE, OCR and MULTIMODAL are not standalone capabilities. Use technical capabilities rather than subjective quality labels.

Google compatibility and GoogleNative are different protocols. Native Google uses v1beta GenerateContent and retains thought signatures in ProviderAssistantMessage. Keep its native history when editing or branching; changing the provider ID, model or protocol rejects that history.

Do not carry legacy manually injected `thinking_budget` into compatibility requests. Use a supported ReasoningEffort setting where the endpoint/model supports it. GoogleNative does not map reasoningEffort; supply documented native `thinkingConfig` through its generationConfig, matched to the model's supported thinking controls. There is no automatic translation between token budgets and thinking levels.

## Tools and recovery

Existing tool collections, MCP and OpenAPI collections feed ChatRequest directly. Arguments are validated with JSON Schema before callbacks execute. ToolCall requires a valid JSON object, not arbitrary JSON. Multiple calls execute sequentially.

`ChatRequest` takes exactly one `ToolCollectionInterface`, in its `tools:` argument and in `withTools()`. 1.x `withTools()` was variadic and accepted single tools and several collections. Put single tools in `new ToolCollection($first, $second)`. No built-in collection merges several collections. `new ToolCollection(...$first, ...$second)` copies their tools into one collection, as 1.x did; it reads each collection immediately, which runs the discovery of an MCP or OpenAPI collection.

`FilteredToolCollection` takes two lists instead of one list with `!` prefixes: `new FilteredToolCollection($tools, include: ['a'], exclude: ['b'])`. Replace `['a', 'b']` with `include: ['a', 'b']` and `['!c']` with `exclude: ['c']`. Two behaviors change: an empty `include` list now exposes no tool (1.x exposed all of them; leave `include` out for no allow-list), and `exclude` applies even when `include` is given (1.x ignored exclusions then). A name starting with `!` is rejected with an `InvalidArgumentException`.

An exception thrown by a tool callback is no longer propagated as is. Under the default `ToolErrorPolicy::STOP`, the chat throws a `RuntimeException` with the message `Tool "name" failed (execution_failed).` and the original exception in `getPrevious()`. Update `catch` blocks that match the callback's own exception class.

Check callbacks that relied on implicit array casts. An integer result such as `42` now reaches the model as `42` rather than `[42]`. Return an explicit array to keep the old list shape. For application objects, return the intended value explicitly or implement `JsonSerializable`; see [callback return values](docs/tools.md#callback-return-values).

Completed invocations are identified by ID plus tool/arguments and restored from conversation history. New IDs may legitimately repeat a tool. An injectable registry supports explicit recovery; this is not an exactly-once guarantee across crashes or external side effects.

RetryProvider and FailoverProvider retain the current turn and completed tool results. RetryChat rejects tool configurations/history to avoid silently repeating whole conversations with effects. Opaque native continuation must remain pinned to its provider.

Retries and failover act on transient failures only: a `ProviderException` whose `isTransient()` returns true, which means the kinds `TRANSPORT`, `RATE_LIMIT` and `UNAVAILABLE`. Any other failure is thrown immediately. 1.x `Retry` retried any `RuntimeException`, and 1.x `Llm` moved to the next provider on any `Throwable`.

`Retry(time, retry, multiplier)` becomes `RetryPolicy(maxAttempts, initialDelayMs, multiplier, maxDelayMs)`. Its defaults are 3 attempts in total, a 500 ms initial delay, a multiplier of 2 and a 30000 ms maximum delay (1.x: 2 attempts, 5000 ms, multiplier 1). `retryOnGuard` exists only on `RetryChat`.

`FailoverProvider` tries its routes in the order given. Routes are no longer filtered by labels or capabilities, nor sorted by a selection strategy. A request that the model of a route is declared not to support fails with `InvalidArgumentException`; it does not move to the next route.

## Accounting

Missing measurements and unknown prices are null, not zero. Input includes cached input; do not sum input, cached input and total tokens together. ChatResponse usage covers its own provider turns, not prior exchanges or delegated chats.

Choose either response-level ChatUsage or provider-attempt observation for a collector. To see failures and delegated consumption, place ObservedProvider inside retries and on actual routes. Compact collectors deliberately require exactly one ingestion per provider record. Price each model's consumption separately before combining costs; currencies remain separate.

## Third-party implementations

- ChatRequestInterface includes tools, error/iteration policy, output modalities, image configuration and immutable setters. `ChatRequest` and `Conversation` are final: implement the interfaces or wrap the classes instead of extending them. `Chat` rebuilds every request as a `ChatRequest` before calling the provider, so provider-specific data goes through the provider's `extraBody`, not through a custom request class.
- ChatResponseInterface includes the final result, all turns, usage, continuation (`toConversation()`, `reply()`) and `getText()`.
- ChatResultInterface includes parsed tool calls and actual provider/model metadata.
- ModelInterface exposes nullable capability knowledge, technical limits/constraints and optional getPricing().
- ChatProviderInterface executes one turn; ImageProviderInterface executes standalone image generation. `Provider\JsonTransport` is internal to the library's providers: build failures with `ProviderException::fromResponse()` in your own provider.
- ImageRequestInterface exposes the prompt, the count, the provider options, `getAspectRatio()` (a portable ratio such as `1:1`, or null) and `getImages()` (ordered image inputs, empty for text-only generation). ProviderImageRequest applies the ImageRequest rules (non-empty prompt, positive count, valid options, ratio and image inputs) to every implementation. Image providers implement `generate(ProviderImageRequestInterface): ImageResultInterface`.
- `FinishReason` has a `RECITATION` case in addition to the four 1.x cases: exhaustive `match` expressions over it must handle that case. Composite reasons such as `content_filter: RECITATION` parse to `RECITATION` (`CONTENT_FILTER` in 1.x), and `FinishReasonGuardChat` rejects it by default.
- `FailureKind` is a new enum, returned by `ProviderException::getKind()`. HTTP 4xx errors with a moderation code (`moderation_blocked`, `content_policy_violation`, `content_filter`) have the kind `CONTENT_REFUSED`, not `INVALID_REQUEST`.
- Lists that cannot be empty take a required first argument: `FailoverProvider($provider, ...$fallbacks)`, `FailoverImageGenerator($generator, ...$fallbacks)`, `TokenUsage::sum($usage, ...$usages)`.
- Streaming interfaces must only be implemented when progressive delivery and cancellation actually work. Synchronous decorators do not implicitly forward streaming.

Always close ChatStream in a finally block when a consumer may stop early. A streaming guard cannot retract already emitted text. RetryStreamingProvider cannot replay a turn after its first emitted event.

For MCP SSE, inject a StreamingTransportInterface into HttpStreamable. JSON-RPC events are correlated, not concatenated. Notifications and shutdown still use PSR-18; supported protocol negotiation, session expiry and reconnect limits are documented in the examples.

## Limits

Image streaming, background MCP GET/resumption and automatic native continuation-token resumption are not implemented.
