<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\OpenAiCompatible;

use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamControl;
use ByCerfrance\LlmApiLib\Content\NullContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEvent;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEventType;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkResponse;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkTransport;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;

/**
 * Conformance checks shared by every streaming OpenAI-compatible provider.
 */
abstract class StreamingOpenAiCompatibleTestCase extends TestCase
{
    abstract protected function createProvider(ClientInterface $client, StreamingTransportInterface $transport): StreamingChatProviderInterface;

    abstract protected function getEndpoint(): string;

    abstract protected function getExpectedId(): string;

    public function testTextAndFragmentedToolCallAreAssembledFromTheProviderEndpoint(): void
    {
        $response = new ChunkResponse([
            $this->delta(['role' => 'assistant', 'content' => '']),
            $this->delta(['content' => 'Hel']),
            $this->delta(['content' => 'lo']),
            $this->delta(['tool_calls' => [['index' => 0, 'id' => 'call12345', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{"a":']]]]),
            $this->delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '1}']]]], 'tool_calls'),
            "data: {\"choices\":[],\"model\":\"actual\",\"usage\":{\"prompt_tokens\":10,\"completion_tokens\":5,\"total_tokens\":15}}\n\n",
            "data: [DONE]\n\n",
        ], headers: ['content-type' => 'text/event-stream', 'x-request-id' => 'req-1']);
        $transport = new ChunkTransport([$response]);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), $transport);

        $events = $this->events($provider);

        $this->assertSame($this->getExpectedId(), $provider->getId());
        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TOOL_DELTA, ProviderStreamEventType::TOOL_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $result = end($events)->result;
        $this->assertSame('Hello', (string) $result->getMessage()->getContent());
        $this->assertSame('add', $result->getToolCalls()[0]->getName());
        $this->assertSame(['a' => 1], $result->getToolCalls()[0]->getArguments());
        $this->assertSame(15, $result->getUsage()->getTotalTokens());
        $this->assertSame('actual', $result->getModelName());
        $this->assertSame('req-1', $result->getRequestId());
        $this->assertSame($this->getExpectedId(), $result->getProviderId());
        $request = $transport->requests[0];
        $this->assertSame($this->getEndpoint(), (string) $request->getUri());
        $this->assertSame('Bearer key', $request->getHeaderLine('Authorization'));
        $this->assertSame('text/event-stream', $request->getHeaderLine('Accept'));
        $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($body['stream']);
        $this->assertSame(['include_usage' => true], $body['stream_options']);
        $this->assertTrue($response->closed);
    }

    public function testUnsuccessfulStatusBecomesAProviderFailure(): void
    {
        $response = new ChunkResponse([], 503, ['retry-after' => '2', 'x-request-id' => 'req-2']);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        try {
            $this->events($provider);
            $this->fail('An unsuccessful status must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::UNAVAILABLE, $failure->getKind());
            $this->assertSame(2000, $failure->getRetryAfterMs());
            $this->assertSame('req-2', $failure->getRequestId());
            $this->assertSame($this->getExpectedId(), $failure->getProviderId());
            $this->assertTrue($response->closed);
        }
    }

    public function testUnsuccessfulStatusKeepsTheErrorCodeAndRejectedParameter(): void
    {
        $response = new ChunkResponse(
            ['{"error":{"message":"x","type":"invalid_request_error",', '"param":"model","code":"model_not_found"}}'],
            400,
            ['content-type' => 'application/json', 'mistral-correlation-id' => 'req-3'],
        );
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        try {
            $this->events($provider);
            $this->fail('An unsuccessful status must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_REQUEST, $failure->getKind());
            $this->assertSame(400, $failure->getCode());
            $this->assertSame('model_not_found', $failure->getProviderReason());
            $this->assertSame('model', $failure->getProviderParameter());
            $this->assertSame('req-3', $failure->getRequestId());
            $this->assertSame($this->getExpectedId(), $failure->getProviderId());
            $this->assertTrue($response->closed);
        }
    }

    public function testRefusalCodeOnAnUnsuccessfulStatusIsAContentRefusal(): void
    {
        $response = new ChunkResponse(['{"error":{"message":"x","type":"invalid_request_error","param":null,"code":"content_policy_violation"}}'], 400);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        try {
            $this->events($provider);
            $this->fail('An unsuccessful status must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::CONTENT_REFUSED, $failure->getKind());
            $this->assertSame('content_policy_violation', $failure->getProviderReason());
            $this->assertTrue($response->closed);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function requestIdHeaders(): iterable
    {
        yield 'OpenAI' => ['x-request-id'];
        yield 'plain header' => ['request-id'];
        yield 'Mistral' => ['mistral-correlation-id'];
        yield 'OVH' => ['x-kong-request-id'];
    }

    #[DataProvider('requestIdHeaders')]
    public function testRequestIdIsReadFromTheHeaderOfEachProvider(string $header): void
    {
        $headers = ['content-type' => 'text/event-stream', $header => 'req-4'];
        $completed = new ChunkResponse([$this->delta(['content' => 'Hello'], 'stop'), "data: [DONE]\n\n"], headers: $headers);
        $interrupted = new ChunkResponse([$this->delta(['content' => 'Hello'], 'stop')], headers: $headers);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$completed, $interrupted]));

        $events = $this->events($provider);
        $this->assertSame('req-4', end($events)->result->getRequestId());

        try {
            $this->events($provider);
            $this->fail('A stream without its terminal marker must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::TRANSPORT, $failure->getKind());
            $this->assertSame('req-4', $failure->getRequestId());
        }
    }

    /** @return iterable<string, array{string}> */
    public static function jsonContentTypes(): iterable
    {
        yield 'plain' => ['application/json'];
        yield 'with a charset' => ['Application/JSON; charset=utf-8'];
    }

    #[DataProvider('jsonContentTypes')]
    public function testJsonAnswerToAStreamRequestIsDeliveredInOnePiece(string $contentType): void
    {
        $body = '{"model":"actual","choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}],'
            . '"usage":{"prompt_tokens":2,"completion_tokens":1,"total_tokens":3}}';
        $response = new ChunkResponse([substr($body, 0, 60), substr($body, 60)], headers: ['content-type' => $contentType, 'x-request-id' => 'req-9']);
        $transport = new ChunkTransport([$response]);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), $transport);

        $events = $this->events($provider);

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame('Answer', $events[0]->text);
        $result = $events[1]->result;
        $this->assertSame('Answer', (string) $result->getMessage()->getContent());
        $this->assertSame(3, $result->getUsage()->getTotalTokens());
        $this->assertSame('actual', $result->getModelName());
        $this->assertSame('req-9', $result->getRequestId());
        $this->assertSame($this->getExpectedId(), $result->getProviderId());
        $this->assertTrue(json_decode((string) $transport->requests[0]->getBody(), true, flags: JSON_THROW_ON_ERROR)['stream']);
        $this->assertSame(2, $response->readCount);
        $this->assertTrue($response->closed);
    }

    public function testJsonAnswerWithoutTextEmitsOnlyTheCompletedTurn(): void
    {
        $response = new ChunkResponse([json_encode(['choices' => [[
            'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [
                ['id' => 'call12345', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{"a":1}']],
            ]],
            'finish_reason' => 'tool_calls',
        ]]], JSON_THROW_ON_ERROR)], headers: ['content-type' => 'application/json']);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        $events = $this->events($provider);

        $this->assertSame([ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame(['a' => 1], $events[0]->result->getToolCalls()[0]->getArguments());
        $this->assertTrue($response->closed);
    }

    public function testJsonAnswerIsNotCompletedAfterTheStreamIsClosed(): void
    {
        $response = new ChunkResponse(
            ['{"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}'],
            headers: ['content-type' => 'application/json'],
        );
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));
        $control = new StreamControl();
        $types = [];

        foreach ($provider->stream(new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hi']))), $control) as $event) {
            $types[] = $event->type;
            $control->close();
        }

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA], $types);
        $this->assertTrue($response->closed);
    }

    /** @return iterable<string, array{string}> */
    public static function unexpectedContentTypes(): iterable
    {
        yield 'HTML' => ['text/html'];
        yield 'JSON lines' => ['application/jsonl'];
        yield 'JSON text sequence' => ['application/json-seq; charset=utf-8'];
        yield 'another event type' => ['text/event-stream-like'];
        yield 'none' => [''];
    }

    #[DataProvider('unexpectedContentTypes')]
    public function testSuccessfulResponseThatIsNeitherAnEventStreamNorJsonFails(string $contentType): void
    {
        $response = new ChunkResponse(['{"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}'], headers: ['content-type' => $contentType]);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        try {
            $this->events($provider);
            $this->fail('An unexpected content type must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame('Expected an SSE response.', $failure->getMessage());
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame(0, $response->readCount);
            $this->assertTrue($response->closed);
        }
    }

    /** @return iterable<string, array{string, FailureKind, string|null, string|null, FinishReason|null}> */
    public static function errorEvents(): iterable
    {
        yield 'rate-limit code' => ['{"message":"private text","type":"server_error","code":"rate_limit_exceeded"}', FailureKind::RATE_LIMIT, 'rate_limit_exceeded', null, null];
        yield 'rate-limit status' => ['{"code":429,"message":"private text","status":"RESOURCE_EXHAUSTED"}', FailureKind::RATE_LIMIT, 'RESOURCE_EXHAUSTED', null, null];
        yield 'overload type' => ['{"type":"overloaded_error","message":"private text"}', FailureKind::UNAVAILABLE, 'overloaded_error', null, null];
        yield 'server error type' => ['{"message":"private text","type":"server_error","param":null,"code":null}', FailureKind::UNAVAILABLE, 'server_error', null, null];
        yield 'gateway status' => ['{"code":502,"message":"private text"}', FailureKind::UNAVAILABLE, null, null, null];
        yield 'moderation code' => ['{"message":"private text","type":"invalid_request_error","code":"content_policy_violation"}', FailureKind::CONTENT_REFUSED, 'content_policy_violation', null, FinishReason::CONTENT_FILTER];
        yield 'moderation code alone' => ['{"code":"content_filter"}', FailureKind::CONTENT_REFUSED, 'content_filter', null, FinishReason::CONTENT_FILTER];
        yield 'rejected field' => ['{"message":"private text","type":"invalid_request_error","param":"temperature","code":"invalid_type"}', FailureKind::INVALID_REQUEST, 'invalid_type', 'temperature', null];
        yield 'unclassified code' => ['{"message":"private text","code":"something_else"}', FailureKind::UNKNOWN, 'something_else', null, null];
        yield 'no code' => ['{"message":"private text"}', FailureKind::UNKNOWN, null, null, null];
        yield 'not an object' => ['"private text"', FailureKind::UNKNOWN, null, null, null];
    }

    #[DataProvider('errorEvents')]
    public function testErrorEventBecomesTheFailureOfItsCode(string $error, FailureKind $kind, ?string $reason, ?string $parameter, ?FinishReason $finishReason): void
    {
        $response = new ChunkResponse(
            ['data: {"error":' . $error . ',"usage":{"prompt_tokens":10,"completion_tokens":0,"total_tokens":10}}' . "\n\n"],
            headers: ['content-type' => 'text/event-stream', 'x-request-id' => 'req-6'],
        );
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        try {
            $this->events($provider);
            $this->fail('An error event must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame($kind, $failure->getKind());
            $this->assertSame(in_array($kind, [FailureKind::RATE_LIMIT, FailureKind::UNAVAILABLE], true), $failure->isTransient());
            $this->assertSame($reason, $failure->getProviderReason());
            $this->assertSame($parameter, $failure->getProviderParameter());
            $this->assertSame($finishReason, $failure->getFinishReason());
            $this->assertSame(
                sprintf('Provider "%s" reported an error%s.', $this->getExpectedId(), $reason === null ? '' : ' (' . $reason . ')'),
                $failure->getMessage(),
            );
            // The HTTP status was a success, and the error text may repeat the submitted content.
            $this->assertSame(0, $failure->getCode());
            $this->assertNull($failure->getPrevious());
            $this->assertSame(10, $failure->getReportedUsage()?->getTotalTokens());
            $this->assertSame('req-6', $failure->getRequestId());
            $this->assertSame($this->getExpectedId(), $failure->getProviderId());
            $this->assertTrue($response->closed);
        }
    }

    #[DataProvider('errorEvents')]
    public function testErrorBodyWithASuccessfulStatusIsTheSameFailureSynchronousAndInOnePiece(string $error, FailureKind $kind, ?string $reason, ?string $parameter, ?FinishReason $finishReason): void
    {
        $body = '{"error":' . $error . ',"usage":{"prompt_tokens":10,"completion_tokens":0,"total_tokens":10}}';
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response($body, 200, ['x-request-id' => 'req-6']));
        $response = new ChunkResponse([$body], headers: ['content-type' => 'application/json', 'x-request-id' => 'req-6']);
        $provider = $this->createProvider($client, new ChunkTransport([$response]));
        $failures = [];

        foreach ([
            fn (): mixed => $provider->complete(new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hi'])))),
            fn (): mixed => $this->events($provider),
        ] as $call) {
            try {
                $call();
            } catch (ProviderException $failure) {
                $failures[] = $failure;
            }
        }

        $this->assertCount(2, $failures);
        $this->assertTrue($response->closed);

        foreach ($failures as $failure) {
            $this->assertSame($kind, $failure->getKind());
            $this->assertSame($reason, $failure->getProviderReason());
            $this->assertSame($parameter, $failure->getProviderParameter());
            $this->assertSame($finishReason, $failure->getFinishReason());
            $this->assertSame(
                sprintf('Provider "%s" reported an error%s.', $this->getExpectedId(), $reason === null ? '' : ' (' . $reason . ')'),
                $failure->getMessage(),
            );
            $this->assertSame(0, $failure->getCode());
            $this->assertNull($failure->getPrevious());
            $this->assertSame(10, $failure->getReportedUsage()?->getTotalTokens());
            $this->assertSame('req-6', $failure->getRequestId());
            $this->assertSame($this->getExpectedId(), $failure->getProviderId());
        }
    }

    public function testErrorFieldNextToChoicesDoesNotHideTheAnswer(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(
            '{"error":{"code":"rate_limit_exceeded"},"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}',
        ));
        $provider = $this->createProvider($client, new ChunkTransport([]));

        $result = $provider->complete(new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hi']))));

        $this->assertSame('Answer', (string) $result->getMessage()->getContent());
    }

    public function testToolCallTurnWithoutTextIsTheSameStreamedAndSynchronous(): void
    {
        $call = ['id' => 'call12345', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{"a":1}']];
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(json_encode(['choices' => [[
            'message' => ['role' => 'assistant', 'content' => null, 'tool_calls' => [$call]],
            'finish_reason' => 'tool_calls',
        ]]], JSON_THROW_ON_ERROR)));
        $response = new ChunkResponse([
            $this->delta(['role' => 'assistant', 'content' => null, 'tool_calls' => [['index' => 0, ...$call, 'function' => ['name' => 'add', 'arguments' => '']]]]),
            $this->delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '{"a":1}']]]]),
            $this->delta([], 'tool_calls'),
            "data: [DONE]\n\n",
        ]);
        $provider = $this->createProvider($client, new ChunkTransport([$response]));

        $events = $this->events($provider);
        $streamed = end($events)->result->getMessage();
        $synchronous = $provider->complete(new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hi']))))->getMessage();

        $this->assertInstanceOf(NullContent::class, $streamed->getContent());
        $this->assertEquals($synchronous, $streamed);
        // The next request then carries the same assistant message, without an empty content.
        $this->assertSame(json_encode($synchronous, JSON_THROW_ON_ERROR), json_encode($streamed, JSON_THROW_ON_ERROR));
        $this->assertArrayNotHasKey('content', $streamed->jsonSerialize());
    }

    public function testEmptyTextDeltaIsKeptLikeAnEmptySynchronousContent(): void
    {
        $response = new ChunkResponse([$this->delta(['role' => 'assistant', 'content' => '']), $this->delta([], 'stop'), "data: [DONE]\n\n"]);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        $events = $this->events($provider);

        $this->assertSame([ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertInstanceOf(TextContent::class, $events[0]->result->getMessage()->getContent());
        $this->assertSame('', (string) $events[0]->result->getMessage()->getContent());
    }

    public function testAnswerWithNeitherTextNorToolCallsFailsStreamedAndSynchronous(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response('{"choices":[{"message":{"role":"assistant","content":null},"finish_reason":"stop"}]}'));
        $response = new ChunkResponse(
            [$this->delta(['role' => 'assistant', 'content' => null]), $this->delta([], 'stop'), "data: [DONE]\n\n"],
            headers: ['content-type' => 'text/event-stream', 'x-request-id' => 'req-7'],
        );
        $provider = $this->createProvider($client, new ChunkTransport([$response]));
        $failures = [];

        foreach ([fn () => $this->events($provider), fn () => $provider->complete(new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hi']))))] as $call) {
            try {
                $call();
                $this->fail('An answer without text or tool calls must fail.');
            } catch (ProviderException $failure) {
                $failures[] = $failure;
            }
        }

        foreach ($failures as $failure) {
            $this->assertSame('The provider returned neither text nor tool calls.', $failure->getMessage());
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame($this->getExpectedId(), $failure->getProviderId());
        }
        $this->assertSame('req-7', $failures[0]->getRequestId());
        $this->assertTrue($response->closed);
    }

    public function testInvalidCompletedTurnKeepsTheMessageOfTheSynchronousParser(): void
    {
        $response = new ChunkResponse([$this->delta([], 'tool_calls'), "data: [DONE]\n\n"]);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        try {
            $this->events($provider);
            $this->fail('A tool-call finish without tool calls must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame('Tool-call finish reason requires tool invocations.', $failure->getMessage());
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertTrue($response->closed);
        }
    }

    /** @return iterable<string, array{string, array<string, string>, FailureKind}> */
    public static function failedStreams(): iterable
    {
        yield 'neither an event stream nor JSON' => ['<html></html>', ['content-type' => 'text/html'], FailureKind::INVALID_RESPONSE];
        yield 'malformed JSON answer' => ['{"choices":', ['content-type' => 'application/json'], FailureKind::INVALID_RESPONSE];
        yield 'JSON answer without a choice' => ['{}', ['content-type' => 'application/json'], FailureKind::INVALID_RESPONSE];
        yield 'event that is not an object' => ["data: \"x\"\n\n", ['content-type' => 'text/event-stream'], FailureKind::INVALID_RESPONSE];
        yield 'malformed event' => ["data: {\n\n", ['content-type' => 'text/event-stream'], FailureKind::INVALID_RESPONSE];
        yield 'invalid completed turn' => [
            "data: {\"choices\":[{\"index\":0,\"delta\":{},\"finish_reason\":\"tool_calls\"}]}\n\ndata: [DONE]\n\n",
            ['content-type' => 'text/event-stream'],
            FailureKind::INVALID_RESPONSE,
        ];
    }

    /** @param array<string, string> $headers */
    #[DataProvider('failedStreams')]
    public function testFailedStreamKeepsTheRequestId(string $body, array $headers, FailureKind $kind): void
    {
        $response = new ChunkResponse([$body], headers: [...$headers, 'x-request-id' => 'req-5']);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), new ChunkTransport([$response]));

        try {
            $this->events($provider);
            $this->fail('An invalid stream must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame($kind, $failure->getKind());
            $this->assertSame('req-5', $failure->getRequestId());
            $this->assertTrue($response->closed);
        }
    }

    /** @return list<ProviderStreamEvent> */
    protected function events(StreamingChatProviderInterface $provider, ?ChatRequest $request = null): array
    {
        $request ??= new ChatRequest(new Conversation(['Hi']));

        return iterator_to_array($provider->stream(new ProviderChatRequest(new Model('model'), $request), new StreamControl()), false);
    }

    /** @param array<string, mixed> $delta */
    protected function delta(array $delta, ?string $finish = null): string
    {
        return 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $finish]]], JSON_THROW_ON_ERROR) . "\n\n";
    }
}
