<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\OpenAiCompatible;

use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamControl;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEvent;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkResponse;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkTransport;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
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
        $this->assertSame(['text.delta', 'text.delta', 'tool.delta', 'tool.delta', 'turn.completed'], array_column($events, 'type'));
        $result = end($events)->result;
        $this->assertSame('Hello', (string) $result->getMessage()->getContent());
        $this->assertSame('add', $result->getToolCalls()[0]->name);
        $this->assertSame(['a' => 1], $result->getToolCalls()[0]->arguments);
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
