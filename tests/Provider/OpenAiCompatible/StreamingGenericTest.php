<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\OpenAiCompatible;

use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamControl;
use ByCerfrance\LlmApiLib\Content\NullContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Payload\BuildContext;
use ByCerfrance\LlmApiLib\Payload\ChatPayload;
use ByCerfrance\LlmApiLib\Payload\ModelChatBuilder;
use ByCerfrance\LlmApiLib\Payload\PayloadBuilder;
use ByCerfrance\LlmApiLib\Provider\ChatResult;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\Generic;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEvent;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEventType;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\FixtureServer;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingResponse;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\SseEvent;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\RequiresFunction;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Http\Client\ClientInterface;

#[CoversClass(Generic::class)]
#[UsesClass(ChatRequest::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(Message::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(FinishReason::class)]
#[UsesClass(StreamControl::class)]
#[UsesClass(NullContent::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(Model::class)]
#[UsesClass(BuildContext::class)]
#[UsesClass(ChatPayload::class)]
#[UsesClass(ModelChatBuilder::class)]
#[UsesClass(PayloadBuilder::class)]
#[UsesClass(ChatResult::class)]
#[UsesClass(JsonTransport::class)]
#[UsesClass(ChatContentBuilder::class)]
#[UsesClass(ProviderChatRequest::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(ProviderStreamEvent::class)]
#[UsesClass(ProviderStreamEventType::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(CurlStreamingResponse::class)]
#[UsesClass(CurlStreamingTransport::class)]
#[UsesClass(SseDecoder::class)]
#[UsesClass(SseEvent::class)]
#[UsesClass(TokenUsage::class)]
class StreamingGenericTest extends StreamingOpenAiCompatibleTestCase
{
    protected function createProvider(ClientInterface $client, StreamingTransportInterface $transport): StreamingChatProviderInterface
    {
        return new Generic('https://example.test/v1/chat/completions', 'key', $client, streamingTransport: $transport);
    }

    protected function getEndpoint(): string
    {
        return 'https://example.test/v1/chat/completions';
    }

    protected function getExpectedId(): string
    {
        return 'Generic';
    }

    #[RequiresPhpExtension('curl')]
    public function testStreamUsesTheCurlTransportByDefault(): void
    {
        // A port that was just released: the connection is refused at once.
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $provider = new Generic('http://' . $address . '/v1/chat/completions', 'key', $client);

        try {
            $this->events($provider);
            $this->fail('A refused connection must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame('Streaming transport or response failed.', $failure->getMessage());
            $this->assertSame(FailureKind::TRANSPORT, $failure->getKind());
            $this->assertSame('Streaming transport failed before response headers.', $failure->getPrevious()?->getMessage());
        }
        // Destroy the response within this test so its destructor is not attributed to a later one.
        unset($failure);
        gc_collect_cycles();
    }

    #[RequiresPhpExtension('curl')]
    #[RequiresFunction('proc_open')]
    public function testTransportTimeoutIsATransientTransportFailure(): void
    {
        $server = FixtureServer::start();
        $provider = new Generic($server->url(['mode' => 'silent']), 'key', $this->createStub(ClientInterface::class), streamingTransport: new CurlStreamingTransport(idleTimeoutMs: 150));

        try {
            $this->events($provider);
            $this->fail('A server that never answers must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame('Streaming transport or response failed.', $failure->getMessage());
            $this->assertSame(FailureKind::TRANSPORT, $failure->getKind());
            $this->assertTrue($failure->isTransient());
            $this->assertSame('Generic', $failure->getProviderId());
            $this->assertSame('Streaming transport received no data within the idle timeout.', $failure->getPrevious()?->getMessage());
        } finally {
            $server->stop();
        }
        // Destroy the response within this test so its destructor is not attributed to a later one.
        unset($failure);
        gc_collect_cycles();
    }
}
