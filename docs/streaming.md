# Streaming

[Back to documentation](README.md)

## Goal

Print text as it arrives, then access the full response. Use the [shared bootstrap](getting-started.md#shared-setup) and enable PHP's `curl` extension: progressive delivery needs it.

## Stream an answer

```php
<?php

declare(strict_types=1);

use ByCerfrance\LlmApiLib\Chat\Streaming\ChatEventType;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamingChat;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAi;

require __DIR__ . '/bootstrap.php';

$chat = new StreamingChat(new OpenAi($apiKey, $client), $model);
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

`OpenAi`, `Mistral`, `Ovh`, `Google` (the compatibility endpoint) and `Generic` stream: the class that completes a chat is also the one given to `StreamingChat`. `GoogleNative` does not stream, and `StreamingChat` refuses it: its constructor requires a `StreamingChatProviderInterface`.

With Mistral reasoning, only the answer is emitted as `ChatEventType::TEXT_DELTA`: nothing is displayed while the model reasons.

The PSR-18 client keeps serving synchronous calls. Streaming uses a separate cURL-multi transport because PSR-18 does not guarantee progressive delivery. Terminal, web server or reverse-proxy output buffering may separately affect what a human sees.

## Configure the streaming transport

A provider streams with `CurlStreamingTransport` and its default timeouts. To change them, or to use another `StreamingTransportInterface`, pass the optional `streamingTransport:` argument, the last one of the constructor. `CurlStreamingTransport` takes three timeouts in milliseconds:

```php
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;

$transport = new CurlStreamingTransport(idleTimeoutMs: 300000, connectTimeoutMs: 10000, totalTimeoutMs: null);
$provider = new OpenAi($apiKey, $client, streamingTransport: $transport);
```

| Argument | Default | Meaning |
| --- | --- | --- |
| `idleTimeoutMs` | `120000` | Longest silence accepted while waiting for data, before the response and between two fragments |
| `connectTimeoutMs` | `10000` | Limit for establishing the connection |
| `totalTimeoutMs` | `null` | Limit for the whole transfer, from the request to the last byte; no limit by default |

A stream can last as long as data keeps arriving. A model that reasons without emitting anything for longer than `idleTimeoutMs` is cut: raise it for such models. When a timeout is reached, the provider throws a `ProviderException` of kind `TRANSPORT`.

Passing a `CurlStreamingTransport` on a host without the `curl` extension is a configuration error: `stream()` throws a `LogicException`, which no retry or failover handles.

The transport opens its own cURL handle. It does not reuse the configuration of the PSR-18 client: a proxy or TLS options set on that client do not apply to streamed calls.

## When the answer arrives in one piece

`stream()` still answers when progressive delivery is not available. Without the `curl` extension and without a `streamingTransport:` argument, the provider sends an ordinary synchronous request through the PSR-18 client. When the endpoint ignores the stream option and answers with a JSON body, the provider reads that body as a synchronous answer.

In both cases the whole text arrives in a single `TEXT_DELTA` event, followed by `COMPLETED`. A provider built with a logger reports it with an `info` message.

## Understand the events

`$event->type` is a `Chat\Streaming\ChatEventType` case. Compare it with the enum; `$event->type->value` gives the string, for logs or a wire format. A minor version may add event types: ignore the ones your code does not know, and keep a `default` arm in a `match`.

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

This variant reuses `$apiKey`, `$client` and `$model` from the main example:

```php
use ByCerfrance\LlmApiLib\Normalization\PromptNormalizer;
use ByCerfrance\LlmApiLib\Normalization\PromptTarget;
use ByCerfrance\LlmApiLib\Normalization\ResponseNormalizer;
use ByCerfrance\LlmApiLib\Normalization\TextNormalizer;

$textNormalizer = new TextNormalizer(minifyJson: true);
$chat = new StreamingChat(
    new OpenAi($apiKey, $client),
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

A provider may report a failure as an event of the stream, after a successful HTTP status: it becomes a `ProviderException` whose kind follows the error code (see [Errors and refusals](errors.md#failure-kinds)).

RetryStreamingProvider retries transient failures only before the first event of the current provider turn. StreamingGuardChat checks the final response, but cannot retract text already shown. StreamingChatUsage records completed responses, including a response rejected by a streaming guard, whichever of the two wraps the other.

Ordinary synchronous decorators do not advertise streaming. There is no streaming failover, native Gemini streaming or image streaming in these contracts.

Offline: `php examples/streaming.php` ([script](../examples/streaming.php)); add `--live` with OpenAI environment variables for a real request.

Related: [Retries and failover](retries-and-failover.md), [MCP](mcp.md).
