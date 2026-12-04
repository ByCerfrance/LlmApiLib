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
use ByCerfrance\LlmApiLib\Provider\ImageProviderInterface;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\ImageResultInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequest;
use ByCerfrance\LlmApiLib\Provider\ProviderImageRequestInterface;
use ByCerfrance\LlmApiLib\Resilience\RetryPolicy;
use ByCerfrance\LlmApiLib\Resilience\RetryRunner;
use ByCerfrance\LlmApiLib\Usage\Measurement;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use ByCerfrance\LlmApiLib\Usage\TokenUsageInterface;
use ByCerfrance\LlmApiLib\Usage\UsageCollector;
use ByCerfrance\LlmApiLib\Usage\UsageComposite;
use ByCerfrance\LlmApiLib\Usage\UsageRecord;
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
#[UsesClass(ImageResult::class)]
#[UsesClass(ProviderImageRequest::class)]
#[UsesClass(RetryPolicy::class)]
#[UsesClass(RetryRunner::class)]
#[UsesClass(Measurement::class)]
#[UsesClass(TokenUsage::class)]
#[UsesClass(UsageCollector::class)]
#[UsesClass(UsageComposite::class)]
#[UsesClass(UsageRecord::class)]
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
        $result = new readonly class ($image) implements ImageResultInterface {
            public function __construct(private ImageAsset $image)
            {
            }

            #[Override]
            public function getImages(): array
            {
                return [$this->image];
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
        $this->assertSame('third-party', $record?->providerId);
        $this->assertSame('third-party-model', $record?->modelName);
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
    }

    /** @param array<string, mixed> $arguments */
    #[DataProvider('invalidRequests')]
    public function testInvalidRequestsAreRejected(array $arguments): void
    {
        $this->expectException(InvalidArgumentException::class);
        new ImageRequest(...$arguments);
    }
}
