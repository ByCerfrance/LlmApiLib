# Models and options

[Back to documentation](README.md)

## Goal

Set generation options intentionally and describe the capabilities your application knows about. Use the [shared bootstrap](getting-started.md#shared-setup).

## Set options for one request

```php
<?php

declare(strict_types=1);

use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;

require __DIR__ . '/bootstrap.php';

$request = new ChatRequest(
    conversation: new Conversation(['Explain crop rotation briefly.']),
    maxTokens: 300,
);
$response = $chat->chat($request);
echo $response->getText() . PHP_EOL;
```

`maxTokens` limits generated output; it does not truncate your input history. Use a limit supported by your model.

For a model that supports sampling, a variant is:

```php
$request = $request->withTemperature(0)->withTopP(1);
```

These setters return new objects. Assign the result.

## Defaults and null

`new Chat($provider, $model, maxTokens: 300)` provides an executor default. A non-null request value overrides it. A null request value inherits the executor default, or is omitted if there is no default. Setting a request value back to null does not suppress a non-null executor default.

Unspecified temperature/top-p let the API choose defaults. Explicit `0` is retained. Low temperature is not a guarantee of identical answers.

On a provider and model that support reasoning effort, set a default on `Chat` or `StreamingChat` and override it for one request:

```php
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;

$chat = new Chat($provider, $model, reasoningEffort: ReasoningEffort::HIGH);
$chat->chat($request); // Inherits HIGH from the chat.
$chat->chat($request->withReasoningEffort(ReasoningEffort::NONE));
```

The levels are `NONE`, `MINIMAL`, `LOW`, `MEDIUM`, `HIGH` and `XHIGH`. Which ones are accepted depends on the provider and the model. For example, `MINIMAL` is an OpenAI level that the Gemini compatibility endpoint rejects.

Mistral only switches reasoning on or off. `NONE` is sent as `none`, and every other level is sent as `high`, so `LOW` or `MINIMAL` cost more reasoning there than the name suggests. When the level changes, the provider's logger receives a warning with the requested and the sent level. The level is replaced before the model constraints are checked: a Mistral model declared with `parameterValues: ['reasoning_effort' => ['high', 'none']]` accepts every level, under both parameter policies. The other OpenAI-compatible providers send the level unchanged: the library does not replace it with another one, and the endpoint may refuse it. `GoogleNative` does not map the effort: a request that sets one fails with an `InvalidArgumentException`, and thinking is configured through its `generationConfig`.

`ReasoningEffort::NONE` explicitly requests no reasoning and must be supported by the provider and model. A `null` request value inherits the chat default; if neither sets an effort, the library omits `reasoning_effort`.

With `FailoverProvider`, choose a default supported by every route. An inherited effort is validated like an explicit one: if a fallback rejects it, the call fails when that fallback is tried, during the outage of the first route. A Mistral route accepts every level, as described above, including with a model restricted to `high` and `none`. On every route, a model whose capability list excludes `Capability::REASONING` rejects any effort, `NONE` included. For example, leave the default unset when a route uses `GoogleNative`, which exposes its own native thinking options.

## Declare known model metadata

This configuration-only variant describes an example model. Replace the facts with those of your actual model:

```php
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Model\Model;

$model = new Model(
    name: $modelName,
    capabilities: [Capability::TEXT, Capability::TOOLS, Capability::JSON_SCHEMA],
    maxOutputTokens: 4096,
    tunable: false,
);
```

An explicit capability list is exhaustive. In this example, VISION is unsupported. `capabilities: null` means support is unknown, while `[]` means none are supported. Metadata is supplied by your application; the library does not discover model facts from its name.

`tunable: false` rejects explicit sampling settings (`temperature`, `top_p`, `top_k`, `seed`, `n`, `logprobs`, `top_logprobs`, `presence_penalty`, `frequency_penalty`); a chat request applies the same rule to any `ModelInterface` whose `isTunable()` returns `false`. `maxContextTokens` is descriptive metadata: the library does not count input tokens automatically. `unsupportedParameters` and `parameterValues` allow additional model-specific constraints.

Known incompatibilities fail by default. `ParameterPolicy::OMIT_UNSUPPORTED` is available on compatible providers, but requires a logger so omissions are observable. Missing content capabilities and excessive output limits remain errors.

`service_tier` is an exception: it changes cost, latency and availability, never the answer, so an unsupported tier is omitted under every policy (logged as a warning when a logger is configured) instead of failing the request or a failover chain. Check the tier that actually processed a turn with `$response->getResult()->getServiceTier()`: it is `null` when the provider does not report it.

## Request structured JSON

Add this variant to the first example for a model supporting JSON Schema:

```php
use ByCerfrance\LlmApiLib\Chat\ResponseFormat\JsonSchemaFormat;

$format = new JsonSchemaFormat(
    name: 'summary',
    schema: [
        'type' => 'object',
        'properties' => ['summary' => ['type' => 'string']],
        'required' => ['summary'],
        'additionalProperties' => false,
    ],
);
$response = $chat->chat($request->withResponseFormat($format));
$data = json_decode((string) $response->getText(), true, flags: JSON_THROW_ON_ERROR);
echo $data['summary'] . PHP_EOL;
```

The format is sent to the provider. It is not a guarantee of local response-schema validation; validate returned business data as needed.

Offline multimodal/JSON example: [examples/multimodal.php](../examples/multimodal.php). Image input requires VISION; generated images require IMAGE_OUTPUT. See [Images](images.md) and [Providers](providers.md).
