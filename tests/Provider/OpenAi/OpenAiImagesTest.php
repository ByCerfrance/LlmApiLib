<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider\OpenAi;

use Berlioz\Http\Message\Response;
use ByCerfrance\LlmApiLib\Image\FailoverImageGenerator;
use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Image\ImageGenerator;
use ByCerfrance\LlmApiLib\Image\ImageRequest;
use ByCerfrance\LlmApiLib\Image\ImageResponse;
use ByCerfrance\LlmApiLib\Image\ImageUsage;
use ByCerfrance\LlmApiLib\Image\RetryImageGenerator;
use ByCerfrance\LlmApiLib\Model\Capability;
use ByCerfrance\LlmApiLib\Model\Model;
use ByCerfrance\LlmApiLib\Normalization\NullPromptNormalizer;
use ByCerfrance\LlmApiLib\Provider\FailureKind;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\JsonTransport;
use ByCerfrance\LlmApiLib\Provider\OpenAi\OpenAiImages;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequest;
use ByCerfrance\LlmApiLib\Resilience\RetryPolicy;
use ByCerfrance\LlmApiLib\Resilience\RetryRunner;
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
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

#[CoversClass(OpenAiImages::class)]
#[CoversClass(ImageGenerator::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[CoversClass(ImageRequest::class)]
#[CoversClass(ImageResponse::class)]
#[CoversClass(ImageResult::class)]
#[CoversClass(ImageAsset::class)]
#[CoversClass(RetryImageGenerator::class)]
#[CoversClass(FailoverImageGenerator::class)]
#[CoversClass(ImageUsage::class)]
#[UsesClass(JsonTransport::class)]
#[UsesClass(Model::class)]
#[UsesClass(Capability::class)]
#[UsesClass(ProviderImageRequest::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(Cost::class)]
#[UsesClass(Pricing::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(RetryPolicy::class)]
#[UsesClass(RetryRunner::class)]
#[UsesClass(Measurement::class)]
#[UsesClass(UsageRecord::class)]
#[UsesClass(UsageCollector::class)]
#[UsesClass(UsageBoundary::class)]
#[UsesClass(UsageAccumulator::class)]
#[UsesClass(UsageComposite::class)]
#[UsesClass(UsageSnapshot::class)]
#[UsesClass(UsageTotal::class)]
class OpenAiImagesTest extends TestCase
{
    /** @return iterable<string, array{Model, array}> */
    public static function unsupportedImageInputs(): iterable
    {
        $image = ImageAsset::fromBytes('input', 'image/png');
        yield 'no vision' => [new Model('gpt-image-1.5', [Capability::IMAGE_OUTPUT]), [$image]];
        yield 'no vision, custom name' => [new Model('acme-image', [Capability::IMAGE_OUTPUT]), [$image]];
        yield 'too many references' => [new Model('gpt-image-1.5'), array_fill(0, 17, $image)];
        yield 'unsupported MIME' => [new Model('gpt-image-1.5'), [ImageAsset::fromBytes('input', 'image/heic')]];
        yield 'unsupported parameter' => [new Model('gpt-image-1.5', unsupportedParameters: ['images']), [$image]];
    }

    #[DataProvider('unsupportedImageInputs')]
    public function testUnsupportedImageInputsAreRejectedWithoutHttp(Model $model, array $images): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects($this->never())->method('sendRequest');
        $generator = new ImageGenerator(new OpenAiImages('key', $client), $model);
        $this->expectException(InvalidArgumentException::class);
        $generator->generate(new ImageRequest('Edit', images: $images));
    }

    /** @return iterable<string, array{int}> */
    public static function imageInputCounts(): iterable
    {
        yield 'one reference' => [1];
        yield 'multiple references' => [2];
    }

    #[DataProvider('imageInputCounts')]
    public function testInputsSelectEditsAndRetainOrderOptionsAndUsage(int $count): void
    {
        $requests = [];
        $path = tempnam(sys_get_temp_dir(), 'openai-image-');

        try {
            $images = array_slice([
                ImageAsset::fromLocalFile($path, 'image/png'),
                ImageAsset::fromBytes('second reference', 'image/webp'),
            ], 0, $count);
            $request = new ImageRequest('Use these references', 2, ['quality' => 'high', 'output_format' => 'webp'], '3:2', $images);
            file_put_contents($path, 'contents at send time');
            $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), new Model('gpt-image-1.5'));
            $result = $generator->generate($request);
            $this->assertSame('https://api.openai.com/v1/images/edits', $requests[0]['uri']);
            $this->assertSame('Bearer key', $requests[0]['authorization']);
            $body = $requests[0]['body'];
            $this->assertCount($count, $body['images']);
            $this->assertSame('Use these references', $body['prompt']);
            $this->assertSame('gpt-image-1.5', $body['model']);
            $this->assertSame(2, $body['n']);
            $this->assertSame('high', $body['quality']);
            $this->assertSame('1536x1024', $body['size']);

            foreach ($images as $index => $image) {
                $this->assertSame(['image_url' => sprintf('data:%s;base64,%s', $image->getMimeType(), base64_encode($image->getBytes()))], $body['images'][$index]);
            }
            $this->assertSame('first', $result->getImages()[0]->getBytes());
            $this->assertSame('image/webp', $result->getImages()[0]->getMimeType());
            $this->assertSame(5, $result->getUsage()->getPromptTokens());
            $this->assertSame(10, $result->getUsage()->getCompletionTokens());
            $this->assertSame(15, $result->getUsage()->getTotalTokens());
            $this->assertNull($result->getUsage()->getCachedTokens());
            $this->assertEqualsWithDelta(0.000025, (new Pricing('USD', input: 1, output: 2, cachedInput: 1))->estimate($result->getUsage())->amount, 1e-12);
        } finally {
            unlink($path);
        }
    }

    public function testEditingIsGatedByCapabilityNotName(): void
    {
        $requests = [];
        $model = new Model('acme-image', [Capability::VISION, Capability::IMAGE_OUTPUT]);
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), $model);
        $generator->generate(new ImageRequest('Edit', images: [ImageAsset::fromBytes('input', 'image/png')]));
        $this->assertSame('https://api.openai.com/v1/images/edits', $requests[0]['uri']);
        $this->assertSame('acme-image', $requests[0]['body']['model']);
    }

    public function testOversizedDataUrlFailsBeforeHttp(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([], $requests)), new Model('gpt-image-1.5'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('20971520');
        $generator->generate(new ImageRequest('Edit', images: [ImageAsset::fromBytes(str_repeat('a', 15728640), 'image/png')]));
    }

    public function testMissingUsageIsPreserved(): void
    {
        $requests = [];
        $body = json_encode(['data' => [['b64_json' => base64_encode('first')]]], JSON_THROW_ON_ERROR);
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([new Response($body)], $requests)), new Model('custom'));
        $response = $generator->generate('Draw');
        $this->assertSame('first', $response->getImages()[0]->getBytes());
        $this->assertSame('image/png', $response->getImages()[0]->getMimeType());
        $this->assertNull($response->getUsage()->getTotalTokens());
        $this->assertNull($response->getUsage()->getPromptTokens());
        $this->assertNull($response->getUsage()->getCompletionTokens());
        $this->assertNull($response->getUsage()->getCachedTokens());
        $this->assertNull((new Pricing('USD', input: 1, output: 2, cachedInput: 1))->estimate($response->getUsage())->amount);
    }

    public function testStandaloneMultipleImagesAndUsage(): void
    {
        $requests = [];
        $response = (new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), new Model('gpt-image-1.5')))->generate(new ImageRequest('A farm', 2, ['output_format' => 'png']));
        $this->assertCount(2, $response->getImages());
        $this->assertSame('first', $response->getImages()[0]->getBytes());
        $this->assertSame('image/png', $response->getImages()[0]->getMimeType());
        $this->assertSame('https://api.openai.com/v1/images/generations', $requests[0]['uri']);
        $this->assertSame('Bearer key', $requests[0]['authorization']);
        $this->assertSame(2, $requests[0]['body']['n']);
        $this->assertSame('gpt-image-1.5', $requests[0]['body']['model']);
        $this->assertArrayNotHasKey('images', $requests[0]['body']);
        $this->assertSame(15, $response->getUsage()->getTotalTokens());
    }

    public function testImageCountIsNotASamplingParameter(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), new Model('gpt-image-1.5', tunable: false));
        $response = $generator->generate(new ImageRequest('A farm', 2));
        $this->assertCount(2, $response->getImages());
        $this->assertSame(2, $requests[0]['body']['n']);
    }

    public function testImageRetryFailoverAndUsageBoundaries(): void
    {
        $a = [];
        $b = [];
        $collector = new UsageCollector();
        $first = new ImageGenerator(new OpenAiImages('key', $this->client([new Response('', 503), new Response('', 503)], $a)), new Model('gpt-image-1.5'));
        $second = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $b)), new Model('gpt-image-1.5'));
        $generator = new FailoverImageGenerator(new RetryImageGenerator(new ImageUsage($first, $collector), new RetryPolicy(2, 0)), new ImageUsage($second, $collector));
        $generator->generate('Draw');
        $this->assertSame(3, $collector->snapshot()->getRecordCount());
        $this->assertNull($collector->snapshot()->get('total', 'token')->getValue());
        $this->assertSame(15, $collector->snapshot()->get('total', 'token')->getKnownValue());
        $this->assertSame(2, $collector->snapshot()->get('output', 'image')->getKnownValue());
    }

    public function testAspectRatioIsTranslatedToASupportedSize(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images(), $this->images()], $requests)), new Model('gpt-image-1.5'));
        $generator->generate(new ImageRequest('Draw', aspectRatio: '3:2'));
        $generator->generate(new ImageRequest('Draw', aspectRatio: '1:1'));
        $this->assertSame('1536x1024', $requests[0]['body']['size']);
        $this->assertSame('1024x1024', $requests[1]['body']['size']);
    }

    /** @return iterable<string, array{string, ImageRequest}> */
    public static function unsupportedAspectRatios(): iterable
    {
        yield 'unknown ratio' => ['gpt-image-1.5', new ImageRequest('Draw', aspectRatio: '16:9')];
        yield 'former DALL-E ratio' => ['gpt-image-1.5', new ImageRequest('Draw', aspectRatio: '7:4')];
        yield 'conflicting size' => ['gpt-image-1.5', new ImageRequest('Draw', options: ['size' => '1024x1024'], aspectRatio: '1:1')];
    }

    #[DataProvider('unsupportedAspectRatios')]
    public function testUnsupportedAspectRatiosFailBeforeHttp(string $model, ImageRequest $request): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([], $requests)), new Model($model));
        $this->expectException(InvalidArgumentException::class);
        $generator->generate($request);
    }

    public function testResponseFormatIsRejectedAsUnknownOption(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([], $requests)), new Model('gpt-image-1.5'));
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unsupported image option "response_format".');
        $generator->generate(new ImageRequest('Draw', options: ['response_format' => 'url']));
    }

    /** @return iterable<string, array{string}> */
    public static function malformedImageResponses(): iterable
    {
        yield 'invalid base64' => ['{"data":[{"b64_json":"!!!"}]}'];
        yield 'url only' => ['{"data":[{"url":"https://example.test/image.png"}]}'];
        yield 'empty item' => ['{"data":[{}]}'];
        yield 'blank base64' => ['{"data":[{"b64_json":"\\n"}]}'];
        yield 'no data' => ['{"created":1}'];
        yield 'data as an object' => ['{"data":{"a":{"b64_json":"Zmlyc3Q="}}}'];
        yield 'scalar item' => ['{"data":["Zmlyc3Q="]}'];
        yield 'unknown output format' => ['{"data":[{"b64_json":"Zmlyc3Q="}],"output_format":"gif"}'];
        yield 'usage as a string' => ['{"data":[{"b64_json":"Zmlyc3Q="}],"usage":"none"}'];
        yield 'negative usage' => ['{"data":[{"b64_json":"Zmlyc3Q="}],"usage":{"input_tokens":-1}}'];
    }

    #[DataProvider('malformedImageResponses')]
    public function testMalformedImageDataIsNormalized(string $body): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([new Response($body)], $requests)), new Model('gpt-image-1.5'));

        try {
            $generator->generate('Draw');
            $this->fail('Malformed image data must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
        }
    }

    public function testInvalidResponseKeepsTheRequestIdAndTheReportedUsage(): void
    {
        $requests = [];
        $body = json_encode(['data' => [['url' => 'https://example.test/image.png']],
            'usage' => ['input_tokens' => 10, 'output_tokens' => 4000, 'total_tokens' => 4010]], JSON_THROW_ON_ERROR);
        $client = $this->client([new Response($body, 200, ['x-request-id' => 'req_123'])], $requests);
        $collector = new UsageCollector();
        $generator = new ImageUsage(new ImageGenerator(new OpenAiImages('key', $client), new Model('gpt-image-1.5')), $collector);

        try {
            $generator->generate('Draw');
            $this->fail('A response without image data must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame('OpenAiImages', $failure->getProviderId());
            $this->assertSame('req_123', $failure->getRequestId());
            $this->assertSame(10, $failure->getReportedUsage()?->getPromptTokens());
            $this->assertSame(4000, $failure->getReportedUsage()?->getCompletionTokens());
            $this->assertSame(4010, $failure->getReportedUsage()?->getTotalTokens());
        }
        // The billed generation is recorded although no image could be returned.
        $this->assertSame(1, $collector->snapshot()->getRecordCount());
        $this->assertSame(4010, $collector->snapshot()->get('total', 'token')->getValue());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidResponsesWithoutUsableUsage(): iterable
    {
        yield 'no usage' => ['{"data":[]}'];
        yield 'usage as a string' => ['{"data":[],"usage":"none"}'];
        yield 'negative count' => ['{"data":[],"usage":{"input_tokens":-1,"total_tokens":5}}'];
        yield 'fractional count' => ['{"data":[],"usage":{"total_tokens":1.5}}'];
    }

    #[DataProvider('invalidResponsesWithoutUsableUsage')]
    public function testInvalidResponseDoesNotInventUsage(string $body): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([new Response($body)], $requests)), new Model('gpt-image-1.5'));

        try {
            $generator->generate('Draw');
            $this->fail('A response without images must fail.');
        } catch (ProviderException $failure) {
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertNull($failure->getRequestId());
            $this->assertNull($failure->getReportedUsage());
        }
    }

    public function testLineBrokenBase64InputIsSentAsACanonicalDataUrl(): void
    {
        $requests = [];
        $bytes = random_bytes(96);
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), new Model('gpt-image-1.5'));
        $generator->generate(new ImageRequest('Edit', images: [ImageAsset::fromBase64(chunk_split(base64_encode($bytes)), 'image/png')]));
        $this->assertSame('data:image/png;base64,' . base64_encode($bytes), $requests[0]['body']['images'][0]['image_url']);
    }

    public function testComplexityIsSentToGenerations(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), new Model('gpt-image-2.6-flare'));
        $generator->generate(new ImageRequest('Draw', options: ['complexity' => 'low', 'quality' => 'high', 'background' => 'opaque'], aspectRatio: '3:2'));
        $this->assertSame('https://api.openai.com/v1/images/generations', $requests[0]['uri']);
        $body = $requests[0]['body'];
        $this->assertSame('low', $body['complexity']);
        $this->assertSame('high', $body['quality']);
        $this->assertSame('opaque', $body['background']);
        $this->assertSame('1536x1024', $body['size']);
    }

    public function testComplexityIsOmittedByDefault(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), new Model('gpt-image-2.6-flare'));
        $generator->generate(new ImageRequest('Draw', options: ['quality' => 'high']));
        $this->assertSame(['model' => 'gpt-image-2.6-flare', 'prompt' => 'Draw', 'n' => 1, 'quality' => 'high'], $requests[0]['body']);
    }

    public function testComplexityIsSentToEdits(): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([$this->images()], $requests)), new Model('gpt-image-2.6-flare'));
        $generator->generate(new ImageRequest('Edit', options: ['complexity' => 'medium'], images: [ImageAsset::fromBytes('input', 'image/png')]));
        $this->assertSame('https://api.openai.com/v1/images/edits', $requests[0]['uri']);
        $this->assertSame('medium', $requests[0]['body']['complexity']);
    }

    /** @return iterable<string, array{Model, mixed}> */
    public static function rejectedComplexities(): iterable
    {
        yield 'unknown value' => [new Model('gpt-image-2.6-flare'), 'max'];
        yield 'empty string' => [new Model('gpt-image-2.6-flare'), ''];
        yield 'integer' => [new Model('gpt-image-2.6-flare'), 1];
        yield 'boolean' => [new Model('gpt-image-2.6-flare'), true];
        yield 'unsupported by model' => [new Model('gpt-image-2', unsupportedParameters: ['complexity']), 'low'];
        yield 'value restricted by model' => [new Model('gpt-image-2.6-flare', parameterValues: ['complexity' => ['medium', 'high']]), 'low'];
    }

    #[DataProvider('rejectedComplexities')]
    public function testRejectedComplexityFailsBeforeHttp(Model $model, mixed $complexity): void
    {
        $requests = [];
        $generator = new ImageGenerator(new OpenAiImages('key', $this->client([], $requests)), $model);
        $this->expectException(InvalidArgumentException::class);
        $generator->generate(new ImageRequest('Draw', options: ['complexity' => $complexity]));
    }

    private function images(): ResponseInterface
    {
        return new Response(json_encode(['data' => [['b64_json' => base64_encode('first')], ['b64_json' => base64_encode('second')]],
            'usage' => ['input_tokens' => 5, 'input_tokens_details' => ['image_tokens' => 4, 'text_tokens' => 1],
                'output_tokens' => 10, 'total_tokens' => 15]], JSON_THROW_ON_ERROR));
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
