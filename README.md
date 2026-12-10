# LLM API Library

[![Latest Version](https://img.shields.io/packagist/v/bycerfrance/llm-api-lib.svg?style=flat-square)](https://github.com/ByCerfrance/LlmApiLib/releases)
![PHP Version](https://img.shields.io/packagist/dependency-v/bycerfrance/llm-api-lib/php?style=flat-square)
[![Software license](https://img.shields.io/github/license/ByCerfrance/LlmApiLib.svg?style=flat-square)](LICENSE)
[![Build Status](https://img.shields.io/github/actions/workflow/status/ByCerfrance/LlmApiLib/tests.yml?branch=2.x&style=flat-square&label=tests)](https://github.com/ByCerfrance/LlmApiLib/actions/workflows/tests.yml?query=branch%3A2.x)
[![Total Downloads](https://img.shields.io/packagist/dt/bycerfrance/llm-api-lib.svg?style=flat-square)](https://packagist.org/packages/bycerfrance/llm-api-lib)

A PHP 8.3+ library to talk to language models from OpenAI, Mistral, Google, OVH and any OpenAI-compatible endpoint, through one API: conversations, tool calling, streaming, image generation, retries and failover, usage and cost tracking, MCP and OpenAPI tools.

It is framework-agnostic: you supply a PSR-18 HTTP client and, optionally, a PSR-3 logger.

Coming from 1.x? Read the [migration guide](MIGRATION-2.x.md).

## Installation

```shell
composer require bycerfrance/llm-api-lib:^2.0
```

- PHP 8.3 or newer, and a PSR-18 HTTP client.
- `ext-curl` for streaming.
- Optional: `ext-fileinfo` to create content from files, `ext-gd` or `ext-imagick` to resize images, `devizzent/cebe-php-openapi` to use OpenAPI specifications as tools.

## Quick start

A **provider** speaks one API. A **model** names the model and, if you wish, describes it. A **chat** binds the two and runs conversations.

```php
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAi;

$chat = new Chat(new OpenAi($apiKey, $httpClient), new Model('gpt-4o'));

$response = $chat->chat('Explain crop rotation in one sentence.');
echo $response->getText();

$next = $chat->chat($response->reply('Give an example.'));
echo $next->getText();
```

`$httpClient` is any PSR-18 client. [Getting started](docs/getting-started.md) shows a complete setup.

## What you can do

### Give the model tools

```php
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Tool\Tool;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;

$double = new Tool(
    name: 'double',
    description: 'Double an integer.',
    parameters: [
        'type' => 'object',
        'properties' => ['value' => ['type' => 'integer']],
        'required' => ['value'],
    ],
    callback: static fn (array $arguments): int => $arguments['value'] * 2,
);

$response = $chat->chat(new ChatRequest(
    new Conversation(['Use the tool to double 21.']),
    tools: new ToolCollection($double),
));
echo $response->getText();
```

The chat validates the arguments, runs the callback and sends the result back until the model answers. Remote tools from an [MCP server](docs/mcp.md) or an [OpenAPI specification](docs/openapi.md) are used the same way. See [Tools](docs/tools.md).

### Display the answer as it arrives

```php
use ByCerfrance\LlmApiLib\Chat\Streaming\ChatEventType;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamingChat;

$chat = new StreamingChat(new OpenAi($apiKey, $httpClient), new Model('gpt-4o'));
$stream = $chat->stream('Explain crop rotation in three sentences.');

try {
    foreach ($stream as $event) {
        if ($event->type === ChatEventType::TEXT_DELTA) {
            echo $event->text;
        }
    }
} finally {
    $stream->close();
}
```

The last event carries the complete response, with its usage. See [Streaming](docs/streaming.md).

### Survive a provider outage

```php
use ByCerfrance\LlmApiLib\Provider\FailoverProvider;
use ByCerfrance\LlmApiLib\Provider\Mistral\Mistral;
use ByCerfrance\LlmApiLib\Provider\ModelProvider;
use ByCerfrance\LlmApiLib\Provider\RetryProvider;

$routes = new FailoverProvider(
    new RetryProvider(new OpenAi($openAiKey, $httpClient)),
    new ModelProvider(new Mistral($mistralKey, $httpClient), new Model('mistral-large-latest')),
);
$chat = new Chat($routes, new Model('gpt-4o'));
```

Rate limits, overloads and network failures are retried, then the next route is tried. An invalid key or request fails at once. See [Retries and failover](docs/retries-and-failover.md) and [Errors and refusals](docs/errors.md).

### Track usage and cost

```php
use ByCerfrance\LlmApiLib\Usage\Pricing\Pricing;

$model = new Model('gpt-4o', pricing: new Pricing('USD', input: 2.50, output: 10.00, cachedInput: 1.25));
$response = (new Chat(new OpenAi($apiKey, $httpClient), $model))->chat('Hello');

$usage = $response->getUsage();
echo $usage->getTotalTokens() . ' tokens';

$cost = $model->getPricing()->estimate($usage);
echo $cost->amount . ' ' . $cost->currency;
```

A count the provider did not report is `null`, never zero, and so is a cost that depends on it. A `UsageCollector` adds up several calls; with `ObservedProvider` and `UsageObserver` it also counts failed attempts. See [Usage and pricing](docs/usage-and-pricing.md).

### Generate images

```php
use ByCerfrance\LlmApiLib\Image\ImageGenerator;
use ByCerfrance\LlmApiLib\Image\ImageRequest;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAiImages;

$generator = new ImageGenerator(new OpenAiImages($apiKey, $httpClient), new Model('gpt-image-1'));
$response = $generator->generate(new ImageRequest('A red barn in a green field.', aspectRatio: '1:1'));

file_put_contents('barn.png', $response->getImages()[0]->getBytes());
```

Reference images, editing and Gemini conversational editing are covered in [Images](docs/images.md).

## Providers

| Provider | Class | Chat and tools | Streaming | Images |
| --- | --- | --- | --- | --- |
| OpenAI | `OpenAi` | Yes | Yes | With `OpenAiImages`: generation and editing |
| Mistral | `Mistral` | Yes | Yes | No |
| OVH AI Endpoints | `Ovh` | Yes | Yes | No |
| Google, OpenAI-compatible endpoint | `Google` | Yes | Yes | No |
| Google, native Gemini API | `GoogleNative` | Yes | No | Generation, editing, conversational editing |
| Any OpenAI-compatible endpoint | `Generic` | Yes | Yes; in one piece if the endpoint does not stream | No |

What a call accepts also depends on the model: vision, documents, structured output and reasoning are not available everywhere. See [Providers](docs/providers.md) and [Models and options](docs/models-and-options.md).

Not supported: several answers for one request, generated audio, image streaming.

## Documentation

| Guide | What you will learn |
| --- | --- |
| [Getting started](docs/getting-started.md) | Install a client, configure credentials and get your first answer |
| [Conversations](docs/conversations.md) | Add system instructions, continue a chat and create branches |
| [Models and options](docs/models-and-options.md) | Declare capabilities, set options and request structured output |
| [Tools](docs/tools.md) | Give a model a PHP function and understand the execution loop |
| [Providers](docs/providers.md) | Choose an endpoint and separate providers from models |
| [Retries and failover](docs/retries-and-failover.md) | Recover from transient failures and validate answers |
| [Errors and refusals](docs/errors.md) | Find out why a call failed or was refused |
| [Usage and pricing](docs/usage-and-pricing.md) | Track consumption and estimate costs |
| [Streaming](docs/streaming.md) | Display text as it arrives |
| [Images](docs/images.md) | Generate and edit images |
| [Normalization](docs/normalization.md) | Clean prompts and answers, minify JSON, resize images |
| [MCP](docs/mcp.md) and [OpenAPI](docs/openapi.md) | Use remote tools |
| [Architecture](docs/architecture.md) | Find a class from its responsibility |

The [changelog](CHANGELOG.md) lists what each version changes.

## Examples

The scripts in [examples/](examples/README.md) run without credentials or network access:

```shell
composer install
php examples/chat.php
php examples/tools.php
php examples/streaming.php
```

`examples/README.md` describes the thirteen scripts and their optional `--live` mode.

## Versioning

The library follows [Semantic Versioning](https://semver.org/spec/v2.0.0.html). Classes and members marked `@internal` are not part of the public API.

A minor version can add cases to any enum of the library, for example a new failure kind or a new stream event type. Keep a `default` arm when you `match` on one of these enums.

## Contributing

```shell
composer run test      # PHPUnit
composer run analyse   # PHPStan
composer run format    # PHP CS Fixer
```

See [CONTRIBUTING.md](CONTRIBUTING.md).

## License

Released under the [MIT license](LICENSE).
