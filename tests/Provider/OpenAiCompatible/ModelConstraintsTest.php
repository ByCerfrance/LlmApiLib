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
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use ByCerfrance\LlmApiLib\Chat\ResponseFormat\JsonObjectFormat;
use ByCerfrance\LlmApiLib\Chat\ResponseFormat\JsonSchemaFormat;
use ByCerfrance\LlmApiLib\Chat\ServiceTier;
use ByCerfrance\LlmApiLib\Content\ArrayContent;
use ByCerfrance\LlmApiLib\Content\DocumentUrlContent;
use ByCerfrance\LlmApiLib\Content\ImageUrlContent;
use ByCerfrance\LlmApiLib\Content\InputAudioContent;
use ByCerfrance\LlmApiLib\Content\RawJsonContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Content\TextFormat;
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
use ByCerfrance\LlmApiLib\Provider\FailoverProvider;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\ModelProvider;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\Generic;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Tool\InvocationRegistry;
use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\ToolErrorPolicy;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(ChatRequest::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(NullResponseNormalizer::class)]
#[CoversClass(ModelChatBuilder::class)]
#[CoversClass(ChatContentBuilder::class)]
#[UsesClass(Chat::class)]
#[UsesClass(ChatResponse::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(Model::class)]
#[UsesClass(Capability::class)]
#[UsesClass(ParameterPolicy::class)]
#[UsesClass(AbstractOpenAiCompatible::class)]
#[UsesClass(Generic::class)]
#[UsesClass(ProviderChatRequest::class)]
#[UsesClass(ChatResult::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(PayloadBuilder::class)]
#[UsesClass(BuildContext::class)]
#[UsesClass(ChatPayload::class)]
#[UsesClass(Message::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(FinishReason::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(RawJsonContent::class)]
#[UsesClass(TextFormat::class)]
#[UsesClass(ArrayContent::class)]
#[UsesClass(ImageUrlContent::class)]
#[UsesClass(DocumentUrlContent::class)]
#[UsesClass(InputAudioContent::class)]
#[UsesClass(JsonSchemaFormat::class)]
#[UsesClass(JsonObjectFormat::class)]
#[UsesClass(ReasoningEffort::class)]
#[UsesClass(ServiceTier::class)]
#[UsesClass(InvocationRegistry::class)]
#[UsesClass(JsonSchemaArgumentsValidator::class)]
#[UsesClass(ToolErrorPolicy::class)]
#[UsesClass(ToolExecutor::class)]
#[UsesClass(JsonTransport::class)]
#[UsesClass(FailoverProvider::class)]
#[UsesClass(ModelProvider::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(FailureKind::class)]
class ModelConstraintsTest extends TestCase
{
    public function testRawJsonAndFormattedTextUseOrdinaryTextWireParts(): void
    {
        $json = ' { "amount": 1.2300, "label": "A  B" } ';
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($json): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                self::assertSame([
                    ['type' => 'text', 'text' => '## Instructions'],
                    ['type' => 'text', 'text' => $json],
                ], $body['messages'][0]['content']);

                return $this->response();
            },
        );
        (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('text', [Capability::TEXT])))->chat(
            new ChatRequest(new Conversation([new UserMessage(new ArrayContent(
                new TextContent('## Instructions', format: TextFormat::MARKDOWN),
                new RawJsonContent($json),
            ))])),
        );
    }

    public function testMultimodalInputsAndStructuredOptionsSurviveContinuation(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(2))->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(['text', 'image_url', 'input_audio', 'document_url'], array_column($body['messages'][0]['content'], 'type'));
                $this->assertSame('json_schema', $body['response_format']['type']);
                $this->assertTrue($body['response_format']['json_schema']['strict']);
                $this->assertSame('high', $body['reasoning_effort']);
                $this->assertSame('flex', $body['service_tier']);
                $this->assertSame(0, $body['seed']);

                return $this->response();
            },
        );
        $model = new Model('custom', capabilities: [Capability::TEXT, Capability::VISION, Capability::AUDIO, Capability::DOCUMENT, Capability::JSON_SCHEMA, Capability::REASONING]);
        $chat = new Chat(new Generic('https://example.test/chat', 'key', $client), $model);
        $request = new ChatRequest(new Conversation([new UserMessage(new ArrayContent(
            'Analyze these inputs.',
            new ImageUrlContent('https://example.test/image.png'),
            new InputAudioContent('YXVkaW8=', 'wav'),
            new DocumentUrlContent('https://example.test/document.pdf'),
        ))]));
        $configured = $request
            ->withResponseFormat(new JsonSchemaFormat('answer', ['type' => 'object'], strict: true))
            ->withReasoningEffort(ReasoningEffort::HIGH)
            ->withServiceTier(ServiceTier::FLEX)
            ->withSeed(0);
        $first = $chat->chat($configured);
        $chat->chat($configured->withConversation($first->toConversation()->withNewMessage('Continue.')));
        $this->assertNull($request->getResponseFormat());
        $this->assertNull($request->getReasoningEffort());
        $this->assertNull($request->getServiceTier());
        $this->assertNull($request->getSeed());
    }

    public function testKnownMissingVisionIsRejectedBeforeHttp(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $chat = new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('text-only', capabilities: [Capability::TEXT]));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('vision');
        $chat->chat(new ChatRequest(new Conversation([new UserMessage(new ImageUrlContent('https://example.test/image.png'))])));
    }

    public function testUnknownCapabilitiesAllowSingleImageContentAsAPartList(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('image_url', $body['messages'][0]['content'][0]['type']);

                return $this->response();
            },
        );
        (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('unknown')))->chat(
            new ChatRequest(new Conversation([new UserMessage(new ImageUrlContent('https://example.test/image.png'))])),
        );
    }

    public function testUnsupportedSamplingInjectedThroughExtensionsIsRejected(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $chat = new Chat(new Generic('https://example.test/chat', 'key', $client, extraBody: ['temperature' => 0]), new Model('fixed', tunable: false));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('temperature');
        $chat->chat('Hi');
    }

    public function testPermissivePolicyReportsOmissionsWithoutTouchingSchema(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('debug');
        $logger->expects($this->exactly(2))->method('warning')->with(
            'Unsupported generation parameter omitted.',
            $this->callback(static fn (array $context): bool => $context['model'] === 'fixed'
                && in_array($context['parameter'], ['temperature', 'response_format.json_schema.strict'], true)),
        );
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertArrayNotHasKey('temperature', $body);
                $this->assertArrayNotHasKey('strict', $body['response_format']['json_schema']);
                $this->assertSame(['type' => 'number'], $body['response_format']['json_schema']['schema']['properties']['temperature']);

                return $this->response();
            },
        );
        $provider = new Generic('https://example.test/chat', 'key', $client, logger: $logger, parameterPolicy: ParameterPolicy::OMIT_UNSUPPORTED);
        $model = new Model('fixed', tunable: false, unsupportedParameters: ['response_format.json_schema.strict']);
        (new Chat($provider, $model))->chat(new ChatRequest(
            new Conversation(['Hi']),
            temperature: 0,
            responseFormat: new JsonSchemaFormat('answer', ['type' => 'object', 'properties' => ['temperature' => ['type' => 'number']]], strict: true)
        ));
    }

    /** @return iterable<string, array{Model}> */
    public static function serviceTierConstraints(): iterable
    {
        yield 'unsupported' => [new Model('no-tier', unsupportedParameters: ['service_tier'])];
        yield 'disallowed value' => [new Model('default-tier', parameterValues: ['service_tier' => ['default']])];
    }

    #[DataProvider('serviceTierConstraints')]
    public function testUnsupportedServiceTierIsOmittedEvenWhenStrict(Model $model): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Unsupported generation parameter omitted.',
            ['parameter' => 'service_tier', 'model' => $model->getName()]
        );
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $this->assertArrayNotHasKey('service_tier', json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));

                return $this->response();
            },
        );
        $provider = new Generic('https://example.test/chat', 'key', $client, logger: $logger);
        (new Chat($provider, $model))->chat(new ChatRequest(new Conversation(['Hi']), serviceTier: ServiceTier::FLEX));
    }

    public function testServiceTierOmissionIsScopedToTheFailoverRoute(): void
    {
        $bodies = [];
        $responses = [new Response('{}', 503), new Response('{}', 503), $this->response()];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(3))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use (&$bodies, &$responses): ResponseInterface {
                $bodies[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

                return array_shift($responses);
            },
        );
        $route = static fn (string $id, Model $model): ModelProvider => new ModelProvider(new Generic('https://example.test/chat', 'key', $client, id: $id), $model);
        $first = new Model('with-tier');
        $failover = new FailoverProvider(
            $route('first', $first),
            $route('second', new Model('no-tier', unsupportedParameters: ['service_tier'])),
            $route('third', new Model('with-tier-too'))
        );
        (new Chat($failover, $first))->chat(new ChatRequest(new Conversation(['Hi']), serviceTier: ServiceTier::FLEX));
        $this->assertSame(['with-tier', 'no-tier', 'with-tier-too'], array_column($bodies, 'model'));
        $this->assertSame('flex', $bodies[0]['service_tier']);
        $this->assertArrayNotHasKey('service_tier', $bodies[1]);
        $this->assertSame('flex', $bodies[2]['service_tier']);
    }

    public function testAllowedServiceTierIsKept(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $this->assertSame('flex', json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)['service_tier']);

                return $this->response();
            },
        );
        $model = new Model('flex-tier', parameterValues: ['service_tier' => ['flex']]);
        (new Chat(new Generic('https://example.test/chat', 'key', $client), $model))->chat(new ChatRequest(new Conversation(['Hi']), serviceTier: ServiceTier::FLEX));
    }

    public function testOutputLimitIsCheckedAfterExtensions(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $chat = new Chat(new Generic('https://example.test/chat', 'key', $client, extraBody: ['max_completion_tokens' => 200]), new Model('small', maxOutputTokens: 100));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('100-token limit');
        $chat->chat('Hi');
    }

    public function testUnsupportedAllowedParameterValueIsNotDowngraded(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $model = new Model('high-only', parameterValues: ['reasoning_effort' => ['high']]);
        $this->expectException(InvalidArgumentException::class);
        (new Chat(new Generic('https://example.test/chat', 'key', $client), $model))->chat(new ChatRequest(new Conversation(['Hi']), reasoningEffort: ReasoningEffort::LOW));
    }

    public function testFormatCapabilityCannotBeBypassedThroughExtensions(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $provider = new Generic('https://example.test/chat', 'key', $client, extraBody: ['response_format' => ['type' => 'json_object']]);
        $this->expectException(InvalidArgumentException::class);
        (new Chat($provider, new Model('text-only', capabilities: [Capability::TEXT])))->chat('Hi');
    }

    public function testJsonObjectOutputUsesExistingFormat(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(['type' => 'json_object'], $body['response_format']);

                return $this->response();
            },
        );
        $response = (new Chat(new Generic('https://example.test/chat', 'key', $client), new Model('json', capabilities: [Capability::TEXT, Capability::JSON_OUTPUT])))->chat(
            new ChatRequest(new Conversation(['Respond with JSON.']), responseFormat: new JsonObjectFormat()),
        );
        $this->assertSame('{"ok":true}', (string) $response->getResult()->getMessage()->getContent());
    }

    private function response(): ResponseInterface
    {
        return new Response('{"choices":[{"message":{"role":"assistant","content":"{\\"ok\\":true}"},"finish_reason":"stop"}]}');
    }
}
