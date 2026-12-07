# MCP tools

[Back to documentation](README.md)

## Goal

Let a chat use tools exposed by a remote MCP server. The MCP client is a tool collection: Chat handles it like a collection of PHP tools.

## Connect a server

Use the [shared bootstrap](getting-started.md#shared-setup), enable ext-curl and set `MCP_URL` to the server's Streamable HTTP endpoint. Set `MCP_PROMPT` to a task supported by that server. Set `MCP_TOKEN` if the server requires bearer authentication.

```php
<?php

declare(strict_types=1);

use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Mcp\McpServer;
use ByCerfrance\LlmApiLib\Mcp\Transport\HttpStreamable;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;

require __DIR__ . '/bootstrap.php';

$url = getenv('MCP_URL') ?: throw new RuntimeException('Set MCP_URL.');
$prompt = getenv('MCP_PROMPT') ?: throw new RuntimeException('Set MCP_PROMPT.');
$token = getenv('MCP_TOKEN');
$transport = new HttpStreamable(
    uri: $url,
    client: $client,
    headers: $token ? ['Authorization' => 'Bearer ' . $token] : [],
    streamingTransport: new CurlStreamingTransport(),
    notificationHandler: static function (array $notification): void {
        echo 'MCP notification: ' . $notification['method'] . PHP_EOL;
    },
);
$server = new McpServer($transport, protocolVersion: '2025-06-18');

try {
    $server->initialize();
    echo 'Available tools: ' . count($server) . PHP_EOL;
    $request = new ChatRequest(new Conversation([$prompt]), tools: $server);
    $response = $chat->chat($request);
    echo $response->getText() . PHP_EOL;
} finally {
    $server->shutdown();
}
```

Initialization negotiates the protocol and discovers tools. It also happens lazily on first tool access; the explicit call above makes the lifecycle easier to see. The model decides which tools to request unless you configure tool choice.

Providers only accept tool names made of letters, digits, `_` and `-`, so each tool is exposed with any other character replaced by `_` and its name truncated to 64 characters (`files.read` becomes `files_read`), while the server is still called with the original name; discovery fails if two tools end up with the same exposed name.

Discovery also fails with a `RuntimeException` when the server answers with a malformed definition: a tool without a string name, a description that is not a string or an input schema that is not an object (`MCP server returned an invalid tool definition.`), or capabilities or server information that are not objects (`MCP server returned an invalid initialize result.`). A missing description, schema, capabilities or server information is accepted.

Expected output depends on your server: a tool count, possibly notifications, and a final answer. For a deterministic example, `php examples/mcp-sse.php` prints **Double: 42** using offline fixtures ([script](../examples/mcp-sse.php)).

## JSON and SSE

HttpStreamable accepts either application/json or text/event-stream as the answer to a request, with or without a streaming transport. SSE events carry complete JSON-RPC messages. Notifications are delivered to the callback; the response with the matching request ID completes the call. These messages are not concatenated into one result.

By default, without `streamingTransport`, requests go through the PSR-18 client and an SSE answer is read in one piece, once the client has received it entirely. Its notifications then reach the callback in order, just before the call returns, and the client's own timeout applies to the whole buffered answer. Pass a streaming transport, as above, to receive notifications as they arrive.

The progressive path supports negotiated versions 2025-03-26 and 2025-06-18. It includes the negotiated protocol version and any session ID on subsequent requests. Notifications and shutdown use the supplied PSR-18 client. Without a streaming transport, the session ID is sent as well, but the protocol version is neither checked nor sent in a header.

`CurlStreamingTransport` is the transport used for chat streaming. Its timeouts apply to each MCP request, and it does not reuse the proxy or TLS configuration of the PSR-18 client: see [Configure the streaming transport](streaming.md#configure-the-streaming-transport).

## Filter the exposed tools

Use this configuration variant before creating the ChatRequest:

```php
use ByCerfrance\LlmApiLib\Tool\FilteredToolCollection;

$tools = new FilteredToolCollection($server, include: ['get_weather', 'list_fields']);
$request = new ChatRequest(new Conversation([$prompt]), tools: $tools);
```

Filters use the exposed names, not the names listed by the server: a tool the server calls `files.delete` is filtered as `files_delete`. List the exposed names of your server to pick them:

```php
foreach ($server as $tool) {
    echo $tool->getName() . PHP_EOL;
}
```

A name that no tool can be exposed under, such as `files.delete`, is rejected with an `InvalidArgumentException` when the filter is built, instead of silently filtering nothing. A well-formed name that no tool has is accepted and matches nothing.

Filtering changes the collection exposed to the model, not the server itself. If the model still calls a filtered-out tool, the call is handled as an unknown tool, according to the [tool error policy](tools.md#errors).

| Argument | Effect |
| --- | --- |
| `include: ['a', 'b']` | Only `a` and `b` are exposed |
| `include: []` | No tool is exposed |
| `exclude: ['c']` | Every tool except `c` |
| both | The included tools, minus the excluded ones |

An empty `include` list exposes nothing, so an allow-list read from configuration that turns out empty does not open every tool. Leave `include` out, or pass `null`, to apply no allow-list.

## Sessions and interruptions

The response stream closes after the correlated result/error or any failure. An expired progressive session is cleared. Explicitly shut down and reinitialize before starting fresh work. Interrupted tool requests are not automatically replayed: a remote effect may already have happened.

Background GET streams, Last-Event-ID reconnection, legacy HTTP+SSE endpoint discovery and server-initiated requests are not supported. SSE framing is shared with chat, but MCP message handling is separate.

Related: [Tools](tools.md), [Streaming](streaming.md), [OpenAPI](openapi.md).
