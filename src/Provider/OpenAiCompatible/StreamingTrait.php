<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\OpenAiCompatible;

use ByCerfrance\LlmApiLib\Chat\Streaming\StreamControl;
use ByCerfrance\LlmApiLib\Model\ParameterPolicy;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequestInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEvent;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEventType;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\StreamingResponseInterface;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use JsonException;
use Override;
use Psr\Http\Client\ClientInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;
use SensitiveParameter;

/**
 * Progressive chat completions over server-sent events, for OpenAI-compatible providers.
 *
 * The using class extends AbstractOpenAiCompatible and implements StreamingChatProviderInterface.
 */
trait StreamingTrait
{
    private const int MAX_ERROR_BODY_BYTES = 65536;

    private readonly StreamingTransportInterface $streamingTransport;

    /** @param array<string, mixed> $extraBody Additional provider-specific root fields. */
    public function __construct(
        #[SensitiveParameter]
        string $apiKey,
        ClientInterface $client,
        StreamingTransportInterface $transport,
        ?string $id = null,
        array $extraBody = [],
        ?LoggerInterface $logger = null,
        ParameterPolicy $parameterPolicy = ParameterPolicy::STRICT,
    ) {
        parent::__construct($apiKey, $client, $id, $extraBody, $logger, $parameterPolicy);
        $this->streamingTransport = $transport;
    }

    #[Override]
    public function stream(ProviderChatRequestInterface $request, StreamControl $control): iterable
    {
        if ($control->isClosed()) {
            return;
        }
        $httpRequest = $this->createHttpRequest($request, true)->withHeader('Accept', 'text/event-stream');
        $response = null;
        $closer = null;
        $requestId = null;

        try {
            $response = $this->streamingTransport->open($httpRequest);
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

            if (!str_starts_with(strtolower($response->getHeaderLine('Content-Type')), 'text/event-stream')) {
                throw new ProviderException('Expected an SSE response.', kind: FailureKind::INVALID_RESPONSE, requestId: $requestId, providerId: $this->getId());
            }
            $message = ['role' => 'assistant', 'content' => ''];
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

                if (!is_array($data) || isset($data['error'])) {
                    throw new ProviderException('Invalid streamed response.', kind: FailureKind::INVALID_RESPONSE, requestId: $requestId, providerId: $this->getId());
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
                        $message['content'] .= $delta['content'];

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

            try {
                $result = $this->parseResult(array_filter([
                    'choices' => [['message' => $message, 'finish_reason' => $finish]], 'usage' => $usage, 'model' => $model, 'service_tier' => $tier,
                ], static fn (mixed $value): bool => $value !== null), $requestId);
            } catch (ProviderException $failure) {
                throw $failure;
            } catch (RuntimeException $failure) {
                throw new ProviderException('Invalid completed stream response.', previous: $failure, kind: FailureKind::INVALID_RESPONSE, requestId: $requestId, providerId: $this->getId());
            }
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
