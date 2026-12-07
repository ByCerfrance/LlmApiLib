<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\OpenAiCompatible;

use ByCerfrance\LlmApiLib\Chat\Streaming\StreamControl;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequestInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEvent;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEventType;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\StreamingResponseInterface;
use JsonException;
use Override;
use RuntimeException;
use Stringable;

/**
 * Progressive chat completions over server-sent events: the stream() of AbstractOpenAiCompatible.
 *
 * Kept apart for readability. It relies on the members of that class, among which its optional streaming transport.
 *
 * @internal Use AbstractOpenAiCompatible; the trait is not covered by the compatibility promise.
 */
trait StreamingTrait
{
    private const int MAX_ERROR_BODY_BYTES = 65536;

    #[Override]
    public function stream(ProviderChatRequestInterface $request, StreamControl $control): iterable
    {
        if ($control->isClosed()) {
            return;
        }

        if ($this->streamingTransport === null && !$this->supportsProgressiveDelivery()) {
            yield from $this->deliverWhole($this->complete($request), $request, $control);

            return;
        }
        $transport = $this->streamingTransport ?? new CurlStreamingTransport();
        $httpRequest = $this->createHttpRequest($request, true)->withHeader('Accept', 'text/event-stream');
        $response = null;
        $closer = null;
        $requestId = null;

        try {
            $response = $transport->open($httpRequest);
            $closer = $control->onClose($response->close(...));
            $requestId = ProviderException::requestIdFrom($response->getHeaderLine(...));
            $status = $response->getStatusCode();

            if ($status < 200 || $status >= 300) {
                throw ProviderException::fromHttpError(
                    $this->getId(),
                    $status,
                    $this->readErrorBody($response),
                    $response->getHeaderLine('Retry-After'),
                    $requestId ?? '',
                );
            }
            // The media type alone: "application/jsonl" is not JSON, and parameters such as the charset do not matter.
            $mediaType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));

            if ($mediaType === 'application/json') {
                // The endpoint ignored the stream option and answered like a synchronous completion.
                $body = '';

                foreach ($response->chunks() as $chunk) {
                    $body .= $chunk;
                }

                if ($control->isClosed()) {
                    return;
                }
                yield from $this->deliverWhole($this->parseCompletionBody($body, $requestId), $request, $control);

                return;
            }

            if ($mediaType !== 'text/event-stream') {
                throw new ProviderException('Expected an SSE response.', kind: FailureKind::INVALID_RESPONSE, requestId: $requestId, providerId: $this->getId());
            }
            // The content stays null until a text delta arrives, as in a synchronous answer without text.
            $message = ['role' => 'assistant', 'content' => null];
            $tools = [];
            $usage = null;
            $model = null;
            $tier = null;
            $finish = null;
            $done = false;
            $state = [];

            foreach ((new SseDecoder())->events($response->chunks()) as $event) {
                if ($control->isClosed()) {
                    return;
                }

                if ($event->data === '[DONE]') {
                    $done = true;
                    break;
                }
                $data = json_decode($event->data, true, flags: JSON_THROW_ON_ERROR);

                if (!is_array($data)) {
                    throw new ProviderException('Invalid streamed response.', kind: FailureKind::INVALID_RESPONSE, requestId: $requestId, providerId: $this->getId());
                }

                if (isset($data['error'])) {
                    // The status was already sent: the provider reports the failure as an event.
                    throw ProviderException::fromErrorObject($this->getId(), $data, $requestId ?? '');
                }
                $model = $data['model'] ?? $model;
                $tier = $data['service_tier'] ?? $tier;
                $usage = $data['usage'] ?? $usage;
                $choices = $data['choices'] ?? [];

                if (!is_array($choices) || count($choices) > 1) {
                    throw new JsonException('Invalid streamed choice list.');
                }

                foreach ($choices as $choice) {
                    if (!is_array($choice)) {
                        throw new JsonException('Invalid streamed choice.');
                    }

                    if (($choice['index'] ?? 0) !== 0) {
                        throw new JsonException('Only one streaming choice is supported.');
                    }

                    if ($finish !== null && !empty($choice['delta'])) {
                        throw new JsonException('Content after finish reason.');
                    }
                    $delta = $choice['delta'] ?? [];

                    if (!is_array($delta)) {
                        throw new JsonException('Unsupported streamed delta.');
                    }
                    $delta = $this->normalizeStreamDelta($delta, count($tools), $state);

                    if (isset($delta['function_call']) || isset($delta['audio']) || isset($delta['images'])
                        || (isset($delta['refusal']) && !is_string($delta['refusal']))
                        || (isset($delta['role']) && $delta['role'] !== 'assistant')) {
                        throw new JsonException('Unsupported streamed delta.');
                    }

                    if (($delta['refusal'] ?? '') !== '') {
                        // Keep the signal for the completion parser without collecting refusal text.
                        $message['refusal'] = '[redacted]';
                    }

                    if (isset($delta['content'])) {
                        if (!is_string($delta['content'])) {
                            throw new JsonException('Expected text delta.');
                        }
                        $message['content'] = ($message['content'] ?? '') . $delta['content'];

                        if ($delta['content'] !== '') {
                            yield new ProviderStreamEvent(ProviderStreamEventType::TEXT_DELTA, $delta['content']);
                        }

                        if ($control->isClosed()) {
                            return;
                        }
                    }
                    $fragments = $delta['tool_calls'] ?? [];

                    if (!is_array($fragments) || !array_is_list($fragments)) {
                        throw new JsonException('Invalid tool fragment list.');
                    }

                    foreach ($fragments as $fragment) {
                        if (!is_array($fragment) || (isset($fragment['function']) && !is_array($fragment['function']))) {
                            throw new JsonException('Invalid tool fragment.');
                        }
                        $index = $fragment['index'] ?? null;

                        if (!is_int($index) || $index < 0 || (isset($fragment['type']) && $fragment['type'] !== 'function')) {
                            throw new JsonException('Invalid streamed tool index/type.');
                        }
                        $tools[$index] ??= ['id' => '', 'type' => 'function', 'function' => ['name' => '', 'arguments' => '']];

                        foreach (['id', 'name', 'arguments'] as $field) {
                            $piece = $field === 'id' ? ($fragment['id'] ?? '') : ($fragment['function'][$field] ?? '');

                            if (!is_string($piece)) {
                                throw new JsonException('Invalid tool fragment.');
                            }

                            if ($field === 'id') {
                                $tools[$index]['id'] .= $piece;
                            } else {
                                $tools[$index]['function'][$field] .= $piece;
                            }
                        }
                        $additional = array_diff_key($fragment, array_flip(['index', 'id', 'type', 'function']));
                        $tools[$index] = array_replace_recursive($tools[$index], $additional);
                        yield new ProviderStreamEvent(ProviderStreamEventType::TOOL_DELTA, $fragment['function']['arguments'] ?? '', $index);

                        if ($control->isClosed()) {
                            return;
                        }
                    }
                    $finish = $choice['finish_reason'] ?? $finish;
                }
            }

            if ($control->isClosed()) {
                return;
            }

            if (!$done || $finish === null) {
                throw new ProviderException('Stream ended before its terminal marker and finish reason.', kind: FailureKind::TRANSPORT, requestId: $requestId, providerId: $this->getId());
            }
            ksort($tools);
            $message['tool_calls'] = array_values($tools);
            $message = $this->completeStreamMessage($message, $state);
            // The same shape and the same parsing as a synchronous completion, so that both give the same turn.
            $result = $this->parseCompletion(array_filter([
                'choices' => [['message' => $message, 'finish_reason' => $finish]], 'usage' => $usage, 'model' => $model, 'service_tier' => $tier,
            ], static fn (mixed $value): bool => $value !== null), $requestId);
            yield new ProviderStreamEvent(ProviderStreamEventType::TURN_COMPLETED, result: $result);
        } catch (ProviderException $failure) {
            throw $failure;
        } catch (JsonException $failure) {
            throw new ProviderException('Malformed SSE payload.', previous: $failure, kind: FailureKind::INVALID_RESPONSE, requestId: $requestId, providerId: $this->getId());
        } catch (RuntimeException $failure) {
            throw new ProviderException('Streaming transport or response failed.', previous: $failure, kind: FailureKind::TRANSPORT, requestId: $requestId, providerId: $this->getId());
        } finally {
            $response?->close();

            if ($closer !== null) {
                $control->remove($closer);
            }
        }
    }

    /**
     * Whether the default transport can deliver a response progressively; it needs the cURL extension.
     *
     * @internal Test seam, not an extension point.
     */
    protected function supportsProgressiveDelivery(): bool
    {
        return extension_loaded('curl');
    }

    /**
     * Adapts a provider-specific delta to the OpenAI shape before it is assembled.
     *
     * @param array<mixed> $delta
     * @param int $toolCount Number of tool calls assembled from earlier deltas.
     * @param array<string, mixed> $state Provider data kept for the duration of one stream.
     *
     * @return array<mixed>
     */
    protected function normalizeStreamDelta(array $delta, int $toolCount, array &$state): array
    {
        return $delta;
    }

    /**
     * Adapts the assembled assistant message before it is parsed like a synchronous answer.
     *
     * @param array<string, mixed> $message
     * @param array<string, mixed> $state Provider data collected by normalizeStreamDelta().
     *
     * @return array<string, mixed>
     */
    protected function completeStreamMessage(array $message, array $state): array
    {
        return $message;
    }

    /**
     * Emits an answer received in one piece: its text, then the completed turn.
     *
     * @return iterable<ProviderStreamEvent>
     */
    private function deliverWhole(ChatResultInterface $result, ProviderChatRequestInterface $request, StreamControl $control): iterable
    {
        $this->getLogger()?->info(
            'Streaming unavailable; the answer was delivered in one piece.',
            ['provider' => $this->getId(), 'model' => $request->getModel()->getName()],
        );
        $content = $result->getMessage()->getContent();
        $text = $content instanceof Stringable ? (string) $content : '';

        if ($text !== '') {
            yield new ProviderStreamEvent(ProviderStreamEventType::TEXT_DELTA, $text);

            if ($control->isClosed()) {
                return;
            }
        }
        yield new ProviderStreamEvent(ProviderStreamEventType::TURN_COMPLETED, result: $result);
    }

    /** Reads the start of an error body: enough for the error object, without following an endless stream. */
    private function readErrorBody(StreamingResponseInterface $response): string
    {
        $body = '';

        try {
            foreach ($response->chunks() as $chunk) {
                $body .= $chunk;

                if (strlen($body) >= self::MAX_ERROR_BODY_BYTES) {
                    break;
                }
            }
        } catch (RuntimeException) {
            // The status alone still describes the failure.
            return '';
        }

        return substr($body, 0, self::MAX_ERROR_BODY_BYTES);
    }
}
