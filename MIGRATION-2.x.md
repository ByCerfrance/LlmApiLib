# Migrating from 1.x to 2.0

Version 2 separates three things that 1.x providers did at once:

- a **provider** speaks one API (`OpenAi`, `Mistral`, `Google`, `Ovh`, `Generic`, `GoogleNative`);
- a **model** describes what a model can do (`Model`);
- a **chat** binds a provider to a model and runs conversations, including the tool loop (`Chat`).

Most of the migration follows from that. This guide goes through it in the order you will meet the changes. The [reference tables](#reference-tables) at the end list every renamed or removed symbol.

## Before you start

```shell
composer require bycerfrance/llm-api-lib:^2.0
```

- The minimum PHP version does not change: 8.3.
- Two runtime dependencies are added and installed by Composer: `opis/json-schema` (tool arguments are validated) and `psr/log`.
- Streaming needs the `curl` extension. Nothing else needs a new extension.
- 1.x stays available: its history is in [CHANGELOG-1.x.md](CHANGELOG-1.x.md).

## 1. Build a chat instead of a provider with a model

In 1.x a provider owned its model and was itself the object you called. In 2.0 the provider only speaks the protocol; `Chat` binds it to a `Model`.

```php
// 1.x
use ByCerfrance\LlmApiLib\Llm;
use ByCerfrance\LlmApiLib\Provider\OpenAi;

$provider = new OpenAi(apiKey: $apiKey, model: 'gpt-4o', client: $httpClient);
$llm = new Llm($provider);
```

```php
// 2.0
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAi;

$provider = new OpenAi(apiKey: $apiKey, client: $httpClient);
$chat = new Chat($provider, new Model('gpt-4o'));
```

Provider constructors changed. Rewrite positional calls, or use named arguments.

| | Arguments |
| --- | --- |
| 1.x | `apiKey, model, client, serviceTier, extraBody, capabilities, id, labels, logger` |
| 2.0 `OpenAi`, `Mistral`, `Google`, `Ovh` | `apiKey, client, id, extraBody, logger, parameterPolicy, streamingTransport` |
| 2.0 `Generic` | `uri` first, then the same arguments |

- **Model and capabilities** move to `Model`. There is no `withModel()` on a request any more: a chat has one model. Use another `Chat`, or `ModelProvider` for a failover route.
- **Service tier** is set per request (`serviceTier:` or `withServiceTier()`), no longer on the provider.
- **`extraBody`** can no longer replace a field the library sets. The constructor rejects `model`, `messages`, `stream`, `n`, `tools`, `tool_choice`, `functions` and `function_call`. A field that the request also sets, such as `temperature`, is rejected when the request is built. Both throw `InvalidArgumentException`.
- **Provider ID.** The default is the class name alone, `OpenAi`, where 1.x used `OpenAi.<model>`. Pass `id:` to choose another one.
- **Labels, quality and cost tiers, scores and selection strategies** are removed. Choosing a model is the application's job.

## 2. Send requests with `ChatRequest` and `Conversation`

`Completion` was both the request and the response. In 2.0 a `ChatRequest` carries an immutable `Conversation` and the options; the response is a separate object.

```php
// 1.x
use ByCerfrance\LlmApiLib\Completion\Completion;
use ByCerfrance\LlmApiLib\Completion\Message\SystemMessage;

$completion = new Completion([new SystemMessage('Answer briefly.')]);
$completion = $llm->chat($completion->withNewMessage('Hello'));
echo $completion->getLastMessage()->getContent();

$completion = $llm->chat($completion->withNewMessage('Explain further.'));
```

```php
// 2.0
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\SystemMessage;

$request = new ChatRequest(new Conversation([
    new SystemMessage('Answer briefly.'),
    'Hello',
]));
$first = $chat->chat($request);
echo $first->getText();

$second = $chat->chat($first->reply('Explain further.'));
```

`reply()` builds the next request from the options of the original request, the whole history and the new message. The first response is not modified, so you can branch from it several times. A plain string still works for a one-off question: `$chat->chat('Hello')`.

Options keep their names, except the constructor argument `top_p`, which is now `topP`. They are constructor arguments of `ChatRequest` and `with…()` methods:

```php
// 1.x
$completion = (new Completion(['Explain quantum computing']))
    ->withModel('gpt-4o')
    ->withMaxTokens(2000)
    ->withTemperature(0.7);
```

```php
// 2.0: the model is the one of the chat
$request = new ChatRequest(
    new Conversation(['Explain quantum computing']),
    maxTokens: 2000,
    temperature: 0.7,
);
```

A `Chat` can also hold defaults for `maxTokens`, `temperature`, `topP` and `reasoningEffort`; a request overrides them.

Three defaults changed:

- **No more 1000-token limit.** 1.x always sent `maxTokens = 1000`. In 2.0 an unset limit is not sent and the provider's own limit applies. To keep the cap: `new Chat($provider, $model, maxTokens: 1000)`.
- **Unset temperature and top-p are not sent.** The provider chooses. An explicit `0` is kept.
- **Unsupported parameters fail** instead of being removed silently. See [Model metadata](#6-describe-models-with-model).

## 3. Read the response

```php
// 1.x
$response = $llm->chat('Hello');
$text = $response->getLastMessage()->getContent();
$usage = $response->getUsage();
$reason = $response->getFinishReason();
```

```php
// 2.0
$response = $chat->chat('Hello');
$text = $response->getText();
$usage = $response->getUsage();                      // every provider turn of this call
$reason = $response->getResult()->getFinishReason(); // last turn
$history = $response->toConversation();
```

- `getResult()` is the last provider turn: message, tool calls, finish reason, provider ID, model name, request ID, service tier. `getTurns()` lists every turn when tools were called.
- **Usage counts can be unknown.** `Usage\Usage` becomes `Usage\TokenUsage`, and its getters return `?int`: `null` means the provider did not report the value, not zero.
- `FinishReason` gains `RECITATION`. An exhaustive `match` over the enum must handle it. A composite reason such as `content_filter: RECITATION` now parses to `RECITATION` (`CONTENT_FILTER` in 1.x).
- **An answer without content is a failure.** A turn cut by the token limit before any content throws a `ProviderException` of kind `INVALID_RESPONSE`, and a refusal without content one of kind `CONTENT_REFUSED`. 1.x returned a response with an empty content. See [Errors and refusals](docs/errors.md).

## 4. Tools

Tool classes keep their names in the `Tool` namespace. `Chat` runs the loop; a request takes exactly one collection.

```php
// 1.x
use ByCerfrance\LlmApiLib\Completion\Completion;

$completion = (new Completion(['What is the weather in Paris?']))
    ->withTools($weatherTool, $calculatorTool)
    ->withMaxToolIterations(5);
$response = $llm->chat($completion);
```

```php
// 2.0
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;

$request = new ChatRequest(
    new Conversation(['What is the weather in Paris?']),
    tools: new ToolCollection($weatherTool, $calculatorTool),
    maxToolIterations: 5,
);
$response = $chat->chat($request);
```

What changes around tools:

- **One collection per request.** `withTools()` is no longer variadic. Put single tools in a `ToolCollection`. MCP and OpenAPI collections are passed as they are. No built-in collection merges several collections; `new ToolCollection(...$first, ...$second)` copies their tools, which runs the discovery of an MCP or OpenAPI collection immediately.
- **Arguments are validated** against the tool's JSON Schema before the callback runs.
- **A callback exception is wrapped.** Under the default `ToolErrorPolicy::STOP`, the chat throws a `RuntimeException` with the message `Tool "name" failed (execution_failed).` and the original exception in `getPrevious()`. Update `catch` blocks that match the callback's own exception class. The exception implements `Chat\InterruptedChatInterface`, which gives the turns already completed and the history reached.
- **Scalar results are no longer cast to arrays.** A callback returning `42` sends `42` to the model, not `[42]`. See [callback return values](docs/tools.md#callback-return-values).
- **`ToolCall` uses getters**: `getId()`, `getName()`, `getArguments()` instead of the public properties.
- **`LlmTool` becomes `ChatTool`**: the `llm:` argument is `chat:`, and `getLlm()` is `getChat()`.

`FilteredToolCollection` takes two lists instead of one list with `!` prefixes:

```php
// 1.x
new FilteredToolCollection($tools, ['get_weather', 'search']);
new FilteredToolCollection($tools, ['!delete_user']);
```

```php
// 2.0
new FilteredToolCollection($tools, include: ['get_weather', 'search']);
new FilteredToolCollection($tools, exclude: ['delete_user']);
```

- An empty `include` list exposes **no** tool (1.x exposed all of them). Leave `include` out for no allow-list.
- `exclude` applies even when `include` is given (1.x ignored exclusions then).
- Names are the exposed tool names: letters, digits, `_` and `-`. A name starting with `!`, or one that no exposed tool can have, throws `InvalidArgumentException`. MCP and OpenAPI collections expose `files.delete` as `files_delete`.

## 5. Retry, guards and failover

The decorators exist at two levels now: around a **provider** (one turn) or around a **chat** (a whole call).

```php
// 1.x
use ByCerfrance\LlmApiLib\Guard\FinishReasonGuard;
use ByCerfrance\LlmApiLib\Llm;
use ByCerfrance\LlmApiLib\Retry;

$llm = new Llm($openAiProvider, $mistralProvider);
$robust = new Retry(provider: new FinishReasonGuard($llm), time: 5000, retry: 3, multiplier: 2.0, retryOnGuard: true);
```

```php
// 2.0
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\Guard\FinishReasonGuardChat;
use ByCerfrance\LlmApiLib\Chat\RetryChat;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Provider\FailoverProvider;
use ByCerfrance\LlmApiLib\Provider\ModelProvider;
use ByCerfrance\LlmApiLib\Provider\RetryProvider;
use ByCerfrance\LlmApiLib\Resilience\RetryPolicy;

$policy = new RetryPolicy(maxAttempts: 3, initialDelayMs: 5000, multiplier: 2);

// Retry each route, then fail over; the second route has its own model.
$routes = new FailoverProvider(
    new RetryProvider($openAi, $policy),
    new ModelProvider($mistral, new Model('mistral-large-latest')),
);
$chat = new Chat($routes, new Model('gpt-4o'));

// Retry a whole call when the answer is truncated or filtered.
$robust = new RetryChat(new FinishReasonGuardChat($chat), $policy, retryOnGuard: true);
```

| 1.x | 2.0 |
| --- | --- |
| `Retry(provider, time, retry, multiplier)` | `RetryProvider($provider, new RetryPolicy(maxAttempts, initialDelayMs, multiplier, maxDelayMs))` for one turn, `RetryChat($chat, $policy)` for a whole call |
| `new Llm($a, $b)` | `new FailoverProvider($a, $b)` |
| `Guard(provider:, guard:)` | `Chat\Guard\GuardChat($chat, $guard)` |
| `FinishReasonGuard($provider, …)` | `Chat\Guard\FinishReasonGuardChat($chat, …)` |

Behaviour to check:

- **Only transient failures are retried or failed over**: a `ProviderException` whose `isTransient()` is true, that is a transport failure, a rate limit or an unavailable service. 1.x `Retry` retried any `RuntimeException`, and `Llm` moved on after any `Throwable`. An invalid key or an invalid request now fails at once.
- **`maxAttempts` counts every attempt**, the first one included, as `retry` did in 1.x. The defaults are 3 attempts, a 500 ms first delay, a multiplier of 2 and a 30 s maximum delay (1.x: 2 attempts, 5 s, multiplier 1). A `Retry-After` header is honoured.
- **`RetryChat` refuses requests with tools**, so a conversation with side effects is never replayed as a whole. Use `RetryProvider` for those: it retries the failed turn and keeps the tool results already obtained.
- **Routes are tried in the order given.** They are no longer filtered by capabilities or sorted by a strategy. A request that the model of a route is declared not to support fails with `InvalidArgumentException`; it does not move to the next route.
- **`GuardException::getMessage()`** is the fixed text `Chat response rejected by guard.` The exception thrown by your guard is in `getPrevious()`. `FinishReasonGuardChat` also rejects `RECITATION` by default.

## 6. Describe models with `Model`

```php
// 1.x
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Model\ModelInfo;

$model = new ModelInfo(
    name: 'gpt-4o',
    capabilities: [Capability::TEXT, Capability::IMAGE, Capability::TOOLS],
    inputCost: 2.50,
    outputCost: 10.00,
    maxContextTokens: 128_000,
    maxOutputTokens: 16_384,
);
```

```php
// 2.0
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Usage\Pricing\Pricing;

$model = new Model(
    name: 'gpt-4o',
    capabilities: [Capability::TEXT, Capability::VISION, Capability::TOOLS],
    maxContextTokens: 128_000,
    maxOutputTokens: 16_384,
    pricing: new Pricing('USD', input: 2.50, output: 10.00, cachedInput: 2.50),
);
```

- **Costs move to `Pricing`**, which has its own rate for cached input. Without `cachedInput`, the estimated amount is `null` when the provider reports cached tokens or does not report their count. The same rate as `input` gives the 1.x amount, which ignored the cache.
- **Capabilities left out are unknown**, not absent: `new Model('gpt-4o')` restricts nothing. A capability listed as missing makes the matching request fail before it is sent.
- **`Capability::IMAGE` is renamed `VISION`** (image input). `IMAGE_OUTPUT` is image generation. `CODE`, `OCR`, `MULTIMODAL` and `VIDEO` are removed. `Capability::defaults()` and `multipleFromString()` are removed; `array_map(Capability::from(...), $names)` replaces the latter.
- **`stripFields` becomes `unsupportedParameters`**, and a listed parameter makes the request fail instead of being removed. To get the 1.x behaviour, give the provider `parameterPolicy: ParameterPolicy::OMIT_UNSUPPORTED` and a logger: the parameter is then omitted with a warning. An unsupported service tier is always omitted with a warning.
- **Reasoning effort is no longer lowered step by step.** `ReasoningEffort::fallback()` and `ServiceTier::fallback()` are removed. Mistral, which only switches reasoning on or off, sends `high` for every level except `NONE`; 1.x lowered `MEDIUM` and `LOW` to `none`. The other OpenAI-compatible providers send the level as it is, and the endpoint may refuse it. `ReasoningEffort::MINIMAL` is added.
- **A manual `thinking_budget` cannot be combined with a reasoning effort** on the Google compatibility endpoint: the request fails with `InvalidArgumentException`. Use one of the two. `GoogleNative` rejects any reasoning effort: it takes native `thinkingConfig` through its `generationConfig` instead.

## 7. Usage and cost

Providers no longer keep a running total. A response carries its own usage; a `UsageCollector` adds up several calls.

```php
// 1.x
$usage = $llm->getUsage();
$cost = $llm->getCost();
```

```php
// 2.0
use ByCerfrance\LlmApiLib\Chat\ChatUsage;
use ByCerfrance\LlmApiLib\Usage\Measurement;
use ByCerfrance\LlmApiLib\Usage\UsageCollector;

$collector = new UsageCollector();
$chat = new ChatUsage($chat, $collector);

$response = $chat->chat('Hello');
$total = $collector->snapshot()->get(Measurement::TOTAL, Measurement::UNIT_TOKEN)?->getValue();
$cost = $model->getPricing()?->estimate($response->getUsage());
```

- `Usage::addUsage()` and `addTokens()` are replaced by `TokenUsage::sum($first, ...$others)`.
- Missing measurements and unknown prices are `null`, not zero. Input tokens already include cached input: do not add them together.
- To count failed attempts and retries too, wrap the provider in `ObservedProvider` with a `UsageObserver` instead of using `ChatUsage`. Use one of the two for a given collector, not both. See [Usage and pricing](docs/usage-and-pricing.md).

## 8. Logging

`chat()` takes only the request. Pass the PSR-3 logger to the provider:

```php
// 1.x
$response = $llm->chat($completion, logger: $logger);
```

```php
// 2.0
$provider = new OpenAi($apiKey, $httpClient, logger: $logger);
```

To follow provider attempts and tool executions in your own code, implement `Observation\ExecutionObserverInterface` and give it to `ObservedProvider` and `ToolExecutor`.

## 9. MCP and OpenAPI

Both keep their constructors. `OpenApi` moves to its own namespace, and both are passed to `tools:` like any collection.

```php
// 2.0
use ByCerfrance\LlmApiLib\Mcp\McpServer;
use ByCerfrance\LlmApiLib\Mcp\Transport\HttpStreamable;

$mcp = new McpServer(new HttpStreamable(uri: 'https://example.com/mcp', client: $httpClient));
$request = new ChatRequest(new Conversation(['Search the documents about PHP.']), tools: $mcp);
```

- A server answering in SSE is now accepted: the answer is read in one piece. Pass `streamingTransport:` to `HttpStreamable` to receive notifications as they arrive.
- Tool names are exposed with letters, digits, `_` and `-` only, in at most 64 characters, because providers refuse anything else. Discovery fails when two tools get the same exposed name.
- A discovery or transport failure is a `RuntimeException`.
- The MCP client reports the installed library version to the server (1.x always reported `1.0.0`).
- OpenAPI: for POST, PUT and PATCH, an argument the operation does not declare is rejected, unless the body schema allows additional properties or declares no property. An operation without a JSON request body sends no body. A malformed operation fails discovery.

## 10. Other behaviour changes

- **Files.** `fromFile()` on `TextContent`, `ImageUrlContent` and `DocumentUrlContent` only reads local regular files. 1.x accepted any path or URL that PHP could open.
- **Placeholders** of `TextContent` are replaced in a single pass: a value that contains another placeholder is not expanded again.
- **`ImageUrlContent::fromGdImage()`** treats `maxSize` as an upper bound: a smaller image is no longer enlarged.
- **Messages.** `MessageFactory` and `ContentFactory` are removed: build `UserMessage`, `SystemMessage`, `AssistantMessage`, `Tool\ToolResult` and the content classes directly. `new Message(…, Role::ASSISTANT)` and `new Message(…, Role::TOOL)` are rejected; use `AssistantMessage` and `ToolResult`. `AssistantMessage` rejects a tool call that is not a `ToolCall`, and keeps its text when it has tool calls (1.x dropped it).
- **`ProviderException`.** The response body is no longer kept (`getBody()` is removed), because an error body may echo what was submitted. Use `getKind()`, the status code, `getProviderReason()`, the request ID, the retry delay and the reported usage. The constructor's second argument is now the code, not the body.
- **Multiple choices** (`Choice`, `Choices`) are removed: a turn returns one assistant message.
- **Google.** The compatibility endpoint (`Google`) and the native API (`GoogleNative`) are two providers. The compatibility endpoint does not accept `seed`.
- **Mistral.** A request `seed` is sent as `random_seed`, and a document URL as a string (1.x sent `seed` and an object).

## If you implemented library interfaces

- **Providers** implement `Provider\ChatProviderInterface`: `complete(ProviderChatRequestInterface): ChatResultInterface` executes one turn. `AbstractProvider` is replaced by `Provider\OpenAiCompatible\AbstractOpenAiCompatible` for OpenAI-compatible APIs. Build failures with `ProviderException::fromResponse()`; `Provider\JsonTransport` is internal.
- **Requests and conversations.** `ChatRequest` and `Conversation` are final: implement `ChatRequestInterface` and `ConversationInterface`, or wrap the classes. `Chat` rebuilds every request as a `ChatRequest` before calling the provider, so provider-specific data goes through the provider's `extraBody`.
- **Payload builders** move to their provider namespace (`Provider\Mistral\MistralChatBuilder`). `TuningStripBuilder` is removed. A builder receives a `Payload\ChatPayload` for the root of a request, and a `BuildContext` holding the provider and the model.
- **Tool collections.** `Mcp\AbstractServer` becomes `Tool\AbstractLazyToolCollection`. `ToolCollectionInterface::execute()` names its parameter `$call`.
- **Capability requirements.** `Model\CapabilityRequirement` becomes `CapabilityRequirementInterface`.
- **Content classes.** `Content\FileContentTrait` is internal. `TextResponseFormat` is readonly: a class that extends it must be readonly too.
- **Enums can gain cases.** `FinishReason` and `FailureKind` may receive new cases in a minor version when providers add reasons; keep a `default` arm in a `match`.

## Reference tables

All names are relative to `ByCerfrance\LlmApiLib`.

### Namespaces

| 1.x | 2.0 |
| --- | --- |
| `Completion\Message\*` | `Chat\Conversation\Message\*` |
| `Completion\Message\RoleEnum` | `Chat\Conversation\Message\Role` |
| `Completion\Content\*` | `Content\*` |
| `Completion\Tool\*` | `Tool\*` |
| `Completion\ResponseFormat\*` | `Chat\ResponseFormat\*` |
| `Completion\FinishReason`, `ReasoningEffort`, `ServiceTier`, `ToolChoice` | `Chat\FinishReason`, `Chat\ReasoningEffort`, `Chat\ServiceTier`, `Chat\ToolChoice` |
| `Guard\GuardException` | `Chat\Guard\GuardException` |
| `Provider\OpenAi`, `Google`, `Mistral`, `Ovh` | `Provider\OpenAi\OpenAi`, `Provider\Google\Google`, `Provider\Mistral\Mistral`, `Provider\Ovh\Ovh` |
| `Provider\Generic` | `Provider\OpenAiCompatible\Generic` |
| `Mcp\OpenApi`, `Mcp\OpenApiTool` | `OpenApi\OpenApi`, `OpenApi\OpenApiTool` |
| `Mcp\AbstractServer` | `Tool\AbstractLazyToolCollection` |
| `Mcp\McpServer`, `Mcp\McpTool`, `Mcp\Transport\*`, `Model\Capability`, `Payload\BuildContext`, `Payload\BuilderInterface`, `Payload\PayloadBuilder`, `Provider\ProviderException` | Same namespace |

### Replaced

| 1.x | 2.0 |
| --- | --- |
| `LlmInterface` | `Chat\ChatInterface` (a whole call), `Provider\ChatProviderInterface` (one turn) |
| `Llm` | `Chat\Chat`; `Provider\FailoverProvider` for several providers |
| `Completion\Completion`, `Completion\CompletionInterface` | `Chat\ChatRequest`, `Chat\ChatRequestInterface`, with `Chat\Conversation\Conversation` |
| `Completion\CompletionResponse`, `Completion\CompletionResponseInterface` | `Chat\ChatResponse`, `Chat\ChatResponseInterface` |
| `getLastMessage()->getContent()` | `getText()`, or `getResult()->getMessage()` |
| `Completion::withNewMessage()` | `ChatResponse::reply()`, or `Conversation::withNewMessage()` |
| `count($completion)`, `foreach ($completion as $message)` | The same on `ChatRequest::getConversation()` or `ChatResponse::toConversation()` |
| `CompletionResponseInterface::getFinishReason()` | `getResult()->getFinishReason()` |
| `Retry` | `Provider\RetryProvider`, `Chat\RetryChat`, with `Resilience\RetryPolicy` |
| `Guard\Guard`, `Guard\FinishReasonGuard` | `Chat\Guard\GuardChat`, `Chat\Guard\FinishReasonGuardChat` |
| `Completion\Tool\LlmTool` | `Tool\ChatTool` |
| `Model\ModelInfo` | `Model\Model`, with `Usage\Pricing\Pricing` |
| `ModelInfo` public properties (`$name`, `$capabilities`, `$maxContextTokens`, `$maxOutputTokens`, `$tunable`) | `Model::getName()`, `getCapabilities()`, `getMaxContextTokens()`, `getMaxOutputTokens()`, `isTunable()` |
| `ModelInfo::supports($a, $b): bool` | `Model::supports($capability): ?bool`, one capability per call, `null` when unknown |
| `ModelInfo::computeCost()` | `Pricing::estimate()` |
| `Model\CapabilityRequirement` | `Model\CapabilityRequirementInterface` |
| `Usage\UsageInterface`, `Usage\Usage` | `Usage\TokenUsageInterface`, `Usage\TokenUsage` |
| `Completion\ResponseFormat\TextFormat` | `Chat\ResponseFormat\TextResponseFormat` |
| `Provider\AbstractProvider` | `Provider\OpenAiCompatible\AbstractOpenAiCompatible` |
| `Payload\Builder\MistralCompletionBuilder` | `Provider\Mistral\MistralChatBuilder` |
| `Model\Capability::IMAGE` | `Model\Capability::VISION` |

### Removed

| 1.x | What to do |
| --- | --- |
| `Completion::withModel()`, `getModel()` | Bind the model with `Chat` or `ModelProvider` |
| Provider `serviceTier`, `capabilities`, `labels` arguments | Per-request service tier; capabilities on `Model`; no labels |
| `Model\QualityTier`, `Model\CostTier`, `Model\SelectionStrategy`, scores | Select the model in your application |
| `Completion::withSelectionStrategy()`, `withLabels()`, `Llm::filter()`, `filterByLabels()`, `filterByCapabilities()`, `sortByStrategy()`, `getProviders()`, `LlmInterface::getScoring()`, `getLabels()`, `getCapabilities()`, `supports()` | None: routes are tried in the order given; ask the `Model` what it supports |
| Provider `getExtraBody()` | None |
| `Llm::getUsage()`, `getCost()`, `getMaxContextTokens()`, `getMaxOutputTokens()` | `UsageCollector` and `Pricing`; `Model::getMaxContextTokens()`, `getMaxOutputTokens()` |
| `chat($completion, $logger)` | `logger:` on the provider |
| `Completion\Message\MessageFactory`, `Completion\Content\ContentFactory` | Build messages and contents directly |
| `Completion\ReasoningEffort::fallback()`, `Completion\ServiceTier::fallback()` | None: values are not lowered |
| `Model\Capability::defaults()`, `multipleFromString()`, `CODE`, `OCR`, `MULTIMODAL`, `VIDEO` | None; `array_map(Capability::from(...), $names)` |
| `Completion\Message\Choice`, `Completion\Message\Choices` | None: one message per turn |
| `Provider\ProviderException::getBody()` | `getKind()`, `getProviderReason()`, status code, request ID |
| `Payload\Builder\TuningStripBuilder`, `ModelInfo::$stripFields`, `getStrippedFields()` | `Model(unsupportedParameters:)`, `ParameterPolicy::OMIT_UNSUPPORTED` |
| `LlmDecoratorTrait`, `getProvider()` on `Retry` and `Guard` | Implement `ChatInterface` or `ChatProviderInterface` and delegate |
| `Usage\Usage::addUsage()`, `addTokens()` | `TokenUsage::sum()` |
| `Usage\Usage::jsonSerialize()` | None: read the getters |

## New in 2.0

Not needed to migrate, but worth knowing: [streaming](docs/streaming.md), [image generation](docs/images.md), [prompt and response normalization](docs/normalization.md), and [typed provider failures](docs/errors.md).
