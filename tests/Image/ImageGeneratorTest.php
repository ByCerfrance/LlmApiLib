<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Image;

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
use ByCerfrance\LlmApiLib\Provider\ImageProviderInterface;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\ImageResultInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequestInterface;
use ByCerfrance\LlmApiLib\Resilience\RetryPolicy;
use ByCerfrance\LlmApiLib\Resilience\RetryRunner;
use ByCerfrance\LlmApiLib\Usage\Measurement;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use ByCerfrance\LlmApiLib\Usage\TokenUsageInterface;
use ByCerfrance\LlmApiLib\Usage\UsageAccumulator;
use ByCerfrance\LlmApiLib\Usage\UsageBoundary;
use ByCerfrance\LlmApiLib\Usage\UsageCollector;
use ByCerfrance\LlmApiLib\Usage\UsageComposite;
use ByCerfrance\LlmApiLib\Usage\UsageRecord;
use ByCerfrance\LlmApiLib\Usage\UsageSnapshot;
use ByCerfrance\LlmApiLib\Usage\UsageTotal;
use InvalidArgumentException;
use Override;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImageGenerator::class)]
#[CoversClass(ImageRequest::class)]
#[UsesClass(FailoverImageGenerator::class)]
#[UsesClass(ImageAsset::class)]
#[UsesClass(ImageResponse::class)]
#[UsesClass(ImageUsage::class)]
#[UsesClass(RetryImageGenerator::class)]
#[UsesClass(Model::class)]
#[UsesClass(NullPromptNormalizer::class)]
#[UsesClass(FailureKind::class)]
#[UsesClass(ImageResult::class)]
#[UsesClass(ProviderException::class)]
#[UsesClass(ProviderImageRequest::class)]
#[UsesClass(RetryPolicy::class)]
#[UsesClass(RetryRunner::class)]
#[UsesClass(Measurement::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(UsageAccumulator::class)]
#[UsesClass(UsageCollector::class)]
#[UsesClass(UsageBoundary::class)]
#[UsesClass(UsageComposite::class)]
#[UsesClass(UsageRecord::class)]
#[UsesClass(UsageSnapshot::class)]
#[UsesClass(UsageTotal::class)]
class ImageGeneratorTest extends TestCase
{
    public function testStringPromptBecomesARequestForTheConfiguredModel(): void
    {
        $received = null;
        $provider = $this->createMock(ImageProviderInterface::class);
        $provider->expects($this->once())->method('generate')->willReturnCallback(
            static function (ProviderImageRequestInterface $request) use (&$received): ImageResultInterface {
                $received = $request;

                return new ImageResult([ImageAsset::fromUrl('https://example.test/image.png')], new TokenUsage(), 'test', 'model');
            },
        );
        $response = (new ImageGenerator($provider, new Model('model')))->generate('Draw a farm');
        $this->assertSame('model', $received->getModel()->getName());
        $this->assertSame('Draw a farm', $received->getRequest()->getPrompt());
        $this->assertSame(1, $received->getRequest()->getCount());
        $this->assertNull($received->getRequest()->getAspectRatio());
        $this->assertSame('https://example.test/image.png', $response->getImages()[0]->getUrl());
    }

    public function testThirdPartyResultFlowsThroughTheGeneratorAndItsDecorators(): void
    {
        $image = ImageAsset::fromBytes('pixels', 'image/png');
        $result = self::thirdPartyResult([$image]);
        $provider = $this->createMock(ImageProviderInterface::class);
        $provider->expects($this->once())->method('generate')->willReturn($result);
        $collector = new UsageCollector();
        $generator = new ImageUsage(
            new RetryImageGenerator(new FailoverImageGenerator(new ImageGenerator($provider, new Model('model')))),
            $collector,
        );
        $response = $generator->generate('Draw a farm');
        $this->assertNotInstanceOf(ImageResult::class, $response->getResult());
        $this->assertSame($result, $response->getResult());
        $this->assertSame([$image], $response->getImages());
        $this->assertSame(3, $response->getUsage()->getTotalTokens());
        $record = $collector->getDetails()?->getRecords()[0];
        $this->assertSame('third-party', $record?->getProviderId());
        $this->assertSame('third-party-model', $record?->getModelName());
    }

    /** @return iterable<string, array{array<mixed>}> */
    public static function invalidThirdPartyImages(): iterable
    {
        $image = ImageAsset::fromBytes('pixels', 'image/png');
        yield 'no image' => [[]];
        yield 'base64 string' => [[base64_encode('pixels')]];
        yield 'mixed elements' => [[$image, null]];
        yield 'map instead of list' => [['first' => $image]];
    }

    /** @param array<mixed> $images */
    #[DataProvider('invalidThirdPartyImages')]
    public function testInvalidThirdPartyResultIsAProviderFailureForTheGeneratorAndItsDecorators(array $images): void
    {
        $provider = $this->createMock(ImageProviderInterface::class);
        $provider->expects($this->once())->method('generate')->willReturn(self::thirdPartyResult($images));
        $provider->method('getId')->willReturn('configured-provider');
        $collector = new UsageCollector();
        $generator = new ImageUsage(
            new RetryImageGenerator(new FailoverImageGenerator(new ImageGenerator($provider, new Model('model'))), new RetryPolicy(3, 0)),
            $collector,
        );

        try {
            $generator->generate('Draw a farm');
            $this->fail('An invalid provider result must not be returned as a success.');
        } catch (ProviderException $failure) {
            $this->assertSame('Invalid image result: expected a non-empty list of ImageAsset.', $failure->getMessage());
            $this->assertSame(FailureKind::INVALID_RESPONSE, $failure->getKind());
            $this->assertSame('configured-provider', $failure->getProviderId());
            $this->assertSame('request-1', $failure->getRequestId());
            $this->assertSame(3, $failure->getReportedUsage()?->getTotalTokens());
        }
        // The billed tokens are recorded, but no image is counted.
        $this->assertSame(1, $collector->snapshot()->getRecordCount());
        $this->assertSame(3, $collector->snapshot()->get('total', 'token')->getKnownValue());
        $this->assertNull($collector->snapshot()->get('output', 'image')->getValue());
    }

    public function testModelWithoutImageOutputIsRejected(): void
    {
        $provider = $this->createMock(ImageProviderInterface::class);
        $provider->expects($this->never())->method('generate');
        $this->expectException(InvalidArgumentException::class);
        (new ImageGenerator($provider, new Model('text', capabilities: [Capability::TEXT])))->generate('Draw');
    }

    public function testAspectRatioIsKept(): void
    {
        $this->assertSame('16:9', (new ImageRequest('Draw', aspectRatio: '16:9'))->getAspectRatio());
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function invalidRequests(): iterable
    {
        yield 'empty prompt' => [['prompt' => ' ']];
        yield 'count' => [['prompt' => 'Draw', 'count' => 0]];
        yield 'reserved option' => [['prompt' => 'Draw', 'options' => ['model' => 'other']]];
        yield 'aspect ratio' => [['prompt' => 'Draw', 'aspectRatio' => 'wide']];
        yield 'zero ratio' => [['prompt' => 'Draw', 'aspectRatio' => '0:1']];
        yield 'ratio with a line break' => [['prompt' => 'Draw', 'aspectRatio' => "16:9\n"]];
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ImageRequest(...$arguments);
    }

    /** @param array<mixed> $images */
    private static function thirdPartyResult(array $images): ImageResultInterface
    {
        return new readonly class ($images) implements ImageResultInterface {
            /** @param array<mixed> $images */
            public function __construct(private array $images)
            {
            }

            #[Override]
            public function getImages(): array
            {
                return $this->images;
            }

            #[Override]
            public function getUsage(): TokenUsageInterface
            {
                return new TokenUsage(1, 2, 3);
            }

            #[Override]
            public function getProviderId(): string
            {
                return 'third-party';
            }

            #[Override]
            public function getModelName(): string
            {
                return 'third-party-model';
            }

            #[Override]
            public function getRequestId(): ?string
            {
                return 'request-1';
            }
        };
    }
}
