<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\Mistral;

use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamControl;
use ByCerfrance\LlmApiLib\Content\NullContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Payload\BuildContext;
use ByCerfrance\LlmApiLib\Payload\ChatPayload;
use ByCerfrance\LlmApiLib\Payload\ModelChatBuilder;
use ByCerfrance\LlmApiLib\Payload\PayloadBuilder;
use ByCerfrance\LlmApiLib\Provider\ChatResult;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\Mistral\Mistral;
use ByCerfrance\LlmApiLib\Provider\Mistral\MistralChatBuilder;
use ByCerfrance\LlmApiLib\Provider\Mistral\MistralReasoningBuilder;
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

#[CoversClass(Mistral::class)]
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
#[UsesClass(MistralChatBuilder::class)]
#[UsesClass(MistralReasoningBuilder::class)]
#[UsesClass(ReasoningEffort::class)]
class MistralStreamingTest extends StreamingOpenAiCompatibleTestCase
{
    protected function createProvider(ClientInterface $client, StreamingTransportInterface $transport): StreamingChatProviderInterface
    {
        return new Mistral('key', $client, streamingTransport: $transport);
    }

    protected function getEndpoint(): string
    {
        return 'https://api.mistral.ai/v1/chat/completions';
    }

    protected function getExpectedId(): string
    {
        return 'Mistral';
    }

    public function testReasoningChunksEmitOnlyTheAnswerAndTravelWithTheToolCall(): void
    {
        $transport = new ChunkTransport([new ChunkResponse([
            $this->delta(['role' => 'assistant', 'content' => '']),
            $this->delta(['content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'I should ']], 'closed' => false]]]),
            $this->delta(['content' => [['type' => 'text', 'text' => 'Add'], ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'add.']], 'closed' => true]]]),
            $this->delta(['content' => 'ing.']),
            $this->delta(['tool_calls' => [['id' => 'q8xuqyyUM', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{"a":20,"b":22}'], 'index' => 0]]], 'tool_calls'),
            "data: [DONE]\n\n",
        ])]);
        $provider = $this->createProvider($this->createStub(ClientInterface::class), $transport);

        $events = $this->events($provider, new ChatRequest(new Conversation(['Add 20 and 22.']), maxTokens: 200, reasoningEffort: ReasoningEffort::HIGH));

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TOOL_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame(['Add', 'ing.'], [$events[0]->text, $events[1]->text]);
        $result = end($events)->result;
        $this->assertSame('Adding.', (string) $result->getMessage()->getContent());
        $this->assertSame(
            [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'I should add.']]]],
            $result->getToolCalls()[0]->getAdditionalFields()[MistralChatBuilder::REASONING_FIELD],
        );
        $body = json_decode((string) $transport->requests[0]->getBody(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame(200, $body['max_tokens']);
        $this->assertSame('high', $body['reasoning_effort']);
    }

    public function testReasoningOfATextAnswerIsDropped(): void
    {
        $transport = new ChunkTransport([new ChunkResponse([
            $this->delta(['content' => [['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'private reasoning']]]]]),
            $this->delta(['content' => '391'], 'stop'),
            "data: [DONE]\n\n",
        ])]);

        $events = $this->events($this->createProvider($this->createStub(ClientInterface::class), $transport));

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame('391', (string) end($events)->result->getMessage()->getContent());
        $this->assertSame([], end($events)->result->getToolCalls());
    }
}
