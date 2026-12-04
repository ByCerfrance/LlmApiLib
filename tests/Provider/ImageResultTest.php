<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Provider;

use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Provider\ImageResult;
use ByCerfrance\LlmApiLib\Provider\ImageResultInterface;
use ByCerfrance\LlmApiLib\Usage\TokenUsage;
use PHPUnit\Framework\Attributes\CoversClass;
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
}
