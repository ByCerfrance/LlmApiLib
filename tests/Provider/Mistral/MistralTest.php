<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\Mistral;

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
use ByCerfrance\LlmApiLib\Chat\ToolChoice;
use ByCerfrance\LlmApiLib\Content\ArrayContent;
use ByCerfrance\LlmApiLib\Content\DocumentUrlContent;
use ByCerfrance\LlmApiLib\Content\JsonContent;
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
use ByCerfrance\LlmApiLib\Provider\FailoverProvider;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\Mistral\Mistral;
use ByCerfrance\LlmApiLib\Provider\Mistral\MistralChatBuilder;
use ByCerfrance\LlmApiLib\Provider\Mistral\MistralReasoningBuilder;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Tests\Fixture\ScriptedChatProvider;
use ByCerfrance\LlmApiLib\Tests\Provider\OpenAiCompatible\OpenAiCompatibleTestCase;
use ByCerfrance\LlmApiLib\Tool\AbstractTool;
use ByCerfrance\LlmApiLib\Tool\InvocationRegistry;
use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\Tool;
use ByCerfrance\LlmApiLib\Tool\ToolCall;
use ByCerfrance\LlmApiLib\Tool\ToolCollection;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use ByCerfrance\LlmApiLib\Tool\ToolResult;
use ByCerfrance\LlmApiLib\Tool\ToolSchema;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(Mistral::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(NullResponseNormalizer::class)]
#[CoversClass(MistralChatBuilder::class)]
#[CoversClass(MistralReasoningBuilder::class)]
#[UsesClass(Chat::class)]
#[UsesClass(ChatRequest::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(Message::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(Model::class)]
#[UsesClass(BuildContext::class)]
#[UsesClass(ChatPayload::class)]
#[UsesClass(ModelChatBuilder::class)]
#[UsesClass(PayloadBuilder::class)]
#[UsesClass(JsonTransport::class)]
#[UsesClass(ChatContentBuilder::class)]
#[UsesClass(ProviderChatRequest::class)]
#[UsesClass(FailoverProvider::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(JsonSchemaArgumentsValidator::class)]
#[UsesClass(ToolExecutor::class)]
#[UsesClass(ChatResponse::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(SystemMessage::class)]
#[UsesClass(FinishReason::class)]
#[UsesClass(ServiceTier::class)]
#[UsesClass(ChatResult::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(JsonContent::class)]
#[UsesClass(AbstractTool::class)]
#[UsesClass(InvocationRegistry::class)]
#[UsesClass(Tool::class)]
#[UsesClass(ToolCollection::class)]
#[UsesClass(ToolResult::class)]
#[UsesClass(ToolSchema::class)]
#[UsesClass(ArrayContent::class)]
#[UsesClass(DocumentUrlContent::class)]
class MistralTest extends OpenAiCompatibleTestCase
{
    protected function createProvider(ClientInterface $client): AbstractOpenAiCompatible
    {
        return new Mistral('key', $client);
    }

    protected function getEndpoint(): string
    {
        return 'https://api.mistral.ai/v1/chat/completions';
    }

    protected function getExpectedId(): string
    {
        return 'Mistral';
    }

    protected function getTokenField(): string
    {
        return 'max_tokens';
    }

    public function testMaximumTokensMapping(): void
    {
        $completion = new ChatPayload(['messages' => [new Message('hello')], 'model' => 'mistral-large', 'max_completion_tokens' => 500]);

        $payload = (new PayloadBuilder([new MistralChatBuilder()]))->build($completion);

        $this->assertArrayHasKey('max_tokens', $payload);
        $this->assertArrayNotHasKey('max_completion_tokens', $payload);
        $this->assertSame(500, $payload['max_tokens']);
    }

    public function testRootMappingsDoNotRewriteSchemaProperties(): void
    {
        $schema = ['max_completion_tokens' => ['type' => 'integer'], 'service_tier' => ['type' => 'string']];
        $builder = new PayloadBuilder([new MistralReasoningBuilder(), new MistralChatBuilder()]);
        $result = $builder->build(new ChatPayload([
            'max_completion_tokens' => 12,
            'reasoning_effort' => ReasoningEffort::HIGH,
            'tool_choice' => ToolChoice::REQUIRED,
            'response_format' => ['schema' => $schema],
        ]));
        $this->assertSame(12, $result['max_tokens']);
        $this->assertArrayNotHasKey('max_completion_tokens', $result);
        $this->assertSame('high', $result['reasoning_effort']);
        $this->assertSame('any', $result['tool_choice']);
        $this->assertSame($schema, $result['response_format']['schema']);
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function incompatibleOptions(): iterable
    {
        yield 'unknown reasoning effort' => [['reasoning_effort' => 'turbo']];
        yield 'reasoning effort of another type' => [['reasoning_effort' => 3]];
        yield 'duplicate maximum' => [['max_completion_tokens' => 20, 'max_tokens' => 10]];
        yield 'invalid native maximum' => [['max_tokens' => -1]];
        yield 'duplicate seed' => [['seed' => 7, 'random_seed' => 8]];
    }

    #[DataProvider('incompatibleOptions')]
    public function testIncompatibleExplicitOptionsFailBeforeHttp(array $options): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $this->expectException(InvalidArgumentException::class);
        (new Chat(new Mistral('key', $client, extraBody: $options), new Model('model')))->chat('Hi');
    }

    public function testSeedIsSentAsRandomSeed(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(7, $body['random_seed']);
                $this->assertArrayNotHasKey('seed', $body);

                return $this->response();
            },
        );
        (new Chat(new Mistral('key', $client), new Model('model')))->chat(new ChatRequest(new Conversation(['Hi']), seed: 7));
    }

    public function testDocumentUrlIsSentAsAString(): void
    {
        $url = 'data:application/pdf;base64,JVBERi0=';
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($url): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame([
                    ['type' => 'text', 'text' => 'Summarize.'],
                    ['type' => 'document_url', 'document_url' => $url, 'document_name' => 'x.pdf'],
                ], $body['messages'][0]['content']);

                return $this->response();
            },
        );
        $content = new ArrayContent('Summarize.', new DocumentUrlContent($url, name: 'x.pdf', detail: 'high'));
        (new Chat(new Mistral('key', $client), new Model('model')))->chat(new ChatRequest(new Conversation([new UserMessage($content)])));
    }

    public function testModelLengthIsReportedAsLength(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(
            '{"choices":[{"message":{"role":"assistant","content":"Partial"},"finish_reason":"model_length"}]}'
        ));

        $response = (new Chat(new Mistral('key', $client), new Model('model')))->chat('Hi');

        $this->assertSame('Partial', $response->getText());
        $this->assertSame(FinishReason::LENGTH, $response->getResult()->getFinishReason());
    }

    public function testGenerationErrorIsAnInvalidResponse(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(
            '{"choices":[{"message":{"role":"assistant","content":"Partial"},"finish_reason":"error"}]}'
        ));

        try {
            (new Chat(new Mistral('key', $client), new Model('model')))->chat('Hi');
            $this->fail('Expected a provider failure.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame('Mistral reported a generation error.', $failure->getMessage());
        }
    }

    public function testServiceTierIsOmittedAndReported(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Unsupported generation parameter omitted.',
            ['parameter' => 'service_tier', 'model' => 'model']
        );
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $this->assertArrayNotHasKey('service_tier', json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));

                return $this->response();
            },
        );
        $response = (new Chat(new Mistral('key', $client, logger: $logger), new Model('model')))
            ->chat(new ChatRequest(new Conversation(['Hi']), serviceTier: ServiceTier::FLEX));
        $this->assertNull($response->getResult()->getServiceTier());
    }

    /** @return iterable<string, array{ReasoningEffort, string, bool}> */
    public static function reasoningEfforts(): iterable
    {
        yield 'none' => [ReasoningEffort::NONE, 'none', false];
        yield 'minimal' => [ReasoningEffort::MINIMAL, 'high', true];
        yield 'low' => [ReasoningEffort::LOW, 'high', true];
        yield 'medium' => [ReasoningEffort::MEDIUM, 'high', true];
        yield 'high' => [ReasoningEffort::HIGH, 'high', false];
        yield 'xhigh' => [ReasoningEffort::XHIGH, 'high', true];
    }

    #[DataProvider('reasoningEfforts')]
    public function testReasoningEffortIsReducedToOnOrOff(ReasoningEffort $requested, string $sent, bool $adjusted): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($adjusted ? $this->once() : $this->never())->method('warning')->with(
            'Reasoning effort adjusted to a level the provider supports.',
            ['requested' => $requested->value, 'sent' => $sent, 'model' => 'model']
        );
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($sent): ResponseInterface {
                $this->assertSame($sent, json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)['reasoning_effort']);

                return $this->response();
            },
        );
        (new Chat(new Mistral('key', $client, logger: $logger), new Model('model')))
            ->chat(new ChatRequest(new Conversation(['Hi']), reasoningEffort: $requested));
    }

    public function testReasoningEffortOfAnExtensionIsRaisedToHighWithoutLogger(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $this->assertSame('high', json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)['reasoning_effort']);

                return $this->response();
            },
        );
        (new Chat(new Mistral('key', $client, extraBody: ['reasoning_effort' => 'medium']), new Model('model')))->chat('Hi');
    }

    /** @return iterable<string, array{ReasoningEffort, string, bool, ParameterPolicy}> */
    public static function reasoningEffortsAndPolicies(): iterable
    {
        foreach (self::reasoningEfforts() as $name => [$requested, $sent, $adjusted]) {
            yield $name . ', strict' => [$requested, $sent, $adjusted, ParameterPolicy::STRICT];
            yield $name . ', omitting' => [$requested, $sent, $adjusted, ParameterPolicy::OMIT_UNSUPPORTED];
        }
    }

    #[DataProvider('reasoningEffortsAndPolicies')]
    public function testReasoningEffortIsMappedBeforeTheValuesOfTheModelAreChecked(ReasoningEffort $requested, string $sent, bool $adjusted, ParameterPolicy $policy): void
    {
        $warnings = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($sent): ResponseInterface {
                $this->assertSame($sent, json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)['reasoning_effort']);

                return $this->response();
            },
        );
        // The values Mistral really accepts.
        $model = new Model('model', parameterValues: ['reasoning_effort' => ['high', 'none']]);

        (new Chat(new Mistral('key', $client, logger: $logger, parameterPolicy: $policy), $model))
            ->chat(new ChatRequest(new Conversation(['Hi']), reasoningEffort: $requested));

        $this->assertSame($adjusted ? ['Reasoning effort adjusted to a level the provider supports.'] : [], $warnings);
    }

    /** @return iterable<string, array{array<string, mixed>, ReasoningEffort|null}> */
    public static function effortSources(): iterable
    {
        yield 'request' => [[], ReasoningEffort::LOW];
        yield 'extension' => [['reasoning_effort' => 'low'], null];
    }

    /** @param array<string, mixed> $extraBody */
    #[DataProvider('effortSources')]
    public function testModelWithoutReasoningRejectsAnyEffort(array $extraBody, ?ReasoningEffort $effort): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $chat = new Chat(new Mistral('key', $client, extraBody: $extraBody), new Model('model', capabilities: [Capability::TEXT]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Model "model" does not support reasoning.');
        $chat->chat(new ChatRequest(new Conversation(['Hi']), reasoningEffort: $effort));
    }

    public function testUnknownReasoningEffortIsRejectedBeforeTheValuesOfTheModel(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $model = new Model('model', parameterValues: ['reasoning_effort' => ['high', 'none']]);
        $chat = new Chat(new Mistral('key', $client, extraBody: ['reasoning_effort' => 'turbo']), $model);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Mistral reasoning_effort must be a known reasoning effort.');
        $chat->chat('Hi');
    }

    public function testReasoningEffortTheModelDoesNotSupportIsStillOmitted(): void
    {
        $warnings = [];
        $logger = $this->createStub(LoggerInterface::class);
        $logger->method('warning')->willReturnCallback(static function (string $message) use (&$warnings): void {
            $warnings[] = $message;
        });
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $this->assertArrayNotHasKey('reasoning_effort', json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));

                return $this->response();
            },
        );
        $provider = new Mistral('key', $client, logger: $logger, parameterPolicy: ParameterPolicy::OMIT_UNSUPPORTED);

        (new Chat($provider, new Model('model', unsupportedParameters: ['reasoning_effort'])))
            ->chat(new ChatRequest(new Conversation(['Hi']), reasoningEffort: ReasoningEffort::LOW));

        $this->assertSame(['Reasoning effort adjusted to a level the provider supports.', 'Unsupported generation parameter omitted.'], $warnings);
    }

    public function testReasoningBuilderOnlyTakesTheRootPayload(): void
    {
        $builder = new MistralReasoningBuilder();

        $this->assertTrue($builder->supports(new ChatPayload([]), new BuildContext()));
        $this->assertFalse($builder->supports(['reasoning_effort' => 'low'], new BuildContext()));
        $this->assertSame([], $builder->build(new ChatPayload([]), new BuildContext())->jsonSerialize());
        $this->expectException(InvalidArgumentException::class);
        $builder->build(['reasoning_effort' => 'low'], new BuildContext());
    }

    public function testFailoverSendsMistralTheEffortRaisedToHigh(): void
    {
        $sent = null;
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use (&$sent): ResponseInterface {
            $sent = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)['reasoning_effort'];

            return $this->response();
        });
        $primary = new ScriptedChatProvider([ScriptedChatProvider::failure(FailureKind::UNAVAILABLE, 503)]);
        $response = (new Chat(new FailoverProvider($primary, new Mistral('key', $client)), new Model('model'), reasoningEffort: ReasoningEffort::MEDIUM))->chat('Hi');

        $this->assertSame('Mistral', $response->getResult()->getProviderId());
        $this->assertSame(ReasoningEffort::MEDIUM, $primary->requests[0]->getRequest()->getReasoningEffort());
        $this->assertSame('high', $sent);
    }

    public function testReasoningChunksAreReducedToTheAnswerText(): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(json_encode(['choices' => [[
            'message' => ['role' => 'assistant', 'tool_calls' => null, 'content' => [
                ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'private reasoning']], 'closed' => true],
                ['type' => 'text', 'text' => '39'],
                ['type' => 'reference', 'reference_ids' => [1]],
                ['type' => 'text', 'text' => '1'],
            ]],
            'finish_reason' => 'stop',
        ]]], JSON_THROW_ON_ERROR)));

        $response = (new Chat(new Mistral('key', $client), new Model('model')))
            ->chat(new ChatRequest(new Conversation(['What is 17 times 23?']), reasoningEffort: ReasoningEffort::HIGH));

        $this->assertSame('391', $response->getText());
        $this->assertSame(FinishReason::STOP, $response->getResult()->getFinishReason());
    }

    public function testReasoningBeforeToolCallsIsSentBackWithThem(): void
    {
        $reasoning = ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'I should add.']], 'closed' => true];
        $requests = [];
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturnCallback(function (RequestInterface $request) use (&$requests, $reasoning): ResponseInterface {
            $requests[] = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);

            return count($requests) > 1 ? $this->response() : new Response(json_encode(['choices' => [[
                'message' => ['role' => 'assistant', 'content' => [$reasoning], 'tool_calls' => [
                    ['id' => 'q8xuqyyUM', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{"a":20,"b":22}'], 'index' => 0],
                    ['id' => 'a1b2c3d4e', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{"a":1,"b":2}'], 'index' => 1],
                ]],
                'finish_reason' => 'tool_calls',
            ]]], JSON_THROW_ON_ERROR));
        });
        $tool = new Tool('add', 'Add', ['type' => 'object'], static fn (array $arguments): int => $arguments['a'] + $arguments['b']);

        $response = (new Chat(new Mistral('key', $client), new Model('model')))
            ->chat(new ChatRequest(new Conversation(['Add the numbers.']), reasoningEffort: ReasoningEffort::HIGH, tools: new ToolCollection($tool)));

        $this->assertSame('Answer', $response->getText());
        $assistant = $requests[1]['messages'][1];
        $this->assertSame([$reasoning], $assistant['content']);
        $this->assertSame(['id', 'type', 'function'], array_keys($assistant['tool_calls'][0]));
        $this->assertSame(['q8xuqyyUM', 'a1b2c3d4e'], array_column($assistant['tool_calls'], 'id'));
        $this->assertSame('', (string) $response->getTurns()[0]->getMessage()->getContent());
    }

    public function testReasoningIsSentBackBeforeTheAnswerText(): void
    {
        $reasoning = ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => 'I should add.']]];
        $payload = (new MistralChatBuilder())->build(new ChatPayload(['messages' => [
            ['role' => 'assistant', 'content' => 'Adding now.', 'tool_calls' => [
                ['id' => 'q8xuqyyUM', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{}'], MistralChatBuilder::REASONING_FIELD => [$reasoning]],
                ['id' => 'a1b2c3d4e', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{}'], MistralChatBuilder::REASONING_FIELD => 'not a chunk list'],
            ]],
            ['role' => 'assistant', 'content' => 'No reasoning.', 'tool_calls' => [['id' => 'z9y8x7w6v', 'type' => 'function', 'function' => ['name' => 'add', 'arguments' => '{}']]]],
        ]]), new BuildContext());

        $this->assertSame([$reasoning, ['type' => 'text', 'text' => 'Adding now.']], $payload['messages'][0]['content']);
        $this->assertArrayNotHasKey(MistralChatBuilder::REASONING_FIELD, $payload['messages'][0]['tool_calls'][0]);
        $this->assertArrayNotHasKey(MistralChatBuilder::REASONING_FIELD, $payload['messages'][0]['tool_calls'][1]);
        $this->assertSame('No reasoning.', $payload['messages'][1]['content']);
    }
}
