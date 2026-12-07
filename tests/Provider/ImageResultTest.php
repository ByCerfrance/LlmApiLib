<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider;

use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\ImageResultInterface;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImageResult::class)]
#[UsesClass(ImageAsset::class)]
#[UsesClass(TokenUsage::class)]
class ImageResultTest extends TestCase
{
    public function testGettersReturnTheConstructorValues(): void
    {
        $images = [ImageAsset::fromBytes('first', 'image/png'), ImageAsset::fromUrl('https://example.test/second.png')];
        $usage = new TokenUsage(1, 2, 3);
        $result = new ImageResult($images, $usage, 'provider', 'model', 'request-1');
        $this->assertInstanceOf(ImageResultInterface::class, $result);
        $this->assertSame($images, $result->getImages());
        $this->assertSame($usage, $result->getUsage());
        $this->assertSame('provider', $result->getProviderId());
        $this->assertSame('model', $result->getModelName());
        $this->assertSame('request-1', $result->getRequestId());
    }

    public function testRequestIdIsOptional(): void
    {
        $result = new ImageResult([ImageAsset::fromBytes('image', 'image/png')], new TokenUsage(), 'provider', 'model');
        $this->assertNull($result->getRequestId());
    }

    /** @return iterable<string, array{array<mixed>, string}> */
    public static function invalidImageLists(): iterable
    {
        $image = ImageAsset::fromBytes('image', 'image/png');
        yield 'empty list' => [[], 'Expected a non-empty image list.'];
        yield 'map instead of list' => [['first' => $image], 'Expected a non-empty image list.'];
        yield 'list with a gap' => [[1 => $image], 'Expected a non-empty image list.'];
        yield 'base64 string' => [[base64_encode('image')], 'Expected ImageAsset results.'];
        yield 'mixed elements' => [[$image, null], 'Expected ImageAsset results.'];
    }

    /** @param array<mixed> $images */
    #[DataProvider('invalidImageLists')]
    public function testImagesMustBeANonEmptyListOfAssets(array $images, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage($message);
        new ImageResult($images, new TokenUsage(), 'provider', 'model');
    }
}
