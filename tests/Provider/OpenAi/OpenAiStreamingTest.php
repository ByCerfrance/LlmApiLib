<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\OpenAi;

use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\ChatResponse;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\Guard\GuardException;
use ByCerfrance\LlmApiLib\Chat\Guard\StreamingGuardChat;
use ByCerfrance\LlmApiLib\Chat\ServiceTier;
use ByCerfrance\LlmApiLib\Chat\Streaming\ChatEvent;
use ByCerfrance\LlmApiLib\Chat\Streaming\ChatEventType;
use ByCerfrance\LlmApiLib\Chat\Streaming\ChatStream;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamControl;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamingChat;
use ByCerfrance\LlmApiLib\Chat\Streaming\StreamingChatUsage;
use ByCerfrance\LlmApiLib\Chat\ToolChoice;
use ByCerfrance\LlmApiLib\Content\NullContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Model\ParameterPolicy;
use ByCerfrance\LlmApiLib\Normalization\NullPromptNormalizer;
use ByCerfrance\LlmApiLib\Normalization\NullResponseNormalizer;
use ByCerfrance\LlmApiLib\Payload\BuildContext;
use ByCerfrance\LlmApiLib\Payload\ChatPayload;
use ByCerfrance\LlmApiLib\Payload\ModelChatBuilder;
use ByCerfrance\LlmApiLib\Payload\PayloadBuilder;
use ByCerfrance\LlmApiLib\Provider\ChatResult;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAi;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAiChatBuilder;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEvent;
use ByCerfrance\LlmApiLib\Provider\ProviderStreamEventType;
use ByCerfrance\LlmApiLib\Provider\RetryStreamingProvider;
use ByCerfrance\LlmApiLib\Resilience\RetryPolicy;
use ByCerfrance\LlmApiLib\Resilience\RetryRunner;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkResponse;
use ByCerfrance\LlmApiLib\Tests\Transport\Fixture\ChunkTransport;
use ByCerfrance\LlmApiLib\Tool\AbstractTool;
use ByCerfrance\LlmApiLib\Tool\InvocationRegistry;
use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\Tool;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolErrorPolicy;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use ByCerfrance\LlmApiLib\Tool\ToolSchema;
use ByCerfrance\LlmApiLib\Transport\CurlStreamingTransport;
use ByCerfrance\LlmApiLib\Transport\SseDecoder;
use ByCerfrance\LlmApiLib\Transport\SseEvent;
use ByCerfrance\LlmApiLib\Transport\StreamingResponseInterface;
use ByCerfrance\LlmApiLib\Transport\StreamingTransportInterface;
use ByCerfrance\LlmApiLib\Usage\Measurement;
use ByCerfrance\LlmApiLib\Usage\Pricing\Cost;
use ByCerfrance\LlmApiLib\Usage\Pricing\Pricing;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use ByCerfrance\LlmApiLib\Usage\UsageAccumulator;
use ByCerfrance\LlmApiLib\Usage\UsageBoundary;
use ByCerfrance\LlmApiLib\Usage\UsageCollector;
use ByCerfrance\LlmApiLib\Usage\UsageComposite;
use ByCerfrance\LlmApiLib\Usage\UsageRecord;
use ByCerfrance\LlmApiLib\Usage\UsageSnapshot;
use ByCerfrance\LlmApiLib\Usage\UsageTotal;
use LogicException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Log\LoggerInterface;
use RuntimeException;

#[CoversClass(OpenAi::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(NullResponseNormalizer::class)]
#[UsesClass(StreamingChat::class)]
#[UsesClass(ChatStream::class)]
#[UsesClass(StreamControl::class)]
#[UsesClass(RetryStreamingProvider::class)]
#[UsesClass(StreamingChatUsage::class)]
#[UsesClass(StreamingGuardChat::class)]
#[UsesClass(Chat::class)]
#[UsesClass(ChatEvent::class)]
#[UsesClass(ChatEventType::class)]
#[UsesClass(ProviderStreamEvent::class)]
#[UsesClass(ProviderStreamEventType::class)]
#[UsesClass(CurlStreamingTransport::class)]
#[UsesClass(SseDecoder::class)]
#[UsesClass(SseEvent::class)]
#[UsesClass(ChatRequest::class)]
#[UsesClass(ChatResponse::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(Model::class)]
#[UsesClass(Capability::class)]
#[UsesClass(ParameterPolicy::class)]
#[UsesClass(AbstractOpenAiCompatible::class)]
#[UsesClass(ProviderChatRequest::class)]
#[UsesClass(ChatResult::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(Cost::class)]
#[UsesClass(Pricing::class)]
#[UsesClass(PayloadBuilder::class)]
#[UsesClass(BuildContext::class)]
#[UsesClass(ChatPayload::class)]
#[UsesClass(ChatContentBuilder::class)]
#[UsesClass(ModelChatBuilder::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(Message::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(FinishReason::class)]
#[UsesClass(ServiceTier::class)]
#[UsesClass(NullContent::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(AbstractTool::class)]
#[UsesClass(Tool::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolCollection::class)]
#[UsesClass(ToolResult::class)]
#[UsesClass(ToolSchema::class)]
#[UsesClass(ToolErrorPolicy::class)]
#[UsesClass(ToolChoice::class)]
#[UsesClass(ToolExecutor::class)]
#[UsesClass(InvocationRegistry::class)]
#[UsesClass(JsonSchemaArgumentsValidator::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(RetryPolicy::class)]
#[UsesClass(RetryRunner::class)]
#[UsesClass(GuardException::class)]
#[UsesClass(Measurement::class)]
#[UsesClass(UsageRecord::class)]
#[UsesClass(UsageCollector::class)]
#[UsesClass(UsageBoundary::class)]
#[UsesClass(UsageAccumulator::class)]
#[UsesClass(UsageComposite::class)]
#[UsesClass(UsageSnapshot::class)]
#[UsesClass(UsageTotal::class)]
#[UsesClass(JsonTransport::class)]
#[UsesClass(OpenAiChatBuilder::class)]
class OpenAiStreamingTest extends TestCase
{
    public function testProgressiveTextAndFinalUsageAreAssembled(): void
    {
        $response = new ChunkResponse([$this->delta(['content' => 'Hel']), $this->delta(['content' => 'lo'], 'stop'), $this->usage(), "data: [DONE]\n\n"]);
        $transport = new ChunkTransport([$response]);
        $stream = $this->chat($transport)->stream('Hi');
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $this->assertSame('Hel', $iterator->current()->text);
        $this->assertSame(1, $response->readCount);
        $events = [];
        while ($iterator->valid()) {
            $events[] = $iterator->current();
            $iterator->next();
        }
        $final = $events[array_key_last($events)]->response;
        $this->assertSame('Hello', (string) $final->getResult()->getMessage()->getContent());
        $this->assertSame(15, $final->getUsage()->getTotalTokens());
        $this->assertSame(ServiceTier::FLEX, $final->getResult()->getServiceTier());
        $this->assertTrue($response->closed);
        $body = json_decode((string) $transport->requests[0]->getBody(), true);
        $this->assertTrue($body['stream']);
        $this->assertTrue($body['stream_options']['include_usage']);
    }

    public function testFragmentedToolsExecuteOnlyAfterTerminalMarkerAndContinue(): void
    {
        $first = new ChunkResponse(str_split(
            $this->delta(['tool_calls' => [['index' => 0, 'id' => 'call', 'type' => 'function', 'function' => ['name' => 'double', 'arguments' => '{"n":']]]])
            . $this->delta(['tool_calls' => [['index' => 0, 'function' => ['arguments' => '2}']]]], 'tool_calls') . "data: [DONE]\n\n",
            7
        ));
        $second = new ChunkResponse([$this->delta(['content' => '4'], 'stop') . $this->usage() . "data: [DONE]\n\n"]);
        $transport = new ChunkTransport([$first, $second]);
        $executions = 0;
        $tool = new Tool('double', 'Double', ['type' => 'object', 'required' => ['n']], function (array $args) use (&$executions, $first): string {
            $this->assertTrue($first->closed);
            $executions++;

            return (string) ($args['n'] * 2);
        });
        $events = iterator_to_array($this->chat($transport)->stream(new ChatRequest(new Conversation(['Calculate']), tools: new ToolCollection($tool))), false);
        $this->assertSame(1, $executions);
        $this->assertSame([ChatEventType::TOOL_DELTA, ChatEventType::TOOL_DELTA, ChatEventType::TOOL_STARTED, ChatEventType::TOOL_COMPLETED, ChatEventType::TEXT_DELTA, ChatEventType::COMPLETED], array_column($events, 'type'));
        $this->assertSame('call', json_decode((string) $transport->requests[1]->getBody(), true)['messages'][2]['tool_call_id']);
        $this->assertCount(4, $events[5]->response->toConversation());
        $this->assertNull($events[5]->response->getUsage()->getTotalTokens());
        $this->assertNull((new Pricing('USD', input: 1, output: 2, cachedInput: 1))->estimate($events[5]->response->getUsage())->amount);
    }

    public static function refusedStreams(): iterable
    {
        yield 'fragmented refusal' => [[['refusal' => 'private'], ['refusal' => ' refusal']], 'stop'];
        yield 'filtered without text' => [[['content' => '']], 'content_filter'];
    }

    #[DataProvider('refusedStreams')]
    public function testRefusedStreamEmitsNoEventsAndKeepsTrailingUsage(array $deltas, string $finish): void
    {
        $chunks = array_map(fn (array $delta): string => $this->delta($delta), $deltas);
        $response = new ChunkResponse(
            [...$chunks, $this->delta([], $finish), $this->usage(), "data: [DONE]\n\n"],
            headers: ['content-type' => 'text/event-stream', 'x-request-id' => 'req-6']
        );

        try {
            foreach ($this->chat(new ChunkTransport([$response]))->stream('Hi') as $event) {
                $this->fail('A refusal without an answer must not emit a chat event.');
            }
            $this->fail('A completed refusal must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::CONTENT_REFUSED, $failure->getKind());
            $this->assertSame(FinishReason::CONTENT_FILTER, $failure->getFinishReason());
            $this->assertSame($finish, $failure->getProviderReason());
            $this->assertSame('req-6', $failure->getRequestId());
            $this->assertSame('OpenAi', $failure->getProviderId());
            $this->assertEquals(new TokenUsage(10, 5, 15), $failure->getReportedUsage());
            $this->assertStringNotContainsString('private', $failure->getMessage());
            $this->assertNull($failure->getPrevious());
            $this->assertTrue($response->closed);
        }
    }

    public function testStreamCutByTheTokenLimitBeforeAnyTextSaysSo(): void
    {
        $response = new ChunkResponse(
            [$this->delta(['role' => 'assistant', 'content' => '']), $this->delta([], 'length'), $this->usage(), "data: [DONE]\n\n"],
            headers: ['content-type' => 'text/event-stream', 'x-request-id' => 'req-7']
        );

        try {
            foreach ($this->chat(new ChunkTransport([$response]))->stream('Hi') as $event) {
                $this->fail('A truncated stream without an answer must not emit a chat event.');
            }
            $this->fail('A truncated stream without an answer must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame('The provider reached the token limit before producing an answer.', $failure->getMessage());
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame(FinishReason::LENGTH, $failure->getFinishReason());
            $this->assertSame('length', $failure->getProviderReason());
            $this->assertSame('req-7', $failure->getRequestId());
            $this->assertSame('OpenAi', $failure->getProviderId());
            $this->assertEquals(new TokenUsage(10, 5, 15), $failure->getReportedUsage());
            $this->assertNull($failure->getPrevious());
            $this->assertTrue($response->closed);
        }
    }

    public function testStreamCutByTheTokenLimitAfterTextReturnsTheAnswer(): void
    {
        $response = new ChunkResponse([$this->delta(['content' => 'partial'], 'length'), "data: [DONE]\n\n"]);
        $events = iterator_to_array($this->chat(new ChunkTransport([$response]))->stream('Hi'), false);
        $this->assertSame([ChatEventType::TEXT_DELTA, ChatEventType::COMPLETED], array_column($events, 'type'));
        $this->assertSame('partial', $events[1]->response->getText());
        $this->assertSame(FinishReason::LENGTH, $events[1]->response->getResult()->getFinishReason());
    }

    public function testErrorBodyIsReadUpToItsLimit(): void
    {
        $error = '{"error":{"code":"model_not_found"}}';
        $response = new ChunkResponse([str_repeat(' ', 40000), str_repeat(' ', 40000), $error], 400);

        try {
            iterator_to_array($this->chat(new ChunkTransport([$response]))->stream('Hi'));
            $this->fail('An unsuccessful status must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_REQUEST, $failure->getKind());
            $this->assertNull($failure->getProviderReason());
            $this->assertSame(2, $response->readCount);
            $this->assertTrue($response->closed);
        }
    }

    public function testUnreadableErrorBodyKeepsTheHttpStatus(): void
    {
        $response = new class () implements StreamingResponseInterface {
            public bool $closed = false;

            #[Override]
            public function getStatusCode(): int
            {
                return 401;
            }

            #[Override]
            public function getHeaderLine(string $name): string
            {
                return strtolower($name) === 'x-request-id' ? 'req-8' : '';
            }

            #[Override]
            public function chunks(): iterable
            {
                yield '{"error":';

                throw new RuntimeException('Streaming transport interrupted.');
            }

            #[Override]
            public function close(): void
            {
                $this->closed = true;
            }
        };

        try {
            iterator_to_array($this->chat(new ChunkTransport([$response]))->stream('Hi'));
            $this->fail('An unsuccessful status must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::AUTHENTICATION, $failure->getKind());
            $this->assertSame(401, $failure->getCode());
            $this->assertSame('req-8', $failure->getRequestId());
            $this->assertTrue($response->closed);
        }
    }

    public function testFilteredStreamWithPartialTextReturnsTheAnswer(): void
    {
        $response = new ChunkResponse([$this->delta(['content' => 'partial'], 'content_filter'), "data: [DONE]\n\n"]);
        $events = iterator_to_array($this->chat(new ChunkTransport([$response]))->stream('Hi'), false);
        $this->assertSame([ChatEventType::TEXT_DELTA, ChatEventType::COMPLETED], array_column($events, 'type'));
        $this->assertSame('partial', $events[1]->response->getText());
        $this->assertSame(FinishReason::CONTENT_FILTER, $events[1]->response->getResult()->getFinishReason());
    }

    public function testStreamingReferenceCostIncludesReasoningOnceAndKeepsMissingUsageUnknown(): void
    {
        $reference = new Pricing('USD', input: 1, output: 2, cachedInput: 1);

        foreach ([false, null, 0, 1000] as $cached) {
            $usageEvent = $cached === false ? '' : 'data: ' . json_encode([
                'choices' => [],
                'usage' => ['prompt_tokens' => 2124, 'completion_tokens' => 241, 'total_tokens' => 2365,
                    ...($cached === null ? [] : ['prompt_tokens_details' => ['cached_tokens' => $cached]]),
                    'completion_tokens_details' => ['reasoning_tokens' => 196]],
            ], JSON_THROW_ON_ERROR) . "\n\n";
            $response = new ChunkResponse([$this->delta(['content' => 'Answer'], 'stop'), $usageEvent . "data: [DONE]\n\n"]);
            $events = iterator_to_array($this->chat(new ChunkTransport([$response]))->stream('Hi'), false);
            $usage = $events[array_key_last($events)]->response->getUsage();

            if ($cached === false) {
                $this->assertNull($usage->getPromptTokens());
                $this->assertNull($usage->getCompletionTokens());
                $this->assertNull($reference->estimate($usage)->amount);
            } else {
                $this->assertSame(241, $usage->getCompletionTokens());
                $this->assertSame($cached, $usage->getCachedTokens());
                $this->assertEqualsWithDelta(0.002606, $reference->estimate($usage)->amount, 1e-12);
            }
            $this->assertTrue($response->closed);
        }
    }

    public function testExplicitCloseStopsPendingToolsAndReleasesResponse(): void
    {
        $response = new ChunkResponse([$this->delta(['content' => 'partial']), $this->delta([], 'stop') . "data: [DONE]\n\n"]);
        $stream = $this->chat(new ChunkTransport([$response]))->stream('Hi');
        $iterator = $stream->getIterator();
        $iterator->rewind();
        $stream->close();
        $this->assertTrue($response->closed);
        $iterator->next();
        $this->assertFalse($iterator->valid());
        $this->assertSame(1, $response->readCount);
    }

    public function testCancellationBeforeToolExecutionDoesNotInvokeCallback(): void
    {
        $response = new ChunkResponse([$this->delta(['tool_calls' => [['index' => 0, 'id' => 'call', 'type' => 'function',
            'function' => ['name' => 'work', 'arguments' => '{}']]]], 'tool_calls') . "data: [DONE]\n\n"]);
        $tool = new Tool('work', 'Work', [], fn (): never => $this->fail('Cancelled tools must not execute.'));
        $stream = $this->chat(new ChunkTransport([$response]))->stream(new ChatRequest(new Conversation(['Work']), tools: new ToolCollection($tool)));

        foreach ($stream as $event) {
            if ($event->type === ChatEventType::TOOL_STARTED) {
                $stream->close();
                break;
            }
        }
        $this->assertTrue($response->closed);
    }

    public function testIncompleteToolArgumentsAreNotExecuted(): void
    {
        $response = new ChunkResponse([$this->delta(['tool_calls' => [['index' => 0, 'id' => 'call', 'type' => 'function',
            'function' => ['name' => 'work', 'arguments' => '{']]]], 'tool_calls') . "data: [DONE]\n\n"]);
        $tool = new Tool('work', 'Work', [], fn (): never => $this->fail('Malformed arguments must not execute.'));
        $stream = $this->chat(new ChunkTransport([$response]))->stream(new ChatRequest(new Conversation(['Work']), tools: new ToolCollection($tool)));

        try {
            iterator_to_array($stream);
            $this->fail('Invalid arguments must fail at turn assembly.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertTrue($response->closed);
        }
    }

    public function testInterruptedStreamNeverRetriesAfterOutput(): void
    {
        $response = new ChunkResponse([$this->delta(['content' => 'visible'])]);
        $transport = new ChunkTransport([$response]);

        try {
            iterator_to_array($this->chat($transport, true)->stream('Hi'));
            $this->fail('Interrupted stream must fail.');
        } catch (ProviderException) {
            $this->assertCount(1, $transport->requests);
            $this->assertTrue($response->closed);
        }
    }

    public function testRetryBeforeEmissionIsAllowed(): void
    {
        $failed = new ChunkResponse([], 503);
        $success = new ChunkResponse([$this->delta(['content' => 'OK'], 'stop') . "data: [DONE]\n\n"]);
        $transport = new ChunkTransport([$failed, $success]);
        $events = iterator_to_array($this->chat($transport, true)->stream('Hi'));
        $this->assertCount(2, $transport->requests);
        $this->assertTrue($failed->closed);
        $this->assertSame(ChatEventType::COMPLETED, $events[1]->type);
    }

    public function testErrorEventBeforeAnyOutputIsRetried(): void
    {
        $failed = new ChunkResponse(["data: {\"error\":{\"message\":\"Overloaded\",\"type\":\"server_error\",\"code\":\"rate_limit_exceeded\"}}\n\n"]);
        $success = new ChunkResponse([$this->delta(['content' => 'OK'], 'stop') . "data: [DONE]\n\n"]);
        $transport = new ChunkTransport([$failed, $success]);
        $sleeps = [];

        $events = $this->events($this->retrying(new OpenAi('key', $this->createStub(ClientInterface::class), streamingTransport: $transport), $sleeps));

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertCount(2, $transport->requests);
        $this->assertSame([500], $sleeps);
        $this->assertTrue($failed->closed);
    }

    public function testErrorEventAfterOutputIsNotRetried(): void
    {
        $response = new ChunkResponse([$this->delta(['content' => 'visible']), "data: {\"error\":{\"code\":\"rate_limit_exceeded\"}}\n\n"]);
        $transport = new ChunkTransport([$response, new ChunkResponse([$this->delta(['content' => 'OK'], 'stop') . "data: [DONE]\n\n"])]);
        $sleeps = [];
        $types = [];

        try {
            foreach ($this->retrying(new OpenAi('key', $this->createStub(ClientInterface::class), streamingTransport: $transport), $sleeps)->stream($this->request(), new StreamControl()) as $event) {
                $types[] = $event->type;
            }
            $this->fail('An error event after text must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::RATE_LIMIT, $failure->getKind());
            $this->assertSame([ProviderStreamEventType::TEXT_DELTA], $types);
            $this->assertCount(1, $transport->requests);
            $this->assertSame([], $sleeps);
            $this->assertTrue($response->closed);
        }
    }

    public function testCurlTransportWithoutTheExtensionIsAConfigurationErrorThatIsNotRetried(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $transport = new readonly class () extends CurlStreamingTransport {
            #[Override]
            protected function isAvailable(): bool
            {
                return false;
            }
        };
        $sleeps = [];
        $provider = $this->retrying(new OpenAi('key', $client, streamingTransport: $transport), $sleeps);

        try {
            $this->events($provider);
            $this->fail('A transport that cannot work must fail.');
        } catch (LogicException $failure) {
            $this->assertSame('The cURL extension is required for progressive HTTP streaming.', $failure->getMessage());
            $this->assertSame([], $sleeps);
        }
    }

    public function testAnswerInOnePieceIsRetriedWhenProgressiveDeliveryIsUnavailable(): void
    {
        $responses = [
            new Response('{"error":{"code":"overloaded"}}', 503),
            new Response('{"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}'),
        ];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRequest')->willReturnCallback(
            static function () use (&$responses): Response {
                return array_shift($responses);
            },
        );
        $sleeps = [];

        $events = $this->events($this->retrying($this->withoutProgressiveDelivery($client), $sleeps));

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame('Answer', $events[0]->text);
        $this->assertSame([500], $sleeps);
    }

    public function testJsonAnswerToAStreamRequestIsRetriedWhenItsBodyIsInterrupted(): void
    {
        $interrupted = new class () implements StreamingResponseInterface {
            public bool $closed = false;

            #[Override]
            public function getStatusCode(): int
            {
                return 200;
            }

            #[Override]
            public function getHeaderLine(string $name): string
            {
                return strtolower($name) === 'content-type' ? 'application/json' : '';
            }

            #[Override]
            public function chunks(): iterable
            {
                yield '{"choi';

                throw new RuntimeException('Streaming transport interrupted.');
            }

            #[Override]
            public function close(): void
            {
                $this->closed = true;
            }
        };
        $complete = new ChunkResponse(
            ['{"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}'],
            headers: ['content-type' => 'application/json; charset=utf-8'],
        );
        $transport = new ChunkTransport([$interrupted, $complete]);
        $sleeps = [];

        $events = $this->events($this->retrying(new OpenAi('key', $this->createStub(ClientInterface::class), streamingTransport: $transport), $sleeps));

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame('Answer', $events[0]->text);
        $this->assertCount(2, $transport->requests);
        $this->assertSame([500], $sleeps);
        $this->assertTrue($interrupted->closed);
        $this->assertTrue($complete->closed);
    }

    public function testStreamingGuardRejectsFinalResponseWithoutReplayingText(): void
    {
        $response = new ChunkResponse([$this->delta(['content' => 'visible'], 'stop') . $this->usage() . "data: [DONE]\n\n"]);
        $collector = new UsageCollector();
        $chat = new StreamingGuardChat(
            new StreamingChatUsage($this->chat(new ChunkTransport([$response])), $collector),
            static function (): void {
                throw new RuntimeException('Rejected');
            }
        );
        $types = [];

        try {
            foreach ($chat->stream('Hi') as $event) {
                $types[] = $event->type;
            }
            $this->fail('Guard must reject.');
        } catch (GuardException) {
            $this->assertSame([ChatEventType::TEXT_DELTA], $types);
            $this->assertSame(15, $collector->snapshot()->get('total', 'token')->getValue());
            $this->assertTrue($response->closed);
        }
    }

    public function testStreamAnswersInOnePieceWhenProgressiveDeliveryIsUnavailable(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): Response {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertFalse($body['stream']);
                $this->assertArrayNotHasKey('stream_options', $body);
                $this->assertSame('', $request->getHeaderLine('Accept'));

                return new Response(
                    '{"model":"actual","choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}],"usage":{"prompt_tokens":2,"completion_tokens":1,"total_tokens":3}}',
                    headers: ['x-request-id' => 'req-9'],
                );
            },
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with(
            'Streaming unavailable; the answer was delivered in one piece.',
            ['provider' => 'OpenAi', 'model' => 'model'],
        );
        $provider = $this->withoutProgressiveDelivery($client, $logger);

        $events = iterator_to_array($provider->stream(new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hi']))), new StreamControl()), false);

        $this->assertSame([ProviderStreamEventType::TEXT_DELTA, ProviderStreamEventType::TURN_COMPLETED], array_column($events, 'type'));
        $this->assertSame('Answer', $events[0]->text);
        $this->assertSame('Answer', (string) $events[1]->result->getMessage()->getContent());
        $this->assertSame(3, $events[1]->result->getUsage()->getTotalTokens());
        $this->assertSame('req-9', $events[1]->result->getRequestId());
        $this->assertSame('OpenAi', $events[1]->result->getProviderId());
    }

    public function testChatStreamsAnAnswerDeliveredInOnePiece(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturn(
            new Response('{"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}'),
        );
        $chat = new StreamingChat($this->withoutProgressiveDelivery($client), new Model('model'));

        $events = iterator_to_array($chat->stream('Hi'), false);

        $this->assertSame([ChatEventType::TEXT_DELTA, ChatEventType::COMPLETED], array_column($events, 'type'));
        $this->assertSame('Answer', $events[1]->response->getText());
    }

    public function testGivenTransportStreamsWhenProgressiveDeliveryIsUnavailable(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $response = new ChunkResponse([$this->delta(['content' => 'Hel']), $this->delta(['content' => 'lo'], 'stop'), "data: [DONE]\n\n"]);
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->never())->method('info');
        $chat = new StreamingChat($this->withoutProgressiveDelivery($client, $logger, new ChunkTransport([$response])), new Model('model'));

        $events = iterator_to_array($chat->stream('Hi'), false);

        $this->assertSame([ChatEventType::TEXT_DELTA, ChatEventType::TEXT_DELTA, ChatEventType::COMPLETED], array_column($events, 'type'));
    }

    public function testJsonAnswerToAStreamRequestIsLogged(): void
    {
        $response = new ChunkResponse(
            ['{"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}'],
            headers: ['content-type' => 'application/json'],
        );
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('info')->with(
            'Streaming unavailable; the answer was delivered in one piece.',
            ['provider' => 'OpenAi', 'model' => 'model'],
        );
        $provider = new OpenAi('key', $this->createStub(ClientInterface::class), logger: $logger, streamingTransport: new ChunkTransport([$response]));

        $events = iterator_to_array((new StreamingChat($provider, new Model('model')))->stream('Hi'), false);

        $this->assertSame([ChatEventType::TEXT_DELTA, ChatEventType::COMPLETED], array_column($events, 'type'));
        $this->assertSame('Answer', $events[0]->text);
    }

    /** An OpenAi provider on a host without the cURL extension. */
    private function withoutProgressiveDelivery(ClientInterface $client, ?LoggerInterface $logger = null, ?StreamingTransportInterface $transport = null): OpenAi
    {
        return new readonly class ('key', $client, logger: $logger, streamingTransport: $transport) extends OpenAi {
            #[Override]
            protected function supportsProgressiveDelivery(): bool
            {
                return false;
            }
        };
    }

    /** @param list<int> $sleeps Receives the delays of the retries, in milliseconds, instead of waiting. */
    private function retrying(OpenAi $provider, array &$sleeps): RetryStreamingProvider
    {
        return new RetryStreamingProvider($provider, new RetryPolicy(), new RetryRunner(static function (int $milliseconds) use (&$sleeps): void {
            $sleeps[] = $milliseconds;
        }));
    }

    private function request(): ProviderChatRequest
    {
        return new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hi'])));
    }

    /** @return list<ProviderStreamEvent> */
    private function events(RetryStreamingProvider $provider): array
    {
        return iterator_to_array($provider->stream($this->request(), new StreamControl()), false);
    }

    private function chat(ChunkTransport $transport, bool $retry = false): StreamingChat
    {
        $provider = new OpenAi('key', $this->createStub(ClientInterface::class), streamingTransport: $transport);

        return new StreamingChat($retry ? new RetryStreamingProvider($provider, new RetryPolicy(initialDelayMs: 0)) : $provider, new Model('model'));
    }

    private function delta(array $delta, ?string $finish = null): string
    {
        return 'data: ' . json_encode(['choices' => [['index' => 0, 'delta' => (object) $delta, 'finish_reason' => $finish]]], JSON_THROW_ON_ERROR) . "\n\n";
    }

    private function usage(): string
    {
        return "data: {\"choices\":[],\"service_tier\":\"flex\",\"usage\":{\"prompt_tokens\":10,\"completion_tokens\":5,\"total_tokens\":15}}\n\n";
    }
}
