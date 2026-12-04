<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\Google;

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
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Model\ParameterPolicy;
use ByCerfrance\LlmApiLib\Normalization\NullPromptNormalizer;
use ByCerfrance\LlmApiLib\Normalization\NullResponseNormalizer;
use ByCerfrance\LlmApiLib\Payload\BuildContext;
use ByCerfrance\LlmApiLib\Payload\ChatPayload;
use ByCerfrance\LlmApiLib\Payload\ModelChatBuilder;
use ByCerfrance\LlmApiLib\Payload\PayloadBuilder;
use ByCerfrance\LlmApiLib\Provider\ChatResult;
use ByCerfrance\LlmApiLib\Provider\Google\Google;
use ByCerfrance\LlmApiLib\Provider\Google\GoogleChatBuilder;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Tests\Provider\OpenAiCompatible\OpenAiCompatibleTestCase;
use ByCerfrance\LlmApiLib\Tool\JsonSchemaArgumentsValidator;
use ByCerfrance\LlmApiLib\Tool\ToolExecutor;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\LoggerInterface;

#[CoversClass(Google::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(NullResponseNormalizer::class)]
#[CoversClass(GoogleChatBuilder::class)]
#[UsesClass(Chat::class)]
#[UsesClass(ChatRequest::class)]
#[UsesClass(ChatResponse::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(Message::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(SystemMessage::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(FinishReason::class)]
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
#[UsesClass(JsonSchemaArgumentsValidator::class)]
#[UsesClass(ToolExecutor::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(ParameterPolicy::class)]
class GoogleTest extends OpenAiCompatibleTestCase
{
    protected function createProvider(ClientInterface $client): AbstractOpenAiCompatible
    {
        return new Google('key', $client);
    }

    protected function getEndpoint(): string
    {
        return 'https://generativelanguage.googleapis.com/v1beta/openai/chat/completions';
    }

    protected function getExpectedId(): string
    {
        return 'Google';
    }

    public function testGoogleKeepsExplicitOptionsAndNestedSchemas(): void
    {
        $schema = ['type' => 'object', 'properties' => ['temperature' => ['type' => 'number'], 'top_p' => ['type' => 'number']]];
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request) use ($schema): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame(0, $body['temperature']);
                $this->assertSame(0, $body['top_p']);
                $this->assertSame('low', $body['reasoning_effort']);
                $this->assertSame($schema, $body['response_format']['json_schema']['schema']);

                return $this->response();
            },
        );
        $provider = new Google('key', $client, extraBody: [
            'top_p' => 0,
            'reasoning_effort' => 'low',
            'response_format' => ['type' => 'json_schema', 'json_schema' => ['name' => 'sample', 'schema' => $schema]],
        ]);
        (new Chat($provider, new Model('unknown-custom-model')))->chat(new ChatRequest(new Conversation(['Hi']), temperature: 0));
    }

    public function testGoogleRejectsCompetingReasoningOptionsBeforeHttp(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $provider = new Google('key', $client, extraBody: [
            'reasoning_effort' => 'low',
            'extra_body' => ['google' => ['thinking_config' => ['thinking_level' => 'high']]],
        ]);
        $this->expectException(InvalidArgumentException::class);
        (new Chat($provider, new Model('model')))->chat('Hi');
    }

    public function testGoogleAllowsThoughtSummariesWithReasoningEffort(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $body = json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR);
                $this->assertSame('low', $body['reasoning_effort']);
                $this->assertTrue($body['extra_body']['google']['thinking_config']['include_thoughts']);

                return $this->response();
            },
        );
        $provider = new Google('key', $client, extraBody: [
            'reasoning_effort' => 'low',
            'extra_body' => ['google' => ['thinking_config' => ['include_thoughts' => true]]],
        ]);
        (new Chat($provider, new Model('model')))->chat('Hi');
    }

    public function testSeedIsRejectedBeforeHttp(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Google compatibility endpoint does not accept seed; use GoogleNative for a seed.');
        (new Chat(new Google('key', $client), new Model('model')))->chat(new ChatRequest(new Conversation(['Hi']), seed: 7));
    }

    public function testSeedIsOmittedAndReportedWhenUnsupportedParametersAreOmitted(): void
    {
        $logger = $this->createMock(LoggerInterface::class);
        $logger->expects($this->once())->method('warning')->with(
            'Unsupported generation parameter omitted.',
            ['parameter' => 'seed', 'model' => 'model']
        );
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->once())->method('sendRequest')->willReturnCallback(
            function (RequestInterface $request): ResponseInterface {
                $this->assertArrayNotHasKey('seed', json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR));

                return $this->response();
            },
        );
        $provider = new Google('key', $client, logger: $logger, parameterPolicy: ParameterPolicy::OMIT_UNSUPPORTED);
        (new Chat($provider, new Model('model')))->chat(new ChatRequest(new Conversation(['Hi']), seed: 7));
    }

    /** @return iterable<string, array{array<string, int>, int, int|null}> */
    public static function reportedUsages(): iterable
    {
        yield 'thinking counted in the total only' => [['prompt_tokens' => 13, 'completion_tokens' => 3, 'total_tokens' => 85], 72, 85];
        yield 'consistent usage' => [['prompt_tokens' => 2, 'completion_tokens' => 1, 'total_tokens' => 3], 1, 3];
        yield 'missing total' => [['prompt_tokens' => 13, 'completion_tokens' => 3], 3, null];
    }

    #[DataProvider('reportedUsages')]
    public function testThinkingTokensAreCountedAsOutput(array $reported, int $completion, ?int $total): void
    {
        $client = $this->createStub(ClientInterface::class);
        $client->method('sendRequest')->willReturn(new Response(json_encode([
            'choices' => [['message' => ['role' => 'assistant', 'content' => 'Answer'], 'finish_reason' => 'stop']],
            'usage' => $reported,
        ], JSON_THROW_ON_ERROR)));

        $usage = (new Chat(new Google('key', $client), new Model('model')))->chat('Hi')->getUsage();

        $this->assertSame($reported['prompt_tokens'], $usage->getPromptTokens());
        $this->assertSame($completion, $usage->getCompletionTokens());
        $this->assertSame($total, $usage->getTotalTokens());
    }
}
