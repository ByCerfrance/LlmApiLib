# Streaming

[Back to documentation](README.md)

## Goal

Print text as it arrives, then access the full response. Use the [shared bootstrap](getting-started.md#shared-setup) and enable PHP's `curl` extension.

## Stream an answer

```php
<?php

declare(strict_types=1);

use ByCerfrance\LlmApiLib\Chat\Streaming\ChatEventType;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamingChat;
use ByCerfrance\LlmApiLib\Provider\OpenAi\StreamingOpenAi;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;

require __DIR__ . '/bootstrap.php';

$provider = new StreamingOpenAi($apiKey, $client, new CurlStreamingTransport());
$chat = new StreamingChat($provider, $model);
$stream = $chat->stream('Explain crop rotation in three short sentences.');

try {
    foreach ($stream as $event) {
        if ($event->type === ChatEventType::TEXT_DELTA) {
            echo $event->text;
        }
        if ($event->response !== null) {
            echo PHP_EOL;
            echo 'History messages: ' . count($event->response->toConversation()) . PHP_EOL;
        }
    }
} finally {
    $stream->close();
}
```

Text appears in fragments. The final `ChatEventType::COMPLETED` event carries the assembled ChatResponse. Without tools, its history contains the question and the answer: two messages.

Every OpenAI-compatible provider has a streaming class with the same constructor shape, the streaming transport coming after the HTTP client. `StreamingGeneric` takes the endpoint `uri` first, before the API key:

| Provider | Streaming class |
| --- | --- |
| OpenAI | `Provider\OpenAi\StreamingOpenAi` |
| Mistral | `Provider\Mistral\StreamingMistral` |
| OVH | `Provider\Ovh\StreamingOvh` |
| Google (compatibility endpoint) | `Provider\Google\StreamingGoogle` |
| Custom endpoint | `Provider\OpenAiCompatible\StreamingGeneric`, when the endpoint streams chat completions as server-sent events |

`GoogleNative` does not stream. With Mistral reasoning, only the answer is emitted as `ChatEventType::TEXT_DELTA`: nothing is displayed while the model reasons.

The ordinary PSR-18 client remains available for synchronous calls. Streaming uses a separate cURL-multi transport because PSR-18 does not guarantee progressive delivery. Terminal, web server or reverse-proxy output buffering may separately affect what a human sees.

## Configure the streaming transport

`CurlStreamingTransport` takes three timeouts in milliseconds:

```php
$transport = new CurlStreamingTransport(idleTimeoutMs: 300000, connectTimeoutMs: 10000, totalTimeoutMs: null);
```

| Argument | Default | Meaning |
| --- | --- | --- |
| `idleTimeoutMs` | `120000` | Longest silence accepted while waiting for data, before the response and between two fragments |
| `connectTimeoutMs` | `10000` | Limit for establishing the connection |
| `totalTimeoutMs` | `null` | Limit for the whole transfer, from the request to the last byte; no limit by default |

A stream can last as long as data keeps arriving. A model that reasons without emitting anything for longer than `idleTimeoutMs` is cut: raise it for such models. When a timeout is reached, the provider throws a `ProviderException` of kind `TRANSPORT`.

The transport opens its own cURL handle. It does not reuse the configuration of the PSR-18 client: a proxy or TLS options set on that client do not apply to streamed calls.

## Understand the events

`$event->type` is a `Chat\Streaming\ChatEventType` case. Compare it with the enum; `$event->type->value` gives the string, for logs or a wire format.

| `ChatEventType` | Value | Meaning |
| --- | --- | --- |
| `TEXT_DELTA` | `text.delta` | Append this text fragment to the display |
| `TOOL_DELTA` | `tool.delta` | Informational fragment of tool arguments, not an executable call |
| `TOOL_STARTED` | `tool.started` | A complete tool invocation is about to execute |
| `TOOL_COMPLETED` | `tool.completed` | The tool result is available |
| `COMPLETED` | `completed` | The final response, conversation and usage are available |

Supply a ChatRequest with tools as in the [tools guide](tools.md). Arguments are fully assembled and validated before execution; the next provider turn then continues streaming.

## Normalize inputs and the assembled answer

`StreamingChat` accepts the same `promptNormalizer` and `responseNormalizer` options as `Chat`.
Input normalization runs before each provider turn, including turns after tool execution.
Output normalization runs only on the final assembled response, not on `TEXT_DELTA` fragments
or `TOOL_COMPLETED` payloads. For example, deltas may form ` { "ok": true } ` while
`$event->response->getText()` in the `COMPLETED` event returns `{"ok":true}`.

This variant reuses `$provider` and `$model` from the main example:

```php
use ByCerfrance\LlmApiLib\Normalization\PromptNormalizer;
use ByCerfrance\LlmApiLib\Normalization\PromptTarget;
use ByCerfrance\LlmApiLib\Normalization\ResponseNormalizer;
use ByCerfrance\LlmApiLib\Normalization\TextNormalizer;

$textNormalizer = new TextNormalizer(minifyJson: true);
$chat = new StreamingChat(
    $provider,
    $model,
    promptNormalizer: new PromptNormalizer(
        targets: [PromptTarget::USER, PromptTarget::TOOL_RESULT],
        textNormalizer: $textNormalizer,
    ),
    responseNormalizer: new ResponseNormalizer($textNormalizer),
);
```

An application displaying deltas can replace that display with the normalized final text on
completion. Original history and provider turns remain available as described in
[Normalization](normalization.md). Cancellation does not trigger output normalization.
If a normalizer throws, the exception propagates and the stream is closed.

## SSE is framing, not JSON concatenation

The network may deliver half an event or several events in one chunk. The SSE decoder reconstructs event boundaries first. Each event's JSON is then interpreted. Text and argument **fields** may be concatenated; the JSON documents themselves are not concatenated.

The OpenAI stream must include a finish reason and `[DONE]`. Final usage may arrive in a separate usage-only chunk. Missing usage stays unknown.

## Stop early and handle failures

Keep the `finally` block even if you add `break` to the loop. `close()` immediately releases the active HTTP response and prevents subsequent tools/turns. It does not undo tool effects already completed. A cancelled stream has no fabricated final answer and cannot be consumed again.

RetryStreamingProvider retries transient failures only before the first event of the current provider turn. StreamingGuardChat checks the final response, but cannot retract text already shown. StreamingChatUsage records completed responses; place it inside a streaming guard to count rejected responses too.

Ordinary synchronous decorators do not advertise streaming. There is no streaming failover, native Gemini streaming or image streaming in these contracts.

Offline: `php examples/streaming.php` ([script](../examples/streaming.php)); add `--live` with OpenAI environment variables for a real request.

Related: [Retries and failover](retries-and-failover.md), [MCP](mcp.md).
