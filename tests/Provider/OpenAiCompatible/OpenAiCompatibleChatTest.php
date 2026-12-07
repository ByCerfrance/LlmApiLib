<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\OpenAiCompatible;

use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\ChatResponse;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\SystemMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use ByCerfrance\LlmApiLib\Chat\ServiceTier;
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
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\Generic;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Tool\InvocationRegistry;
use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolErrorPolicy;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

#[CoversClass(Chat::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(NullResponseNormalizer::class)]
#[CoversClass(ChatRequest::class)]
#[CoversClass(ChatResponse::class)]
#[CoversClass(Conversation::class)]
#[CoversClass(Model::class)]
#[CoversClass(ChatResult::class)]
#[UsesClass(AbstractOpenAiCompatible::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(ChatPayload::class)]
#[UsesClass(ModelChatBuilder::class)]
#[UsesClass(ChatContentBuilder::class)]
#[UsesClass(ParameterPolicy::class)]
#[UsesClass(Capability::class)]
#[CoversClass(ProviderChatRequest::class)]
#[CoversClass(TokenUsage::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(BuildContext::class)]
#[UsesClass(FinishReason::class)]
#[UsesClass(ReasoningEffort::class)]
#[UsesClass(ServiceTier::class)]
#[UsesClass(Message::class)]
#[UsesClass(PayloadBuilder::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(SystemMessage::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(InvocationRegistry::class)]
#[UsesClass(JsonSchemaArgumentsValidator::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolErrorPolicy::class)]
#[UsesClass(ToolExecutor::class)]
#[UsesClass(JsonTransport::class)]
#[UsesClass(Generic::class)]
class OpenAiCompatibleChatTest extends TestCase
{
    public function testTwoExchangesAndIndependentBranchPreserveSystemAndOptions(): void
    {
        $requests = [];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(3))->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$requests): ResponseInterface {
                $this->assertSame('POST', $request->getMethod());
                $this->assertSame('https://example.test/chat', (string) $request->getUri());
                $this->assertSame('Bearer test-key', $request->getHeaderLine('Authorization'));
                $this->assertSame('application/json', $request->getHeaderLine('Content-Type'));
                $requests[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return $this->response('Answer ' . count($requests));
            },
        );
        $provider = new Generic('https://example.test/chat', 'test-key', $client, id: 'primary');
        $chat = new Chat($provider, new Model('requested-model'));
        $request = new ChatRequest(
            new Conversation([new SystemMessage('Reply in French.'), 'Explain crop rotation.']),
            maxTokens: 250,
            temperature: 0,
            topP: 0,
        );
        $first = $chat->chat($request);
        $second = $chat->chat($request->withConversation($first->toConversation()->withNewMessage('Give an example.')));
        $branch = $chat->chat($request->withConversation($first->toConversation()->withNewMessage('Summarize instead.')));

        $this->assertCount(2, $request->getConversation());
        $this->assertCount(3, $first->toConversation());
        $this->assertCount(5, $second->toConversation());
        $this->assertCount(5, $branch->toConversation());
        $this->assertSame(['system', 'user', 'assistant', 'user'], array_column($requests[1]['messages'], 'role'));
        $this->assertSame(['Reply in French.', 'Explain crop rotation.', 'Answer 1', 'Give an example.'], array_column($requests[1]['messages'], 'content'));
        $this->assertSame('Summarize instead.', $requests[2]['messages'][3]['content']);
        $this->assertSame('Answer 1', $requests[2]['messages'][2]['content']);

        foreach ($requests as $payload) {
            $this->assertSame('requested-model', $payload['model']);
            $this->assertSame(250, $payload['max_completion_tokens']);
            $this->assertSame(0, $payload['temperature']);
            $this->assertSame(0, $payload['top_p']);
            $this->assertFalse($payload['stream']);
        }
        $this->assertSame('primary', $provider->getId());
        $this->assertSame('primary', $first->getResult()->getProviderId());
        $this->assertSame('actual-model', $first->getResult()->getModelName());
        $this->assertSame('req-test', $first->getResult()->getRequestId());
        $this->assertSame(FinishReason::STOP, $first->getResult()->getFinishReason());
        $this->assertSame(10, $first->getUsage()->getPromptTokens());
        $this->assertSame(4, $first->getUsage()->getCompletionTokens());
        $this->assertSame(14, $first->getUsage()->getTotalTokens());
        $this->assertSame(0, $first->getUsage()->getCachedTokens());
        $this->assertSame(14, $second->getUsage()->getTotalTokens());
        $this->assertSame(14, $first->getUsage()->getTotalTokens());
    }

    public function testResetOmitsSettingsWithoutMutatingOriginal(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertArrayNotHasKey('temperature', $body);
                $this->assertArrayNotHasKey('top_p', $body);
                $this->assertArrayNotHasKey('max_completion_tokens', $body);
                $this->assertArrayNotHasKey('reasoning_effort', $body);

                return $this->response();
            },
        );
        $original = new ChatRequest(new Conversation(['Hi']), maxTokens: 100, temperature: 1, topP: 1);
        $reset = $original->withTemperature(null)->withTopP(null)->withMaxTokens(null);
        (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat($reset);
        $this->assertSame(1, $original->getTemperature());
        $this->assertSame(1, $original->getTopP());
        $this->assertSame(100, $original->getMaxTokens());
    }

    public function testRequestOverridesDefaultsAndResetInheritsDefaults(): void
    {
        $payloads = [];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use (&$payloads): ResponseInterface {
                $payloads[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return $this->response();
            },
        );
        $chat = new Chat(
            new Generic('https://example.test/chat', 'key', $client),
            new Model('model'),
            maxTokens: 500,
            temperature: 0.8,
            topP: 0.9,
            reasoningEffort: ReasoningEffort::HIGH,
        );
        $request = new ChatRequest(new Conversation(['Hi']), temperature: 0, topP: 0, reasoningEffort: ReasoningEffort::NONE);
        $chat->chat($request);
        $chat->chat($request->withTemperature(null)->withTopP(null)->withReasoningEffort(null));
        $this->assertSame(0, $payloads[0]['temperature']);
        $this->assertSame(0, $payloads[0]['top_p']);
        $this->assertSame(500, $payloads[0]['max_completion_tokens']);
        $this->assertSame('none', $payloads[0]['reasoning_effort']);
        $this->assertSame(0.8, $payloads[1]['temperature']);
        $this->assertSame(0.9, $payloads[1]['top_p']);
        $this->assertSame('high', $payloads[1]['reasoning_effort']);
    }

    public function testStringRequestAndUnknownUsage(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame([['content' => 'Hi', 'role' => 'user']], $body['messages']);

                return new Response('{"choices":[{"message":{"role":"assistant","content":"Hello"}}]}');
            },
        );
        $response = (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');
        $this->assertCount(2, $response->toConversation());
        $this->assertNull($response->getUsage()->getPromptTokens());
        $this->assertNull($response->getUsage()->getCompletionTokens());
        $this->assertNull($response->getUsage()->getTotalTokens());
        $this->assertNull($response->getUsage()->getCachedTokens());
        $this->assertNull($response->getResult()->getModelName());
        $this->assertNull($response->getResult()->getRequestId());
        $this->assertNull($response->getResult()->getFinishReason());
        $this->assertNull($response->getResult()->getServiceTier());
    }

    /** @return iterable<string, array{mixed, ServiceTier|null}> */
    public static function reportedServiceTiers(): iterable
    {
        yield 'flex' => ['flex', ServiceTier::FLEX];
        yield 'default' => ['default', ServiceTier::DEFAULT];
        yield 'unknown' => ['scale', null];
        yield 'invalid' => [42, null];
    }

    #[DataProvider('reportedServiceTiers')]
    public function testReportedServiceTierIsExposed(mixed $reported, ?ServiceTier $expected): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(json_encode([
            'service_tier' => $reported, 'choices' => [['message' => ['role' => 'assistant', 'content' => 'Hello']]],
        ], JSON_THROW_ON_ERROR)));
        $response = (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');
        $this->assertSame($expected, $response->getResult()->getServiceTier());
    }

    /** @return iterable<string, array{string, int}> */
    public static function invalidResponses(): iterable
    {
        yield 'HTTP failure' => ['{"error":"secret body"}', 429];
        yield 'invalid JSON' => ['not JSON', 200];
        yield 'scalar JSON' => ['true', 200];
        yield 'missing choices' => ['{}', 200];
        yield 'empty choices' => ['{"choices":[]}', 200];
        yield 'invalid content' => ['{"choices":[{"message":{"role":"assistant","content":42}}]}', 200];
        yield 'unexpected tool call' => ['{"choices":[{"message":{"role":"assistant","content":"text","tool_calls":[{}]}}]}', 200];
        yield 'negative tokens' => ['{"choices":[{"message":{"role":"assistant","content":"Hi"}}],"usage":{"prompt_tokens":-1}}', 200];
        yield 'invalid usage' => ['{"choices":[{"message":{"role":"assistant","content":"Hi"}}],"usage":"bad"}', 200];
    }

    #[DataProvider('invalidResponses')]
    public function testProviderFailuresDoNotBecomeSuccessfulResponses(string $body, int $status): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturn(new Response($body, $status));
        $this->expectException(RuntimeException::class);
        (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');
    }

    public function testReservedModelCannotBeOverriddenByExtensions(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $this->expectException(InvalidArgumentException::class);
        new Generic('https://example.test/chat', 'key', $client, extraBody: ['model' => 'other-model']);
    }

    public function testConfiguredOptionCannotBeOverriddenByExtensions(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $chat = new Chat(new Generic('https://example.test/chat', 'key', $client, extraBody: ['temperature' => 1]), new Model('model'));
        $this->expectException(InvalidArgumentException::class);
        $chat->chat(new ChatRequest(new Conversation(['Hi']), temperature: 0));
    }

    public function testEmptyConversationIsRejectedBeforeHttp(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $this->expectException(InvalidArgumentException::class);
        (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat(new ChatRequest(new Conversation()));
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidExtensions(): iterable
    {
        yield 'negative temperature' => [['temperature' => -1]];
        yield 'string temperature' => [['temperature' => 'warm']];
        yield 'invalid top p' => [['top_p' => 2]];
        yield 'invalid maximum' => [['max_completion_tokens' => 0]];
        yield 'model override' => [['model' => 'other']];
        yield 'history override' => [['messages' => []]];
        yield 'streaming' => [['stream' => true]];
        yield 'multiple choices' => [['n' => 2]];
    }

    #[DataProvider('invalidExtensions')]
    public function testExtensionsCannotBypassValidation(array $extraBody): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $this->expectException(InvalidArgumentException::class);
        (new Chat(new Generic('https://example.test/chat', 'key', $client, extraBody: $extraBody), new Model('model')))->chat('Hi');
    }

    public function testValidExtensionPreservesNestedFields(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(0, $body['temperature']);
                $this->assertSame(['temperature' => 'application metadata'], $body['metadata']);

                return $this->response();
            },
        );
        $provider = new Generic('https://example.test/chat', 'key', $client, extraBody: ['temperature' => 0, 'metadata' => ['temperature' => 'application metadata']]);
        (new Chat($provider, new Model('model')))->chat('Hi');
    }

    public function testTransportFailurePreservesCauseWithoutExposingItsMessage(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $failure = new class ('sensitive transport details') extends RuntimeException implements NetworkExceptionInterface {
            #[\Override]
            public function getRequest(): RequestInterface
            {
                return new \Berlioz\Http\Message\Request('POST', 'https://example.test/chat');
            }
        };
        $client->expects($this->once())->method('sendRequest')->willThrowException($failure);

        $exception = null;

        try {
            (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');
        } catch (RuntimeException $caught) {
            $exception = $caught;
        }

        $this->assertInstanceOf(ProviderException::class, $exception);
        $this->assertSame($failure, $exception->getPrevious());
        $this->assertStringNotContainsString('sensitive', $exception->getMessage());
    }

    public function testHttpFailureDoesNotExposeResponseBody(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturn(new Response('private provider details', 401, headers: ['x-request-id' => 'req-1']));

        try {
            (new Chat(new Generic('https://example.test/chat', 'key', $client, id: 'custom'), new Model('model')))->chat('Hi');
            $this->fail('An HTTP failure must not produce a response.');
        } catch (ProviderException $exception) {
            $this->assertSame(FailureKind::AUTHENTICATION, $exception->getKind());
            $this->assertSame(401, $exception->getCode());
            $this->assertSame('req-1', $exception->getRequestId());
            $this->assertSame('custom', $exception->getProviderId());
            $this->assertStringNotContainsString('private', $exception->getMessage());
        }
    }

    public function testMalformedResponseIsNormalized(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturn(new Response('{', headers: ['x-kong-request-id' => 'req-ovh']));

        try {
            (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');
            $this->fail('Malformed JSON must fail.');
        } catch (ProviderException $exception) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $exception->getKind());
            $this->assertSame('req-ovh', $exception->getRequestId());
            $this->assertNotNull($exception->getPrevious());
        }
    }

    public function testNonObjectResponseKeepsTheRequestId(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response('"text"', headers: ['mistral-correlation-id' => 'req-mistral']));

        try {
            (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');
            $this->fail('A JSON scalar must fail.');
        } catch (ProviderException $exception) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $exception->getKind());
            $this->assertSame('req-mistral', $exception->getRequestId());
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
        $body = '{"choices":[{"message":{"role":"assistant","content":"Answer"},"finish_reason":"stop"}]}';
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnOnConsecutiveCalls(
            new Response($body, headers: [$header => 'req-answer']),
            new Response('{}', 500, headers: [$header => 'req-failure']),
        );
        $chat = new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model'));

        $this->assertSame('req-answer', $chat->chat('Hi')->getResult()->getRequestId());

        try {
            $chat->chat('Hi');
            $this->fail('An HTTP failure must not produce a response.');
        } catch (ProviderException $exception) {
            $this->assertSame('req-failure', $exception->getRequestId());
        }
    }

    public static function refusedCompletions(): iterable
    {
        yield 'structured refusal' => [['refusal' => 'private refusal text'], 'stop', true];
        yield 'filtered choice' => [[], 'content_filter', true];
        yield 'no reported usage' => [['refusal' => 'private refusal text'], null, false];
    }

    #[DataProvider('refusedCompletions')]
    public function testRefusalWithoutAnAnswerCarriesSafeMetadata(array $fields, ?string $finish, bool $hasUsage): void
    {
        $data = ['choices' => [['message' => ['role' => 'assistant', 'content' => null, ...$fields], 'finish_reason' => $finish]]];

        if ($hasUsage) {
            $data['usage'] = ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15,
                'prompt_tokens_details' => ['cached_tokens' => 0]];
        }
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(json_encode($data, JSON_THROW_ON_ERROR), headers: ['x-request-id' => 'req-6']));

        try {
            (new Chat(new Generic('https://example.test/chat', 'key', $client, id: 'custom'), new Model('model')))->chat('Hi');
            $this->fail('A refusal without an answer must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::CONTENT_REFUSED, $failure->getKind());
            $this->assertSame(FinishReason::CONTENT_FILTER, $failure->getFinishReason());
            $this->assertSame($finish, $failure->getProviderReason());
            $this->assertSame('req-6', $failure->getRequestId());
            $this->assertSame('custom', $failure->getProviderId());
            $this->assertStringNotContainsString('private', $failure->getMessage());
            $this->assertNull($failure->getPrevious());

            if ($hasUsage) {
                $this->assertEquals(new TokenUsage(10, 5, 15, 0), $failure->getReportedUsage());
            } else {
                $this->assertNull($failure->getReportedUsage());
            }
        }
    }

    /** @return iterable<string, array{string|null, bool}> */
    public static function truncatedCompletions(): iterable
    {
        yield 'no content' => [null, true];
        yield 'empty content' => ['', true];
        yield 'no reported usage' => [null, false];
    }

    #[DataProvider('truncatedCompletions')]
    public function testEmptyAnswerCutByTheTokenLimitSaysSo(?string $content, bool $hasUsage): void
    {
        $data = ['choices' => [['message' => ['role' => 'assistant', 'content' => $content], 'finish_reason' => 'length']]];

        if ($hasUsage) {
            $data['usage'] = ['prompt_tokens' => 10, 'completion_tokens' => 5, 'total_tokens' => 15];
        }
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(json_encode($data, JSON_THROW_ON_ERROR), headers: ['x-request-id' => 'req-7']));

        try {
            (new Chat(new Generic('https://example.test/chat', 'key', $client, id: 'custom'), new Model('model')))->chat('Hi');
            $this->fail('An empty answer cut by the token limit must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame('The provider reached the token limit before producing an answer.', $failure->getMessage());
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame(FinishReason::LENGTH, $failure->getFinishReason());
            $this->assertSame('length', $failure->getProviderReason());
            $this->assertSame('req-7', $failure->getRequestId());
            $this->assertSame('custom', $failure->getProviderId());
            $this->assertNull($failure->getPrevious());

            if ($hasUsage) {
                $this->assertEquals(new TokenUsage(10, 5, 15), $failure->getReportedUsage());
            } else {
                $this->assertNull($failure->getReportedUsage());
            }
        }
    }

    public function testPartialAnswerCutByTheTokenLimitIsReturned(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response('{"choices":[{"message":{"role":"assistant","content":"Partial"},"finish_reason":"length"}]}'));

        $response = (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');

        $this->assertSame('Partial', $response->getText());
        $this->assertSame(FinishReason::LENGTH, $response->getResult()->getFinishReason());
    }

    public function testEmptyAnswerWithAnotherFinishReasonIsReturned(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response('{"choices":[{"message":{"role":"assistant","content":""},"finish_reason":"stop"}]}'));

        $result = (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi')->getResult();

        $this->assertSame('', (string) $result->getMessage()->getContent());
        $this->assertSame(FinishReason::STOP, $result->getFinishReason());
    }

    public function testNullContentWithoutARefusalSignalRemainsInvalid(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response('{"choices":[{"message":{"role":"assistant","content":null,"refusal":null},"finish_reason":"stop"}]}'));

        try {
            (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('model')))->chat('Hi');
            $this->fail('A choice without text, tool calls or a refusal signal is invalid.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
        }
    }

    private function response(string $text = 'Hello'): ResponseInterface
    {
        return new Response(
            json_encode([
                'model' => 'actual-model',
                'choices' => [['message' => ['role' => 'assistant', 'content' => $text], 'finish_reason' => 'stop']],
                'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 4, 'total_tokens' => 14, 'prompt_tokens_details' => ['cached_tokens' => 0]],
            ], JSON_THROW_ON_ERROR),
            headers: ['x-request-id' => 'req-test'],
        );
    }
}
