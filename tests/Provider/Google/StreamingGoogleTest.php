<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\Google;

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
use ByCerfrance\LlmApiLib\Provider\Google\Google;
use ByCerfrance\LlmApiLib\Provider\Google\GoogleChatBuilder;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEvent;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEventType;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;
use ByCerfrance\LlmApiLib\Tests\Provider\OpenAiCompatible\StreamingOpenAiCompatibleTestCase;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkResponse;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkTransport;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\SseEvent;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Http\Client\ClientInterface;

#[CoversClass(Google::class)]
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
#[UsesClass(SseDecoder::class)]
#[UsesClass(SseEvent::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(GoogleChatBuilder::class)]
class StreamingGoogleTest extends StreamingOpenAiCompatibleTestCase
{
    protected function createProvider(ClientInterface $client, StreamingTransportInterface $transport): StreamingChatProviderInterface
    {
        return new Google('key', $client, streamingTransport: $transport);
    }

    protected function getEndpoint(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';
    }

    protected function getExpectedId(): string
    {
        return 'Google';
    }

    public function testWholeToolCallsWithoutIndexAreKeptInOrder(): void
    {
        $signature = ['google' => ['thought_signature' => 'opaque']];
        $transport = new ChunkTransport([new ChunkResponse([
            $this->delta(['role' => 'assistant', 'tool_calls' => [
                ['extra_content' => $signature, 'function' => ['arguments' => '{"a":1,"b":2}', 'name' => 'add'], 'id' => 'call_1', 'type' => 'function'],
                ['function' => ['arguments' => '{"a":10,"b":20}', 'name' => 'add'], 'id' => 'call_2', 'type' => 'function'],
            ]]),
            $this->delta(['role' => 'assistant', 'tool_calls' => [
                ['function' => ['arguments' => '{"a":5,"b":5}', 'name' => 'add'], 'id' => 'call_3', 'type' => 'function'],
            ]]),
            $this->delta(['role' => 'assistant'], 'stop'),
            "data: [DONE]\n\n",
        ])]);

        $events = $this->events($this->createProvider($this->createStub(ClientInterface::class), $transport));

        $this->assertSame([ProviderStreamEventType::TOOL_DELTA, ProviderStreamEventType::TOOL_DELTA, ProviderStreamEventType::TOOL_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame([0, 1, 2], [$events[0]->toolIndex, $events[1]->toolIndex, $events[2]->toolIndex]);
        $calls = end($events)->result->getToolCalls();
        $this->assertSame(['call_1', 'call_2', 'call_3'], array_map(static fn (ToolCall $call): string => $call->getId(), $calls));
        $this->assertSame(['a' => 10, 'b' => 20], $calls[1]->getArguments());
        $this->assertSame(['extra_content' => $signature], $calls[0]->getAdditionalFields());
    }

    public function testThinkingTokensAreCountedAsOutput(): void
    {
        $transport = new ChunkTransport([new ChunkResponse([
            $this->delta(['role' => 'assistant', 'content' => 'Answer'], 'stop'),
            "data: {\"choices\":[],\"usage\":{\"prompt_tokens\":13,\"completion_tokens\":3,\"total_tokens\":85}}\n\n",
            "data: [DONE]\n\n",
        ])]);

        $events = $this->events($this->createProvider($this->createStub(ClientInterface::class), $transport));

        $usage = end($events)->result->getUsage();
        $this->assertSame(13, $usage->getPromptTokens());
        $this->assertSame(72, $usage->getCompletionTokens());
        $this->assertSame(85, $usage->getTotalTokens());
    }
}
