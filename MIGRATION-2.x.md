# Migration from 1.x to 2.0

Version 2 divides the work of a 1.x provider into three objects:

- A **provider** speaks to one API. The providers are `OpenAi`, `Mistral`, `Google`, `Ovh`, `Generic` and `GoogleNative`.
- A **model** describes one model (`Model`).
- A **chat** connects a provider to a model and runs conversations (`Chat`). The chat also runs the tool loop.

Do the steps in the order of this guide. The [reference tables](#reference-tables) list each 1.x symbol that has a new name or that does not exist in 2.0.

## Before you start

```shell
composer require bycerfrance/llm-api-lib:^2.0
```

- The minimum PHP version stays 8.3.
- Composer installs two new dependencies: `opis/json-schema` and `psr/log`.
- Streaming uses the `curl` extension. No other new extension is necessary.
- Version 1.x stays available. [CHANGELOG-1.x.md](CHANGELOG-1.x.md) contains its history.

## 1. Connect a provider to a model with `Chat`

In 1.x, a provider contained its model, and you called the provider. In 2.0, `Chat` connects a provider to a `Model`.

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

The order of the provider constructor arguments is different. Use named arguments, or use the new order:

| | Arguments |
| --- | --- |
| 1.x | `apiKey, model, client, serviceTier, extraBody, capabilities, id, labels, logger` |
| 2.0 `OpenAi`, `Mistral`, `Google`, `Ovh` | `apiKey, client, id, extraBody, logger, parameterPolicy, streamingTransport` |
| 2.0 `Generic` | `uri` first, then the same arguments |

**Behavior changes**

- A chat has one model. To use a different model, create a different `Chat`. For a failover route, use `ModelProvider`.
- Give the capabilities to `Model`.
- Set the service tier on each request with `serviceTier:` or `withServiceTier()`.
- Do not use `extraBody` to set a field that the library sets. The constructor throws `InvalidArgumentException` for these fields: `model`, `messages`, `stream`, `n`, `tools`, `tool_choice`, `functions`, `function_call`.
- The library also throws `InvalidArgumentException` if `extraBody` and the request set the same field, for example `temperature`.
- The default provider ID is the class name, for example `OpenAi`. In 1.x, the ID was `OpenAi.<model>`. Use the `id:` argument to set a different ID.

## 2. Send a `ChatRequest`

In 1.x, `Completion` was the request and the response. In 2.0, a `ChatRequest` contains an immutable `Conversation` and the options. The response is a different object.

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

`reply()` keeps the options of the first request and the full history. It does not change the first response. Thus you can start many branches from one response.

Give the options to the `ChatRequest` constructor, or use the `with…()` methods. The constructor argument `top_p` has the new name `topP`. The other option names do not change.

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

**Behavior changes**

- 1.x always sent `maxTokens = 1000`. 2.0 sends no limit if you set none. To keep the 1.x limit, use `new Chat($provider, $model, maxTokens: 1000)`.
- 2.0 does not send `temperature` or `topP` if you do not set them. 2.0 sends an explicit `0`.
- If the model does not support a parameter, the library throws an exception. 1.x removed the parameter. Refer to [step 6](#6-describe-models-with-model).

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

`getResult()` returns the last provider turn. `getTurns()` returns all the turns of the call. A call has more than one turn if the model uses tools.

**Behavior changes**

- `Usage\Usage` has the new name `Usage\TokenUsage`. Its getters return `?int`. `null` means that the provider did not report the value. `null` does not mean zero.
- `FinishReason` has a new case, `RECITATION`. Add an arm for this case to each `match` that has no `default` arm.
- The reason `content_filter: RECITATION` gives `RECITATION`. In 1.x, it gave `CONTENT_FILTER`.
- A response without content is a failure. 1.x returned a response with empty content. 2.0 throws a `ProviderException`:
  - The kind is `INVALID_RESPONSE` if the token limit stops the turn before the model writes content.
  - The kind is `CONTENT_REFUSED` if the provider refuses to answer.

  Refer to [Errors and refusals](docs/errors.md).

## 4. Tools

The tool classes keep their names. Their namespace is `Tool`. `Chat` runs the tool loop.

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

**Do this**

1. Give one collection to `tools:` or to `withTools()`: a `ToolCollection`, an MCP collection or an OpenAPI collection.
2. Replace the public properties of `ToolCall` with `getId()`, `getName()` and `getArguments()`.
3. Replace `LlmTool` with `ChatTool`. Its `llm:` argument is now `chat:`, and `getLlm()` is now `getChat()`.
4. Change each `catch` block that catches the exception class of a tool callback. The chat throws a different exception.
5. Replace the list of `FilteredToolCollection` with the `include` and `exclude` arguments:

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

**Behavior changes**

- To merge collections, use `new ToolCollection(...$first, ...$second)`. This copy starts the discovery of an MCP collection or an OpenAPI collection immediately.
- The chat validates the arguments against the JSON Schema of the tool before it calls the callback.
- With the default policy `ToolErrorPolicy::STOP`, the chat catches a callback exception and throws a `RuntimeException`:
  - The message is `Tool "name" failed (execution_failed).`
  - `getPrevious()` returns the callback exception.
  - The exception implements `Chat\InterruptedChatInterface`. This interface gives the completed turns and the history.
- A callback that returns `42` sends `42` to the model. 1.x sent `[42]`. Refer to [callback return values](docs/tools.md#callback-return-values).
- An empty `include` list exposes **no** tool. In 1.x, an empty list exposed all the tools. To expose all the tools, do not give `include`.
- `exclude` always applies. 1.x ignored `exclude` if the list contained a name to include.
- A filter uses the exposed tool names. For example, an MCP collection exposes `files.delete` as `files_delete`. The constructor throws `InvalidArgumentException` for a name that starts with `!`, and for a name that cannot be an exposed name.

## 5. Retry, guards and failover

2.0 has decorators for two levels. A provider decorator applies to one turn. A chat decorator applies to a full call.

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

**Do this**

1. Replace the 1.x classes as this table shows:

| 1.x | 2.0 |
| --- | --- |
| `Retry(provider, time, retry, multiplier)` | `RetryProvider($provider, new RetryPolicy(maxAttempts, initialDelayMs, multiplier, maxDelayMs))` for one turn, `RetryChat($chat, $policy)` for a full call |
| `new Llm($a, $b)` | `new FailoverProvider($a, $b)` |
| `Guard(provider:, guard:)` | `Chat\Guard\GuardChat($chat, $guard)` |
| `FinishReasonGuard($provider, …)` | `Chat\Guard\FinishReasonGuardChat($chat, …)` |

2. Use `RetryProvider` for requests with tools. `RetryChat` throws an exception for these requests, because a full retry can run the tools again.
3. Read the exception of your guard from `getPrevious()`. `GuardException::getMessage()` always returns `Chat response rejected by guard.`

**Behavior changes**

- Retry and failover apply only to transient failures: a transport failure, a rate limit or a service that is not available. For these failures, `ProviderException::isTransient()` returns `true`.
- An invalid key or an invalid request causes an exception immediately. In 1.x, `Retry` retried each `RuntimeException`, and `Llm` went to the next provider after each `Throwable`.
- `maxAttempts` includes the first attempt, as `retry` did in 1.x.
- The default values are 3 attempts, a first delay of 500 ms, a multiplier of 2 and a maximum delay of 30 s. The 1.x default values were 2 attempts, 5 s and a multiplier of 1.
- `FailoverProvider` tries the routes in the order that you give. It does not filter the routes by capability, and it does not sort them.
- If the model of a route does not support a request, the library throws `InvalidArgumentException`. It does not try the next route.
- By default, `FinishReasonGuardChat` also rejects `RECITATION`.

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

**Do this**

1. Move `inputCost` and `outputCost` to a `Pricing` object. Give this object to the `pricing:` argument.
2. Set `cachedInput` in `Pricing`. To get the 1.x amount, use the same rate as `input`. Without `cachedInput`, the estimated amount is `null` if the provider reports cached tokens or does not report their count.
3. Rename `stripFields` to `unsupportedParameters`.

**Behavior changes**

- A `Model` without a `capabilities` list has unknown capabilities. Thus `new Model('gpt-4o')` restricts no request.
- If the `capabilities` list does not contain a capability that a request uses, the library throws an exception. It does not send the request.
- `Capability::IMAGE` has the new name `VISION`, for image input. `IMAGE_OUTPUT` is image generation.
- A parameter in `unsupportedParameters` causes an exception. 1.x removed the parameter. To get the 1.x behavior, give `parameterPolicy: ParameterPolicy::OMIT_UNSUPPORTED` and a logger to the provider. The provider then removes the parameter and writes a warning.
- The provider always removes a service tier that the model does not support, and writes a warning.
- 2.0 does not decrease the reasoning effort in steps. Mistral can only set reasoning to on or off. For Mistral, 2.0 sends `high` for each level but `NONE`. 1.x changed `MEDIUM` and `LOW` to `none`.
- On the Google compatibility endpoint, do not use a manual `thinking_budget` and a reasoning effort together. The library throws `InvalidArgumentException`.

## 7. Usage and cost

In 2.0, a provider does not keep a total. Each response contains its usage. A `UsageCollector` adds the usage of many calls.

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

**Behavior changes**

- `TokenUsage::sum($first, ...$others)` replaces `Usage::addUsage()` and `addTokens()`.
- A measurement that the provider does not report is `null`. An unknown price is `null`. `null` does not mean zero.
- `ChatUsage` counts responses. To count failed attempts and retries also, use `ObservedProvider` with a `UsageObserver`. Refer to [Usage and pricing](docs/usage-and-pricing.md).

## 8. Logger

`chat()` accepts only the request. Give the PSR-3 logger to the provider.

```php
// 1.x
$response = $llm->chat($completion, logger: $logger);
```

```php
// 2.0
$provider = new OpenAi($apiKey, $httpClient, logger: $logger);
```

To monitor provider attempts and tool executions in your code, implement `Observation\ExecutionObserverInterface`. Give your observer to `ObservedProvider` and to `ToolExecutor`.

## 9. MCP and OpenAPI

The two constructors do not change. The namespace of `OpenApi` is now `OpenApi`. Give these collections to `tools:` as you do for other collections.

```php
// 2.0
use ByCerfrance\LlmApiLib\Mcp\McpServer;
use ByCerfrance\LlmApiLib\Mcp\Transport\HttpStreamable;

$mcp = new McpServer(new HttpStreamable(uri: 'https://example.com/mcp', client: $httpClient));
$request = new ChatRequest(new Conversation(['Search the documents about PHP.']), tools: $mcp);
```

**Behavior changes**

- `HttpStreamable` now accepts an answer in SSE.
- An exposed tool name contains only letters, digits, `_` and `-`, and has a maximum of 64 characters. Providers refuse other names.
- A discovery failure or a transport failure is a `RuntimeException`. Discovery also throws this exception if two tools get the same exposed name, or if the definition of an OpenAPI operation is incorrect.
- For POST, PUT and PATCH operations, OpenAPI refuses an argument that the operation does not declare. This rule does not apply in two cases:
  - The body schema permits additional properties.
  - The body schema declares no property.
- An operation without a JSON request body sends no body.

## 10. Other behavior changes

- **Files.** `fromFile()` reads only local regular files. This rule applies to `TextContent`, `ImageUrlContent` and `DocumentUrlContent`. 1.x accepted each path or URL that PHP could open.
- **Placeholders.** `TextContent` replaces placeholders in one pass. If a value contains a placeholder, `TextContent` does not replace that placeholder.
- **Image size.** `ImageUrlContent::fromGdImage()` uses `maxSize` as a maximum. It does not make a small image larger.
- **Messages.** Create `UserMessage`, `SystemMessage`, `AssistantMessage`, `Tool\ToolResult` and the content objects directly. `MessageFactory` and `ContentFactory` do not exist in 2.0.
- **Roles.** `new Message(…, Role::ASSISTANT)` and `new Message(…, Role::TOOL)` throw an exception. Use `AssistantMessage` and `ToolResult`.
- **Assistant messages.** `AssistantMessage` throws an exception for a tool call that is not a `ToolCall`. It keeps its text when it has tool calls. 1.x removed the text.
- **Provider exceptions.** `ProviderException` does not keep the response body, because an error body can contain the data that you sent. Use `getKind()`, the status code, `getProviderReason()`, the request ID, the retry delay and the reported usage.
- **Exception constructor.** The second argument of the `ProviderException` constructor is the code. In 1.x, it was the body.
- **Google.** The compatibility endpoint does not accept `seed`.
- **Mistral.** 2.0 sends `seed` as `random_seed`, and sends a document URL as a string. 1.x sent `seed` and an object.

## If your code implements library interfaces

- **Providers.** Implement `Provider\ChatProviderInterface`. Its method `complete(ProviderChatRequestInterface): ChatResultInterface` runs one turn. For an OpenAI-compatible API, extend `Provider\OpenAiCompatible\AbstractOpenAiCompatible`. Use `ProviderException::fromResponse()` to create a failure. `Provider\JsonTransport` is internal.
- **Requests and conversations.** `ChatRequest` and `Conversation` are final. Implement `ChatRequestInterface` and `ConversationInterface`, or write a class that contains the final class.
- **Provider-specific data.** `Chat` changes each request into a `ChatRequest` before it calls the provider. Thus, use the `extraBody` of the provider to send provider-specific data.
- **Payload builders.** Each builder is in the namespace of its provider, for example `Provider\Mistral\MistralChatBuilder`. A builder receives a `Payload\ChatPayload` for the root of a request. It also receives a `BuildContext` that contains the provider and the model.
- **Tool collections.** The parameter of `ToolCollectionInterface::execute()` has the name `$call`.
- **Content classes.** `Content\FileContentTrait` is internal. `TextResponseFormat` is readonly. A class that extends it must be readonly.
- **Enums.** A minor version can add cases to each enum of the library, for example `FinishReason`, `FailureKind` or `ChatEventType`. Keep a `default` arm in each `match` on these enums.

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

### Replaced symbols

| 1.x | 2.0 |
| --- | --- |
| `LlmInterface` | `Chat\ChatInterface` for a full call, `Provider\ChatProviderInterface` for one turn |
| `Llm` | `Chat\Chat`. For more than one provider, `Provider\FailoverProvider` |
| `Completion\Completion`, `Completion\CompletionInterface` | `Chat\ChatRequest`, `Chat\ChatRequestInterface`, with `Chat\Conversation\Conversation` |
| `Completion\CompletionResponse`, `Completion\CompletionResponseInterface` | `Chat\ChatResponse`, `Chat\ChatResponseInterface` |
| `getLastMessage()->getContent()` | `getText()`, or `getResult()->getMessage()` |
| `Completion::withNewMessage()` | `ChatResponse::reply()`, or `Conversation::withNewMessage()` |
| `count($completion)`, `foreach ($completion as $message)` | The same operations on `ChatRequest::getConversation()` or `ChatResponse::toConversation()` |
| `CompletionResponseInterface::getFinishReason()` | `getResult()->getFinishReason()` |
| `Retry` | `Provider\RetryProvider`, `Chat\RetryChat`, with `Resilience\RetryPolicy` |
| `Guard\Guard`, `Guard\FinishReasonGuard` | `Chat\Guard\GuardChat`, `Chat\Guard\FinishReasonGuardChat` |
| `Completion\Tool\LlmTool` | `Tool\ChatTool` |
| `Model\ModelInfo` | `Model\Model`, with `Usage\Pricing\Pricing` |
| `ModelInfo` public properties (`$name`, `$capabilities`, `$maxContextTokens`, `$maxOutputTokens`, `$tunable`) | `Model::getName()`, `getCapabilities()`, `getMaxContextTokens()`, `getMaxOutputTokens()`, `isTunable()` |
| `ModelInfo::supports($a, $b): bool` | `Model::supports($capability): ?bool`. One capability for each call. `null` means unknown |
| `ModelInfo::computeCost()` | `Pricing::estimate()` |
| `Model\CapabilityRequirement` | `Model\CapabilityRequirementInterface` |
| `Usage\UsageInterface`, `Usage\Usage` | `Usage\TokenUsageInterface`, `Usage\TokenUsage` |
| `Completion\ResponseFormat\TextFormat` | `Chat\ResponseFormat\TextResponseFormat` |
| `Provider\AbstractProvider` | `Provider\OpenAiCompatible\AbstractOpenAiCompatible` |
| `Payload\Builder\MistralCompletionBuilder` | `Provider\Mistral\MistralChatBuilder` |
| `Model\Capability::IMAGE` | `Model\Capability::VISION` |

### Removed symbols

| 1.x | What to do |
| --- | --- |
| `Completion::withModel()`, `getModel()` | Give the model to `Chat` or to `ModelProvider` |
| Provider `serviceTier`, `capabilities`, `labels` arguments | Set the service tier on each request. Give the capabilities to `Model`. Remove the labels |
| `Model\QualityTier`, `Model\CostTier`, `Model\SelectionStrategy`, scores | Select the model in your application |
| `Completion::withSelectionStrategy()`, `withLabels()`, `Llm::filter()`, `filterByLabels()`, `filterByCapabilities()`, `sortByStrategy()`, `getProviders()`, `LlmInterface::getScoring()`, `getLabels()`, `getCapabilities()`, `supports()` | No replacement. Give the routes in the order that you want. Use `Model` to find the supported capabilities |
| Provider `getExtraBody()` | No replacement |
| `Llm::getUsage()`, `getCost()`, `getMaxContextTokens()`, `getMaxOutputTokens()` | Use `UsageCollector` and `Pricing`. Use `Model::getMaxContextTokens()` and `getMaxOutputTokens()` |
| `chat($completion, $logger)` | Give `logger:` to the provider |
| `Completion\Message\MessageFactory`, `Completion\Content\ContentFactory` | Create the messages and the content objects directly |
| `Completion\ReasoningEffort::fallback()`, `Completion\ServiceTier::fallback()` | No replacement. The library does not decrease these values |
| `Model\Capability::defaults()`, `multipleFromString()`, `CODE`, `OCR`, `MULTIMODAL`, `VIDEO` | No replacement, but `array_map(Capability::from(...), $names)` replaces `multipleFromString()` |
| `Completion\Message\Choice`, `Completion\Message\Choices` | No replacement. A turn returns one message |
| `Provider\ProviderException::getBody()` | Use `getKind()`, `getProviderReason()`, the status code and the request ID |
| `Payload\Builder\TuningStripBuilder`, `ModelInfo::$stripFields`, `getStrippedFields()` | Use `Model(unsupportedParameters:)` and `ParameterPolicy::OMIT_UNSUPPORTED` |
| `LlmDecoratorTrait`, `getProvider()` on `Retry` and `Guard` | Implement `ChatInterface` or `ChatProviderInterface`, and call the object that you decorate |
| `Usage\Usage::addUsage()`, `addTokens()` | Use `TokenUsage::sum()` |
| `Usage\Usage::jsonSerialize()` | No replacement. Use the getters |

## New in 2.0

These features are not necessary for the migration:

- [Streaming](docs/streaming.md)
- [Image generation](docs/images.md)
- [Prompt and response normalization](docs/normalization.md)
- [Typed provider failures](docs/errors.md)
