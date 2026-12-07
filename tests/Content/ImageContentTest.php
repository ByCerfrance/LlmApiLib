<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Content;

use ByCerfrance\LlmApiLib\Content\ImageContent;
use ByCerfrance\LlmApiLib\Image\ImageAsset;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImageContent::class)]
#[UsesClass(ImageAsset::class)]
class ImageContentTest extends TestCase
{
    public function testGetImageReturnsTheAsset(): void
    {
        $asset = ImageAsset::fromBytes('bytes', 'image/png');

        $this->assertSame($asset, (new ImageContent($asset))->getImage());
    }

    public function testLocalFileIsReadWhenSerialized(): void
    {
        $content = new ImageContent(ImageAsset::fromLocalFile(__DIR__ . '/image.png', 'image/png'));

        $this->assertSame(
            ['type' => 'image_url', 'image_url' => ['url' => 'data:image/png;base64,' . base64_encode(file_get_contents(__DIR__ . '/image.png'))]],
            $content->jsonSerialize(),
        );
    }

    public function testLineBrokenBase64IsSerializedAsACanonicalDataUrl(): void
    {
        $bytes = random_bytes(96);
        $content = new ImageContent(ImageAsset::fromBase64(chunk_split(base64_encode($bytes)), 'image/png'));

        $this->assertSame('data:image/png;base64,' . base64_encode($bytes), $content->jsonSerialize()['image_url']['url']);
    }

    public function testInlineDataAndUrlAreSerializedAsIs(): void
    {
        $this->assertSame(
            'data:image/png;base64,' . base64_encode('pixels'),
            (new ImageContent(ImageAsset::fromBytes('pixels', 'image/png')))->jsonSerialize()['image_url']['url'],
        );
        $this->assertSame(
            'https://example.test/image.png',
            (new ImageContent(ImageAsset::fromUrl('https://example.test/image.png')))->jsonSerialize()['image_url']['url'],
        );
    }
}
