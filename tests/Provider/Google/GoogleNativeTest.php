<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\Google;

use Berlioz\Http\Message\Request;
use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Chat\Chat;
use ByCerfrance\LlmApiLib\Chat\ChatRequest;
use ByCerfrance\LlmApiLib\Chat\ChatResponse;
use ByCerfrance\LlmApiLib\Chat\Conversation\Conversation;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\AssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\Message;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\ProviderAssistantMessage;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\UserMessage;
use ByCerfrance\LlmApiLib\Chat\FinishReason;
use ByCerfrance\LlmApiLib\Chat\OutputModality;
use ByCerfrance\LlmApiLib\Chat\ServiceTier;
use ByCerfrance\LlmApiLib\Content\ArrayContent;
use ByCerfrance\LlmApiLib\Content\ImageContent;
use ByCerfrance\LlmApiLib\Content\ImageUrlContent;
use ByCerfrance\LlmApiLib\Content\RawJsonContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Content\TextFormat;
use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Image\ImageGenerator;
use ByCerfrance\LlmApiLib\Image\ImageRequest;
use ByCerfrance\LlmApiLib\Image\ImageResponse;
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
use ByCerfrance\LlmApiLib\Provider\Google\GoogleNative;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\ChatContentBuilder;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\Generic;
use ByCerfrance\LlmApiLib\Provider\ProviderChatRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequest;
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
use ByCerfrance\LlmApiLib\Usage\Pricing\Cost;
use ByCerfrance\LlmApiLib\Usage\Pricing\Pricing;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use ErrorException;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

#[CoversClass(GoogleNative::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(NullResponseNormalizer::class)]
#[CoversClass(ProviderAssistantMessage::class)]
#[CoversClass(ImageContent::class)]
#[UsesClass(JsonTransport::class)]
#[UsesClass(Chat::class)]
#[UsesClass(ChatRequest::class)]
#[UsesClass(ChatResponse::class)]
#[UsesClass(OutputModality::class)]
#[UsesClass(Conversation::class)]
#[UsesClass(Model::class)]
#[UsesClass(Capability::class)]
#[UsesClass(ParameterPolicy::class)]
#[UsesClass(AbstractOpenAiCompatible::class)]
#[UsesClass(Generic::class)]
#[UsesClass(ChatContentBuilder::class)]
#[UsesClass(ProviderChatRequest::class)]
#[UsesClass(ChatResult::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(Cost::class)]
#[UsesClass(Pricing::class)]
#[UsesClass(PayloadBuilder::class)]
#[UsesClass(BuildContext::class)]
#[UsesClass(ChatPayload::class)]
#[UsesClass(ModelChatBuilder::class)]
#[UsesClass(AssistantMessage::class)]
#[UsesClass(Message::class)]
#[UsesClass(UserMessage::class)]
#[UsesClass(RoleEnum::class)]
#[UsesClass(FinishReason::class)]
#[UsesClass(TextContent::class)]
#[UsesClass(RawJsonContent::class)]
#[UsesClass(TextFormat::class)]
#[UsesClass(ArrayContent::class)]
#[UsesClass(ImageAsset::class)]
#[UsesClass(ImageUrlContent::class)]
#[UsesClass(ServiceTier::class)]
#[UsesClass(ToolErrorPolicy::class)]
#[UsesClass(ToolExecutor::class)]
#[UsesClass(InvocationRegistry::class)]
#[UsesClass(JsonSchemaArgumentsValidator::class)]
#[UsesClass(AbstractTool::class)]
#[UsesClass(Tool::class)]
#[UsesClass(ToolCall::class)]
#[UsesClass(ToolCollection::class)]
#[UsesClass(ToolResult::class)]
#[UsesClass(ToolSchema::class)]
#[UsesClass(ImageGenerator::class)]
#[UsesClass(ImageRequest::class)]
#[UsesClass(ImageResponse::class)]
#[UsesClass(ImageResult::class)]
#[UsesClass(ProviderImageRequest::class)]
#[UsesClass(ProviderException::class)]
class GoogleNativeTest extends TestCase
{
    public function testRawJsonAndFormattedTextUseOrdinaryNativeTextParts(): void
    {
        $json = ' { "amount": 1.2300, "label": "A  B" } ';
        $requests = [];
        $client = $this->client([$this->native('answer')], $requests);
        (new Chat(new GoogleNative('key', $client), new Model('text', [Capability::TEXT])))->chat(
            new ChatRequest(new Conversation([new UserMessage(new ArrayContent(
                new TextContent('## Instructions', format: TextFormat::MARKDOWN),
                new RawJsonContent($json),
            ))])),
        );
        self::assertSame([
            ['text' => '## Instructions'], ['text' => $json],
        ], $requests[0]['body']['contents'][0]['parts']);
    }

    public function testNativeImageGenerationEditAndTwoForksRetainSignaturesAndParts(): void
    {
        $requests = [];
        $client = $this->client([$this->native('initial'), $this->native('edited'), $this->native('branch-a'), $this->native('branch-b')], $requests);
        $chat = new Chat(new GoogleNative('key', $client), new Model('gemini-3.1-flash-image', [Capability::TEXT, Capability::VISION, Capability::IMAGE_OUTPUT]));
        $request = new ChatRequest(new Conversation(['Draw a farm']), outputModalities: [OutputModality::TEXT, OutputModality::IMAGE], imageConfig: ['aspectRatio' => '16:9', 'imageSize' => '1K']);
        $first = $chat->chat($request);
        $edited = $chat->chat($request->withConversation($first->toConversation()->withNewMessage('Make the barn red')));
        $a = $chat->chat($request->withConversation($edited->toConversation()->withNewMessage('Add a tree')));
        $b = $chat->chat($request->withConversation($edited->toConversation()->withNewMessage('Add a lake')));
        $this->assertCount(2, $first->toConversation());
        $this->assertCount(4, $edited->toConversation());
        $this->assertCount(6, $a->toConversation());
        $this->assertCount(6, $b->toConversation());
        $this->assertSame([1, 3, 5, 5], array_map(static fn (array $entry): int => count($entry['body']['contents']), $requests));
        $this->assertSame($requests[2]['body']['contents'][3], $requests[3]['body']['contents'][3]);
        $this->assertSame('signed-edited', $requests[3]['body']['contents'][3]['parts'][1]['thoughtSignature']);
        $this->assertSame(base64_encode('edited'), $requests[3]['body']['contents'][3]['parts'][1]['inlineData']['data']);
        $this->assertSame('image/png', $requests[1]['body']['contents'][1]['parts'][1]['inlineData']['mimeType']);
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-image:generateContent', $requests[0]['uri']);
        $this->assertSame('key', $requests[0]['key']);
        $this->assertSame(['TEXT', 'IMAGE'], $requests[0]['body']['generationConfig']['responseModalities']);
        $this->assertSame('1K', $requests[0]['body']['generationConfig']['imageConfig']['imageSize']);
        $parts = iterator_to_array($first->getResult()->getMessage()->getContent(), false);
        $this->assertInstanceOf(TextContent::class, $parts[0]);
        $this->assertSame('initial', $parts[1]->getImage()->getBytes());
        $this->assertSame(30, $first->getUsage()->getTotalTokens());
        $native = $first->getResult()->getMessage()->getNativeContent();
        $native['parts'][1]->thoughtSignature = 'mutated';
        $this->assertSame('signed-initial', $first->getResult()->getMessage()->getNativeContent()['parts'][1]->thoughtSignature);
    }

    public function testNativeHistoryCannotSwitchModelsOrProtocols(): void
    {
        $requests = [];
        $provider = new GoogleNative('key', $this->client([$this->native('initial')], $requests));
        $response = (new Chat($provider, new Model('gemini-3.1-flash-image')))->chat('Draw');
        $request = new ChatRequest($response->toConversation()->withNewMessage('Edit'));

        try {
            (new Chat($provider, new Model('other-model')))->chat($request);
            $this->fail('Cross-model continuation must fail.');
        } catch (InvalidArgumentException $failure) {
            $this->assertStringContainsString('different protocol', $failure->getMessage());
        }
        $empty = [];
        $this->expectException(InvalidArgumentException::class);
        (new Chat(new Generic('https://example.test/chat', 'key', $this->client([], $empty)), new Model('other')))->chat($request);
    }

    public function testNativeMissingUsageIsUnknown(): void
    {
        $requests = [];
        $body = json_decode((string) $this->native('initial')->getBody(), true);
        unset($body['usageMetadata']);
        $response = (new Chat(new GoogleNative('key', $this->client([new Response(json_encode($body))], $requests)), new Model('model')))->chat('Draw');
        $this->assertNull($response->getUsage()->getTotalTokens());
        $this->assertNull($response->getUsage()->getPromptTokens());
        $this->assertNull($response->getUsage()->getCompletionTokens());
        $this->assertNull($response->getUsage()->getCachedTokens());
    }

    /** @return iterable<string, array{array<string, mixed>, array{?int, ?int, ?int, ?int}}> */
    public static function nativeUsageCounters(): iterable
    {
        $complete = ['promptTokenCount' => 2124, 'candidatesTokenCount' => 45, 'thoughtsTokenCount' => 196, 'totalTokenCount' => 2365];
        yield 'thinking without cache information' => [$complete, [2124, 241, 2365, null]];
        yield 'explicit cache miss' => [[...$complete, 'cachedContentTokenCount' => 0], [2124, 241, 2365, 0]];
        yield 'explicit cache hit' => [[...$complete, 'cachedContentTokenCount' => 1000], [2124, 241, 2365, 1000]];
        yield 'unknown cache' => [[...$complete, 'cachedContentTokenCount' => null], [2124, 241, 2365, null]];
        yield 'no thinking reported' => [['promptTokenCount' => 1726, 'candidatesTokenCount' => 35, 'totalTokenCount' => 1761], [1726, 35, 1761, null]];
        yield 'explicit zero thinking' => [[...$complete, 'thoughtsTokenCount' => 0, 'totalTokenCount' => 2169], [2124, 45, 2169, null]];
        yield 'unknown thinking' => [[...$complete, 'thoughtsTokenCount' => null], [2124, null, 2365, null]];
        yield 'unknown candidates' => [[...$complete, 'candidatesTokenCount' => null], [2124, null, 2365, null]];
        yield 'thinking alone does not establish total output' => [['thoughtsTokenCount' => 196], [null, null, null, null]];
        yield 'total alone does not establish output or cache' => [['totalTokenCount' => 2365], [null, null, 2365, null]];
        yield 'tool-use prompt is not extra thinking' => [[...$complete, 'toolUsePromptTokenCount' => 100, 'totalTokenCount' => 2465], [2124, 241, 2465, null]];
        yield 'empty metadata' => [[], [null, null, null, null]];
        yield 'explicit zero usage' => [['promptTokenCount' => 0, 'candidatesTokenCount' => 0, 'thoughtsTokenCount' => 0, 'totalTokenCount' => 0, 'cachedContentTokenCount' => 0], [0, 0, 0, 0]];
    }

    /**
     * @param array<string, mixed> $metadata
     * @param array{?int, ?int, ?int, ?int} $expected
     */
    #[DataProvider('nativeUsageCounters')]
    public function testUsageIsNormalizedForChatImagesAndReportedFailures(array $metadata, array $expected): void
    {
        foreach (['chat', 'image', 'chat failure', 'image failure'] as $path) {
            $requests = [];
            $body = json_decode((string) $this->native('output')->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $body['usageMetadata'] = $metadata;
            $failureExpected = str_ends_with($path, 'failure');

            if ($failureExpected) {
                $body['candidates'] = [['finishReason' => 'SAFETY']];
            }
            $provider = new GoogleNative('key', $this->client([new Response(json_encode($body, JSON_THROW_ON_ERROR))], $requests));
            $model = new Model('model');

            try {
                $result = str_starts_with($path, 'chat')
                    ? $provider->complete(new ProviderChatRequest($model, new ChatRequest(new Conversation(['Draw']))))
                    : $provider->generate(new ProviderImageRequest($model, new ImageRequest('Draw')));
                $this->assertFalse($failureExpected, 'An interrupted generation must fail.');
                $usage = $result->getUsage();
            } catch (ProviderException $failure) {
                $this->assertTrue($failureExpected, $failure->getMessage());
                $this->assertSame(FailureKind::CONTENT_REFUSED, $failure->getKind());
                $usage = $failure->getReportedUsage();
                $this->assertNotNull($usage);
            }
            $this->assertSame($expected, [$usage->getPromptTokens(), $usage->getCompletionTokens(), $usage->getTotalTokens(), $usage->getCachedTokens()], $path);
            $cost = (new Pricing('USD', input: 1, output: 2, cachedInput: 1))->estimate($usage);

            if ($expected[0] === null || $expected[1] === null) {
                $this->assertNull($cost->amount, $path);
            } else {
                $this->assertEqualsWithDelta(($expected[0] + 2 * $expected[1]) / 1000000, $cost->amount, 1e-12, $path);
            }
        }
    }

    public function testTimeoutsDoNotEstablishZeroUsageForChatOrImages(): void
    {
        foreach (['chat', 'image'] as $path) {
            $client = $this->createMock(ClientInterface::class);
            $timeout = new class ('Timeout') extends RuntimeException implements NetworkExceptionInterface {
                #[Override]
                public function getRequest(): RequestInterface
                {
                    return new Request('POST', 'https://generativelanguage.googleapis.com/v1beta/models/model:generateContent');
                }
            };
            $client->expects($this->once())->method('sendRequest')->willThrowException($timeout);
            $provider = new GoogleNative('key', $client);
            $model = new Model('model');

            try {
                if ($path === 'chat') {
                    $provider->complete(new ProviderChatRequest($model, new ChatRequest(new Conversation(['Draw']))));
                } else {
                    $provider->generate(new ProviderImageRequest($model, new ImageRequest('Draw')));
                }
                $this->fail('A timeout must not return a successful response.');
            } catch (ProviderException $failure) {
                $this->assertSame(FailureKind::TRANSPORT, $failure->getKind());
                $this->assertNull($failure->getReportedUsage());
                $this->assertNull((new Pricing('USD', input: 1, output: 2, cachedInput: 1))->estimate($failure->getReportedUsage() ?? new TokenUsage())->amount);
            }
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function invalidNativeUsageCounters(): iterable
    {
        yield 'invalid metadata' => ['invalid'];

        foreach (['promptTokenCount', 'candidatesTokenCount', 'totalTokenCount', 'cachedContentTokenCount', 'thoughtsTokenCount'] as $key) {
            foreach ([-1, '196', 1.5, true, []] as $value) {
                yield $key . ' ' . get_debug_type($value) => [[$key => $value]];
            }
        }
        yield 'output integer overflow' => [['candidatesTokenCount' => PHP_INT_MAX, 'thoughtsTokenCount' => 1]];
    }

    #[DataProvider('invalidNativeUsageCounters')]
    public function testInvalidUsageFailsSuccessParsingAndIsUnknownOnRefusal(mixed $metadata): void
    {
        foreach (['chat', 'image', 'chat failure', 'image failure'] as $path) {
            $requests = [];
            $body = json_decode((string) $this->native('output')->getBody(), true, flags: JSON_THROW_ON_ERROR);
            $body['usageMetadata'] = $metadata;
            $refused = str_ends_with($path, 'failure');

            if ($refused) {
                $body['candidates'] = [['finishReason' => 'SAFETY']];
            }
            $provider = new GoogleNative('key', $this->client([new Response(json_encode($body, JSON_THROW_ON_ERROR))], $requests));
            $model = new Model('model');

            try {
                if (str_starts_with($path, 'chat')) {
                    $provider->complete(new ProviderChatRequest($model, new ChatRequest(new Conversation(['Draw']))));
                } else {
                    $provider->generate(new ProviderImageRequest($model, new ImageRequest('Draw')));
                }
                $this->fail('Invalid usage must not be reported as a successful generation.');
            } catch (ProviderException $failure) {
                $this->assertSame($refused ? FailureKind::CONTENT_REFUSED : FailureKind::INVALID_RESPONSE, $failure->getKind());
                $this->assertNull($failure->getReportedUsage());
            }
        }
    }

    public function testNativeToolRoundTripRetainsObjectArgumentsAndSignature(): void
    {
        $requests = [];
        $call = new Response('{"candidates":[{"content":{"role":"model","parts":[{"functionCall":{"id":"native-id","name":"work","args":{"options":{}}},"thoughtSignature":"signed-tool"}]},"finishReason":"STOP"}]}');
        $chat = new Chat(new GoogleNative('key', $this->client([$call, $this->native('done')], $requests)), new Model('model'));
        $executions = 0;
        $tool = new Tool(
            'work',
            'Work',
            ['type' => 'object', 'properties' => ['options' => ['type' => 'object']]],
            function () use (&$executions): ArrayContent {
                $executions++;

                return new ArrayContent('completed', 'verified');
            }
        );
        $chat->chat(new ChatRequest(new Conversation(['Work']), tools: new ToolCollection($tool)));
        $this->assertSame(1, $executions);
        $this->assertSame('signed-tool', $requests[1]['body']['contents'][1]['parts'][0]['thoughtSignature']);
        $this->assertSame('native-id', $requests[1]['body']['contents'][2]['parts'][0]['functionResponse']['id']);
        $this->assertSame('[{"type":"text","text":"completed"},{"type":"text","text":"verified"}]', $requests[1]['body']['contents'][2]['parts'][0]['functionResponse']['response']['result']);
        $this->assertSame('work', $requests[0]['body']['tools'][0]['functionDeclarations'][0]['name']);
    }

    public function testNativeIncompatibleOptionsFailBeforeHttp(): void
    {
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([], $requests)), new Model('model'));
        $this->expectException(InvalidArgumentException::class);
        $chat->chat(new ChatRequest(new Conversation(['Draw']), parallelToolCalls: true));
    }

    /** @return iterable<string, array{ServiceTier, string|null}> */
    public static function serviceTiers(): iterable
    {
        yield 'flex' => [ServiceTier::FLEX, 'flex'];
        yield 'priority' => [ServiceTier::PRIORITY, 'priority'];
        yield 'default' => [ServiceTier::DEFAULT, 'standard'];
        yield 'auto' => [ServiceTier::AUTO, null];
    }

    #[DataProvider('serviceTiers')]
    public function testNativeServiceTierIsSentAtRequestRoot(ServiceTier $tier, ?string $expected): void
    {
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([$this->native('image')], $requests)), new Model('model'));
        $chat->chat(new ChatRequest(new Conversation(['Draw']), serviceTier: $tier));
        $this->assertSame($expected, $requests[0]['body']['serviceTier'] ?? null);
        $this->assertArrayNotHasKey('serviceTier', $requests[0]['body']['generationConfig'] ?? []);
    }

    public function testInlineDataUrlIsSentAsInlineData(): void
    {
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([$this->native('image')], $requests)), new Model('model'));
        $chat->chat(new ChatRequest(new Conversation([new UserMessage(new ImageUrlContent('data:image/png;base64,' . base64_encode('pixels')))])));

        $this->assertSame([['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode('pixels')]]], $requests[0]['body']['contents'][0]['parts']);
    }

    #[TestWith(["\n"])]
    #[TestWith(["\r\n"])]
    #[TestWith(["\r"])]
    public function testDataUrlEndingWithALineBreakIsRejectedBeforeAnyRequest(string $lineBreak): void
    {
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([], $requests)), new Model('model'));
        $request = new ChatRequest(new Conversation([
            new UserMessage(new ImageUrlContent('data:image/png;base64,' . base64_encode('pixels') . $lineBreak)),
        ]));

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Native media input requires an inline base64 data URI; remote URLs are not downloaded.');
        $chat->chat($request);
    }

    public function testNativeUnsupportedServiceTierIsOmitted(): void
    {
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([$this->native('image')], $requests)), new Model('model', unsupportedParameters: ['service_tier']));
        $chat->chat(new ChatRequest(new Conversation(['Draw']), serviceTier: ServiceTier::FLEX));
        $this->assertArrayNotHasKey('serviceTier', $requests[0]['body']);
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, string>, ServiceTier|null}> */
    public static function appliedServiceTiers(): iterable
    {
        yield 'usage metadata' => [['serviceTier' => 'flex'], [], ServiceTier::FLEX];
        yield 'standard' => [['serviceTier' => 'standard'], [], ServiceTier::DEFAULT];
        yield 'header' => [[], ['x-gemini-service-tier' => 'priority'], ServiceTier::PRIORITY];
        yield 'unspecified' => [['serviceTier' => 'unspecified'], [], null];
        yield 'unreported' => [[], [], null];
    }

    /**
     * @param array<string, mixed> $usage
     * @param array<string, string> $headers
     */
    #[DataProvider('appliedServiceTiers')]
    public function testNativeAppliedServiceTierIsExposed(array $usage, array $headers, ?ServiceTier $expected): void
    {
        $requests = [];
        $body = json_decode((string) $this->native('image')->getBody(), true);
        $body['usageMetadata'] += $usage;
        $client = $this->client([new Response(json_encode($body), headers: $headers)], $requests);
        $response = (new Chat(new GoogleNative('key', $client), new Model('model')))->chat('Draw');
        $this->assertSame($expected, $response->getResult()->getServiceTier());
    }

    public function testNativeExtensionsCannotBypassSamplingConstraints(): void
    {
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([], $requests), generationConfig: ['topK' => 10]), new Model('model', tunable: false));
        $this->expectException(InvalidArgumentException::class);
        $chat->chat('Draw');
    }

    public function testStandaloneImageGeneration(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new GoogleNative('key', $this->client([$this->native('generated')], $requests)), new Model('gemini-3.1-flash-image'));
        $response = $generator->generate(new ImageRequest('Draw a farm', options: ['imageSize' => '1K'], aspectRatio: '16:9'));
        $this->assertCount(1, $response->getImages());
        $this->assertSame('generated', $response->getImages()[0]->getBytes());
        $this->assertSame('image/png', $response->getImages()[0]->getMimeType());
        $this->assertSame(30, $response->getUsage()->getTotalTokens());
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-3.1-flash-image:generateContent', $requests[0]['uri']);
        $this->assertSame([['role' => 'user', 'parts' => [['text' => 'Draw a farm']]]], $requests[0]['body']['contents']);
        $this->assertSame(['IMAGE'], $requests[0]['body']['generationConfig']['responseModalities']);
        $this->assertSame(['imageSize' => '1K', 'aspectRatio' => '16:9'], $requests[0]['body']['generationConfig']['imageConfig']);
    }

    /** @return iterable<string, array{ImageRequest, Model}> */
    public static function unsupportedImageRequests(): iterable
    {
        $model = new Model('gemini-3.1-flash-image');
        yield 'several images' => [new ImageRequest('Draw', 2), $model];
        yield 'no vision' => [new ImageRequest('Edit', images: [ImageAsset::fromBytes('input', 'image/png')]),
            new Model('text-to-image-only', [Capability::IMAGE_OUTPUT])];
        yield 'unsupported input format' => [new ImageRequest('Edit', images: [ImageAsset::fromBytes('input', 'image/svg+xml')]), $model];
        yield 'foreign option' => [new ImageRequest('Draw', options: ['quality' => 'high']), $model];
        yield 'unsupported aspect ratio' => [new ImageRequest('Draw', aspectRatio: '16:9'),
            new Model('gemini-3.1-flash-image', unsupportedParameters: ['imageConfig.aspectRatio'])];
        yield 'disallowed image size' => [new ImageRequest('Draw', options: ['imageSize' => '4K']),
            new Model('gemini-3.1-flash-image', parameterValues: ['imageConfig.imageSize' => ['1K', '2K']])];
    }

    #[DataProvider('unsupportedImageRequests')]
    public function testUnsupportedImageRequestsFailBeforeHttp(ImageRequest $request, Model $model): void
    {
        $requests = [];
        $generator = new ImageGenerator(new GoogleNative('key', $this->client([], $requests)), $model);
        $this->expectException(InvalidArgumentException::class);
        $generator->generate($request);
    }

    public function testImageResponseWithoutImageIsInvalid(): void
    {
        $requests = [];
        $text = new Response('{"candidates":[{"content":{"role":"model","parts":[{"text":"No image"}]},"finishReason":"STOP"}]}');
        $generator = new ImageGenerator(new GoogleNative('key', $this->client([$text], $requests)), new Model('gemini-3.1-flash-image'));

        try {
            $generator->generate('Draw');
            $this->fail('A response without image must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
        }
    }

    /** @return iterable<string, array{int}> */
    public static function referenceCounts(): iterable
    {
        yield 'one image edit' => [1];
        yield 'two references' => [2];
    }

    #[DataProvider('referenceCounts')]
    public function testStandaloneImageInputsRetainOrderOutputAndUsage(int $count): void
    {
        $requests = [];
        $images = array_slice([
            ImageAsset::fromLocalFile(__DIR__ . '/../../Content/image.png', 'image/png'),
            ImageAsset::fromBytes('second reference', 'image/webp'),
        ], 0, $count);
        $generator = new ImageGenerator(
            new GoogleNative('key', $this->client([$this->native('edited')], $requests)),
            new Model('gemini-3.1-flash-lite-image', [Capability::VISION, Capability::IMAGE_OUTPUT])
        );
        $response = $generator->generate(new ImageRequest('Use the supplied images', images: $images, aspectRatio: '1:1'));
        $parts = $requests[0]['body']['contents'][0]['parts'];
        $this->assertCount($count + 1, $parts);
        $this->assertSame(['text' => 'Use the supplied images'], $parts[0]);

        foreach ($images as $index => $image) {
            $this->assertSame(['inlineData' => ['mimeType' => $image->getMimeType(), 'data' => base64_encode($image->getBytes())]], $parts[$index + 1]);
        }
        $this->assertSame(['IMAGE'], $requests[0]['body']['generationConfig']['responseModalities']);
        $this->assertSame('1:1', $requests[0]['body']['generationConfig']['imageConfig']['aspectRatio']);
        $this->assertSame('edited', $response->getImages()[0]->getBytes());
        $this->assertSame('image/png', $response->getImages()[0]->getMimeType());
        $this->assertSame(10, $response->getUsage()->getPromptTokens());
        $this->assertSame(20, $response->getUsage()->getCompletionTokens());
        $this->assertSame(30, $response->getUsage()->getTotalTokens());
    }

    /** @return iterable<string, array{array<string, mixed>, FailureKind, FinishReason|null, string}> */
    public static function interruptedImageGenerations(): iterable
    {
        $image = ['content' => ['role' => 'model', 'parts' => [['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode('partial')]]]]];
        yield 'token limit' => [['candidates' => [[...$image, 'finishReason' => 'MAX_TOKENS']]], FailureKind::INVALID_RESPONSE, FinishReason::LENGTH, 'MAX_TOKENS'];
        yield 'image safety' => [['candidates' => [['finishReason' => 'IMAGE_SAFETY']]], FailureKind::CONTENT_REFUSED, FinishReason::CONTENT_FILTER, 'IMAGE_SAFETY'];
        yield 'recitation' => [['candidates' => [[...$image, 'finishReason' => 'IMAGE_RECITATION']]], FailureKind::CONTENT_REFUSED, FinishReason::RECITATION, 'IMAGE_RECITATION'];
        yield 'blocked prompt' => [['promptFeedback' => ['blockReason' => 'PROHIBITED_CONTENT']], FailureKind::CONTENT_REFUSED, FinishReason::CONTENT_FILTER, 'PROHIBITED_CONTENT'];
        yield 'no image' => [['candidates' => [['finishReason' => 'NO_IMAGE']]], FailureKind::INVALID_RESPONSE, null, 'NO_IMAGE'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('interruptedImageGenerations')]
    public function testInterruptedImageGenerationIsAFailure(array $body, FailureKind $kind, ?FinishReason $reason, string $code): void
    {
        $requests = [];
        $response = new Response(json_encode([...$body, 'usageMetadata' => ['totalTokenCount' => 12]], JSON_THROW_ON_ERROR));
        $generator = new ImageGenerator(new GoogleNative('key', $this->client([$response], $requests)), new Model('gemini-3.1-flash-image'));

        try {
            $generator->generate(new ImageRequest('Edit', images: [ImageAsset::fromBytes('input', 'image/png')]));
            $this->fail('An interrupted generation must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame($kind, $failure->getKind());
            $this->assertSame($reason, $failure->getFinishReason());
            $this->assertSame($code, $failure->getProviderReason());
            $this->assertSame(12, $failure->getReportedUsage()?->getTotalTokens());
            $this->assertFalse($failure->isTransient());
        }
    }

    public function testChatKeepsAPartialAnswerWithItsFinishReason(): void
    {
        $requests = [];
        $partial = new Response(json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Once upon']]],
            'finishReason' => 'RECITATION']]], JSON_THROW_ON_ERROR));
        $response = (new Chat(new GoogleNative('key', $this->client([$partial], $requests)), new Model('model')))->chat('Tell a story');
        $this->assertSame(FinishReason::RECITATION, $response->getResult()->getFinishReason());
        $this->assertSame('Once upon', $response->getText());
    }

    public function testChatWithoutVisibleOutputKeepsTheReportedUsage(): void
    {
        $requests = [];
        $thought = new Response(json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'Thinking', 'thought' => true]]],
            'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 20, 'totalTokenCount' => 30]], JSON_THROW_ON_ERROR));
        $provider = new GoogleNative('key', $this->client([$thought], $requests));

        try {
            $provider->complete(new ProviderChatRequest(new Model('model'), new ChatRequest(new Conversation(['Hello']))));
            $this->fail('A response without visible output must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame('Missing visible output.', $failure->getPrevious()?->getMessage());
            $this->assertSame(30, $failure->getReportedUsage()?->getTotalTokens());
        }
    }

    public function testImageResponseWithoutImageKeepsTheReportedUsage(): void
    {
        $requests = [];
        $text = new Response(json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [['text' => 'No image']]],
            'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 20, 'totalTokenCount' => 30]], JSON_THROW_ON_ERROR));
        $provider = new GoogleNative('key', $this->client([$text], $requests));

        try {
            $provider->generate(new ProviderImageRequest(new Model('gemini-3.1-flash-image'), new ImageRequest('Draw')));
            $this->fail('A response without image must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame('The native response contains no image.', $failure->getPrevious()?->getMessage());
            $this->assertSame(30, $failure->getReportedUsage()?->getTotalTokens());
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function incompleteImageParts(): iterable
    {
        yield 'inline image without MIME type' => [['inlineData' => ['data' => base64_encode('pixels')]]];
        yield 'inline image without data' => [['inlineData' => ['mimeType' => 'image/png']]];
        yield 'inline image with MIME parameters' => [['inlineData' => ['mimeType' => 'image/png; charset=binary', 'data' => base64_encode('pixels')]]];
        yield 'inline image with a non-image MIME type' => [['inlineData' => ['mimeType' => 'audio/wav', 'data' => base64_encode('pixels')]]];
        yield 'inline image with blank data' => [['inlineData' => ['mimeType' => 'image/png', 'data' => "\n"]]];
    }

    /** @param array<string, mixed> $part */
    #[DataProvider('incompleteImageParts')]
    public function testIncompleteInlineImageIsAnInvalidResponse(array $part): void
    {
        $body = json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [$part]], 'finishReason' => 'STOP']]], JSON_THROW_ON_ERROR);
        $requests = [];
        $provider = new GoogleNative('key', $this->client([new Response($body), new Response($body)], $requests));
        $model = new Model('gemini-3.1-flash-image');

        foreach ([
            static fn (): object => $provider->complete(new ProviderChatRequest($model, new ChatRequest(new Conversation(['Draw'])))),
            static fn (): object => $provider->generate(new ProviderImageRequest($model, new ImageRequest('Draw'))),
        ] as $call) {
            try {
                $call();
                $this->fail('An incomplete inline image must fail.');
            } catch (ProviderException $failure) {
                $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
                $this->assertInstanceOf(InvalidArgumentException::class, $failure->getPrevious());
            }
        }
    }

    public function testChatKeepsAFileImageAsAUrlAndRejectsAMissingUri(): void
    {
        $response = static fn (array $fileData): Response => new Response(json_encode(['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [['fileData' => $fileData]]], 'finishReason' => 'STOP',
        ]]], JSON_THROW_ON_ERROR));
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([
            $response(['mimeType' => 'image/png', 'fileUri' => 'https://example.test/image.png']),
            $response(['mimeType' => 'image/png']),
        ], $requests)), new Model('model'));
        $parts = iterator_to_array($chat->chat('Draw')->getResult()->getMessage()->getContent(), false);
        $this->assertInstanceOf(ImageContent::class, $parts[0]);
        $this->assertSame('https://example.test/image.png', $parts[0]->getImage()->getUrl());
        $this->assertSame('image/png', $parts[0]->getImage()->getMimeType());

        try {
            $chat->chat('Draw');
            $this->fail('A file part without URI must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertInstanceOf(InvalidArgumentException::class, $failure->getPrevious());
        }
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function fileImagesOfUnknownType(): iterable
    {
        yield 'no MIME type' => [['fileUri' => 'https://example.test/image.png']];
        yield 'MIME parameters' => [['fileUri' => 'https://example.test/image.png', 'mimeType' => 'image/png; charset=binary']];
        yield 'wildcard subtype' => [['fileUri' => 'https://example.test/image.png', 'mimeType' => 'image/*']];
    }

    /** @param array<string, string> $fileData */
    #[DataProvider('fileImagesOfUnknownType')]
    public function testChatKeepsAFileImageWhoseMimeTypeIsMissingOrUnusable(array $fileData): void
    {
        $requests = [];
        $response = new Response(json_encode(['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [['fileData' => $fileData]]], 'finishReason' => 'STOP',
        ]]], JSON_THROW_ON_ERROR));
        $chat = new Chat(new GoogleNative('key', $this->client([$response], $requests)), new Model('model'));
        $parts = iterator_to_array(self::strictly(static fn (): ChatResponse => $chat->chat('Draw'))->getResult()->getMessage()->getContent(), false);
        $this->assertInstanceOf(ImageContent::class, $parts[0]);
        $this->assertSame('https://example.test/image.png', $parts[0]->getImage()->getUrl());
        $this->assertNull($parts[0]->getImage()->getMimeType());
    }

    public function testChatRejectsAFileThatIsNotAnImage(): void
    {
        $requests = [];
        $response = new Response(json_encode(['candidates' => [[
            'content' => ['role' => 'model', 'parts' => [['fileData' => ['fileUri' => 'https://example.test/clip.mp4', 'mimeType' => 'video/mp4']]]], 'finishReason' => 'STOP',
        ]]], JSON_THROW_ON_ERROR));
        $chat = new Chat(new GoogleNative('key', $this->client([$response], $requests)), new Model('model'));

        try {
            $chat->chat('Draw');
            $this->fail('A file part that is not an image must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertInstanceOf(InvalidArgumentException::class, $failure->getPrevious());
        }
    }

    /** @return iterable<string, array{mixed}> */
    public static function malformedCandidates(): iterable
    {
        yield 'object with one key' => [['a' => ['finishReason' => 'STOP']]];
        yield 'list starting at another index' => [[1 => ['finishReason' => 'SAFETY']]];
        yield 'string' => ['none'];
    }

    #[DataProvider('malformedCandidates')]
    public function testMalformedCandidatesAreAnInvalidResponseForChatAndImages(mixed $candidates): void
    {
        $body = json_encode(['candidates' => $candidates, 'usageMetadata' => ['totalTokenCount' => 12]], JSON_THROW_ON_ERROR);
        $requests = [];
        $provider = new GoogleNative('key', $this->client([
            new Response($body, 200, ['x-request-id' => 'request-1']),
            new Response($body, 200, ['x-request-id' => 'request-2']),
        ], $requests));
        $model = new Model('gemini-3.1-flash-image');

        foreach ([
            'request-1' => static fn (): object => $provider->complete(new ProviderChatRequest($model, new ChatRequest(new Conversation(['Draw'])))),
            'request-2' => static fn (): object => $provider->generate(new ProviderImageRequest($model, new ImageRequest('Draw'))),
        ] as $requestId => $call) {
            try {
                self::strictly($call);
                $this->fail('Malformed candidates must fail.');
            } catch (ProviderException $failure) {
                $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
                $this->assertSame('Expected one native candidate.', $failure->getPrevious()?->getMessage());
                $this->assertSame('GoogleNative', $failure->getProviderId());
                $this->assertSame($requestId, $failure->getRequestId());
                $this->assertSame(12, $failure->getReportedUsage()?->getTotalTokens());
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>, FinishReason, string}> */
    public static function refusedChats(): iterable
    {
        yield 'blocked prompt' => [['promptFeedback' => ['blockReason' => 'SAFETY']], FinishReason::CONTENT_FILTER, 'SAFETY'];
        yield 'empty refused candidate' => [['candidates' => [['finishReason' => 'SAFETY']]], FinishReason::CONTENT_FILTER, 'SAFETY'];
    }

    /** @param array<string, mixed> $body */
    #[DataProvider('refusedChats')]
    public function testChatWithoutAnswerReportsTheRefusal(array $body, FinishReason $reason, string $code): void
    {
        $requests = [];
        $chat = new Chat(new GoogleNative('key', $this->client([new Response(json_encode($body, JSON_THROW_ON_ERROR))], $requests)), new Model('model'));

        try {
            $chat->chat('Hello');
            $this->fail('A refused chat without answer must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::CONTENT_REFUSED, $failure->getKind());
            $this->assertSame($reason, $failure->getFinishReason());
            $this->assertSame($code, $failure->getProviderReason());
        }
    }

    /**
     * Run a call as under a framework error handler, where a PHP warning is an exception.
     *
     * @template T
     * @param callable(): T $call
     * @return T
     */
    private static function strictly(callable $call): mixed
    {
        set_error_handler(static fn (int $severity, string $message, string $file, int $line): never => throw new ErrorException($message, 0, $severity, $file, $line));

        try {
            return $call();
        } finally {
            restore_error_handler();
        }
    }

    private function native(string $image): ResponseInterface
    {
        return new Response(json_encode(['candidates' => [['content' => ['role' => 'model', 'parts' => [
            ['text' => 'Here it is'], ['inlineData' => ['mimeType' => 'image/png', 'data' => base64_encode($image)], 'thoughtSignature' => 'signed-' . $image],
        ]], 'finishReason' => 'STOP']], 'usageMetadata' => ['promptTokenCount' => 10, 'candidatesTokenCount' => 20, 'totalTokenCount' => 30]], JSON_THROW_ON_ERROR));
    }

    /** @param list<ResponseInterface> $responses */
    private function client(array $responses, array &$requests): ClientInterface
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->exactly(count($responses)))->method('sendRequest')->willReturnCallback(
            static function (RequestInterface $request) use (&$responses, &$requests): ResponseInterface {
                $requests[] = ['uri' => (string) $request->getUri(), 'key' => $request->getHeaderLine('x-goog-api-key'),
                    'authorization' => $request->getHeaderLine('Authorization'), 'body' => json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR)];

                return array_shift($responses);
            },
        );

        return $client;
    }
}
