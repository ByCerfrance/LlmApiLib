# Errors and refusals

[Back to documentation](README.md)

## Goal

Find out why a chat or an image generation failed, and react without parsing error messages. Use the [shared bootstrap](getting-started.md#shared-setup).

## Two families of errors

| Exception | When | What to do |
| --- | --- | --- |
| `InvalidArgumentException` | Invalid local input, detected before any request: unsupported option, model constraint, malformed aspect ratio… | Fix the code or the configuration |
| `ProviderException` | The provider call failed, or its answer cannot be used | Read `getKind()`, then the details below |

`ProviderException` exposes typed metadata:

| Method | Content |
| --- | --- |
| `getKind()` | `FailureKind`: the category of the failure |
| `getFinishReason()` | `FinishReason` when the provider stopped the generation: `LENGTH`, `CONTENT_FILTER`, `RECITATION`… |
| `getProviderReason()` | Native code of the provider, for logs and diagnostics: `moderation_blocked`, `IMAGE_SAFETY`, `MAX_TOKENS`… |
| `getProviderParameter()` | Request field the provider rejected, when it names one: `temperature`, `messages[2].content`… |
| `getCode()` | HTTP status, when there is one |
| `getReportedUsage()` | Tokens the provider reports as consumed, when it reports them |
| `getRetryAfterMs()` | Delay in milliseconds asked by the `Retry-After` header (seconds or HTTP date), or null when there is none |
| `getRequestId()`, `getProviderId()` | Identify the call for support requests |
| `isTransient()` | Whether retrying the same call may succeed |

Provider error bodies are never kept, because they may repeat the submitted content: only short codes and field names are. The exception message includes them, for example `Provider "OpenAi" returned HTTP 400 (invalid_type on "temperature").`

Other failures are plain `RuntimeException`s:

| Case | Details |
| --- | --- |
| A tool fails under the default `ToolErrorPolicy::STOP` | Message `Tool "name" failed (execution_failed).`; the reason is `unknown_tool`, `invalid_arguments` or `execution_failed`, and the original exception is in `getPrevious()` |
| The model still requests tools after `maxToolIterations` rounds | Message `Maximum tool iterations (10) exceeded.`, with the configured limit |
| The model requests tools although the request has no tools or sets `ToolChoice::NONE` | Message `The provider requested tools when tool execution was not enabled.` |
| A guard rejects a response | `GuardException`: the response is in `getResponse()`, the guard's own exception in `getPrevious()` |
| An MCP or OpenAPI call fails | HTTP error, JSON-RPC error or error reported by the tool. During a chat, it follows the tool error policy like any tool failure; discovery and direct calls throw it as is |

`ProviderException` and `GuardException` extend `RuntimeException`: catch them before a generic `RuntimeException`.

## Failure kinds

| `FailureKind` | Meaning | Transient |
| --- | --- | --- |
| `TRANSPORT` | Network failure or interrupted stream | Yes |
| `RATE_LIMIT` | HTTP 429 | Yes |
| `UNAVAILABLE` | HTTP 408 or a 5xx server error, including gateway errors such as 520 and 529, except the statuses listed under `UNKNOWN` | Yes |
| `AUTHENTICATION` | HTTP 401 or 403, or the Gemini code `API_KEY_INVALID`, which comes with HTTP 400 | No |
| `INVALID_REQUEST` | Other 4xx: the provider rejected the request | No |
| `CONTENT_REFUSED` | The provider refused the prompt or the generated content | No |
| `INVALID_RESPONSE` | The answer cannot be used: malformed, empty, or interrupted | No |
| `UNKNOWN` | HTTP 501 or 505 (unsupported functionality or HTTP version), 506 or 508 (server configuration or loop), 510 or 511 (extension or network authentication required), or any unclassified failure | No |

`FailureKind` and `FinishReason` may gain cases in a minor version, like every enum of the library; keep a `default` arm when matching on them.

An error object that a provider sends after a successful HTTP status, as an event of a stream or as the body of the answer instead of `choices`, gets the kind of the status its code usually comes with: `RATE_LIMIT` for a rate-limit code, `UNAVAILABLE` for an overload, server-error or timeout code, `CONTENT_REFUSED` for a moderation code, `INVALID_REQUEST` for an invalid-request type. A numeric code from 400 to 599, as Gemini and gateways send, is read as that HTTP status, and `API_KEY_INVALID` is `AUTHENTICATION`. Any other code is `UNKNOWN`. Its `getCode()` is `0`, and its message reads `Provider "OpenAi" reported an error (rate_limit_exceeded).`

Retries and failover only act on transient failures: a refused prompt is neither retried nor sent to the next route.

## Finish reasons

The same `FinishReason` enum describes why a generation stopped, on a response and on an exception:

| `FinishReason` | Meaning |
| --- | --- |
| `STOP` | Normal end |
| `TOOL_CALLS` | The model requested tools |
| `LENGTH` | Output truncated by the token limit |
| `CONTENT_FILTER` | Output blocked or cut by the provider's safety or policy filters |
| `RECITATION` | Output blocked because it reproduces existing content, for example copyrighted material |

`RECITATION` is the provider's own signal, not a legal assessment. Providers that do not distinguish it report `CONTENT_FILTER`.

## Chat: inspect the answer

A chat answer that stopped early is still returned when it has content, so you can decide what to do with partial text:

```php
<?php

declare(strict_types=1);

use ByCerfrance\LlmApiLib\Chat\FinishReason;

require __DIR__ . '/bootstrap.php';

$response = $chat->chat('Explain crop rotation in three sentences.');

match ($response->getResult()->getFinishReason()) {
    FinishReason::LENGTH => print('Truncated: ' . $response->getText() . PHP_EOL),
    FinishReason::CONTENT_FILTER, FinishReason::RECITATION => print('Blocked by the provider.' . PHP_EOL),
    default => print($response->getText() . PHP_EOL),
};
```

To turn these finishes into exceptions instead, wrap the chat with `FinishReasonGuardChat`: it rejects `LENGTH`, `CONTENT_FILTER` and `RECITATION` by default (see [Retries and failover](retries-and-failover.md#reject-truncated-answers)).

When the provider signals a refusal and returns neither text nor tool calls, the chat throws a `ProviderException` of kind `CONTENT_REFUSED`.
With OpenAI-compatible providers, the signal is a `message.refusal`, a streamed refusal delta, or a `content_filter` finish reason.

On that exception, `getFinishReason()` returns `FinishReason::CONTENT_FILTER`, or `RECITATION` when the provider reports it, and `getProviderReason()` keeps the provider's own finish code when it is a short code without spaces. A composite reason such as `content_filter: RECITATION` gives `RECITATION` from `getFinishReason()` and `null` from `getProviderReason()`. `getReportedUsage()` includes any reported tokens, even when they arrive in a final usage-only stream chunk. The refusal text itself is discarded.

A chat answer cut by the token limit before any text or tool call is a failure too: the chat throws a `ProviderException` of kind `INVALID_RESPONSE`, and `getFinishReason()` returns `FinishReason::LENGTH`.

## Chat: recover what happened before a failure

A chat with tools runs several provider turns. When it fails after at least one of them completed, the exception implements `Chat\InterruptedChatInterface` and carries what already happened:

| Method | Returns |
| --- | --- |
| `getTurns()` | The provider turns completed, and paid for, before the failure |
| `getConversation()` | The history reached, including the results of the tools that completed |

```php
use ByCerfrance\LlmApiLib\Chat\InterruptedChatInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderException;

try {
    $response = $chat->chat($request);
} catch (ProviderException $failure) {
    if ($failure instanceof InterruptedChatInterface && $failure->isTransient()) {
        // Later, continue from where the provider failed: completed tools are not run again.
        $response = $chat->chat($request->withConversation($failure->getConversation()));
    }
}
```

Two exceptions implement it, so existing `catch` blocks keep working:

| Exception | Raised when | Also is |
| --- | --- | --- |
| `Chat\InterruptedProviderException` | The provider fails on a later turn | A `ProviderException`, with the kind and metadata of the original failure |
| `Chat\InterruptedChatException` | A tool fails under `ToolErrorPolicy::STOP`, the tool iteration limit is reached, or tools are requested but not enabled | A `RuntimeException` |

After a provider failure the conversation can be sent again as is. After a tool failure, the last assistant message still has invocations without a result: add the missing results before sending it again. A provider failure on the first turn has nothing to carry and stays a plain `ProviderException`.

## Images: catch the failure

A standalone image is either complete or an exception: an interrupted generation may hold a partial image, so it is never returned as a success.

```php
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderException;

try {
    $image = $generator->generate('A red barn in a green field')->getImages()[0];
} catch (ProviderException $failure) {
    if ($failure->getKind() === FailureKind::CONTENT_REFUSED) {
        // Rephrase the prompt; RECITATION means the image was too close to existing content.
        $copyright = $failure->getFinishReason() === FinishReason::RECITATION;
    }
    error_log(sprintf('Image failed: %s (%s)', $failure->getKind()->value, $failure->getProviderReason() ?? 'no code'));
    throw $failure;
}
```

`$generator` is an ImageGenerator built as in the [images guide](images.md).

| Situation | Kind | Finish reason | Example provider code |
| --- | --- | --- | --- |
| OpenAI moderation refuses the prompt | `CONTENT_REFUSED` | `CONTENT_FILTER` | `moderation_blocked`, `content_policy_violation` |
| Gemini blocks the prompt | `CONTENT_REFUSED` | `CONTENT_FILTER` | `SAFETY`, `PROHIBITED_CONTENT` |
| Gemini blocks the generated image | `CONTENT_REFUSED` | `CONTENT_FILTER` | `IMAGE_SAFETY`, `IMAGE_PROHIBITED_CONTENT` |
| Gemini detects reproduced content | `CONTENT_REFUSED` | `RECITATION` | `IMAGE_RECITATION` |
| Generation cut by the token limit | `INVALID_RESPONSE` | `LENGTH` | `MAX_TOKENS` |
| Other interruption | `INVALID_RESPONSE` | null | `NO_IMAGE`, `IMAGE_OTHER` |
| Text answer without image | `INVALID_RESPONSE` | null | null |

A text answer without image is not interpreted as a refusal: the library does not guess from the wording. Its text is not kept, as it may repeat the prompt.

Related: [Retries and failover](retries-and-failover.md), [Images](images.md).
