<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Content;

use Berlioz\Http\Message\Uri;
use ByCerfrance\LlmApiLib\Content\ImageUrlContent;
use ByCerfrance\LlmApiLib\Model\Capability;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\Attributes\UsesClass;
use PHPUnit\Framework\TestCase;
use RuntimeException;

#[CoversClass(ImageUrlContent::class)]
#[UsesClass(Capability::class)]
class ImageUrlContentTest extends TestCase
{
    public function testFromGdImage(): void
    {
        $content = ImageUrlContent::fromGdImage(imagecreatetruecolor(10, 10), format: 'png');

        $this->assertStringStartsWith(
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAIAAAACUFjqAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADUlEQVQYlWNgGAWkAwABNgABxYufBwAAAABJRU5ErkJggg==',
            $content->getUrl(),
        );
    }

    public function testFromGdImageWithResizement(): void
    {
        $content = ImageUrlContent::fromGdImage(imagecreatetruecolor(100, 100), maxSize: 10, format: 'png');

        $this->assertEquals(
            'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAoAAAAKCAIAAAACUFjqAAAACXBIWXMAAA7EAAAOxAGVKw4bAAAADUlEQVQYlWNgGAWkAwABNgABxYufBwAAAABJRU5ErkJggg==',
            $content->getUrl(),
        );
    }

    #[TestWith([40, 20, 100])]
    #[TestWith([100, 50, 100])]
    #[TestWith([50, 100, 100])]
    public function testFromGdImageDoesNotEnlargeImageWithinMaxSize(int $width, int $height, int $maxSize): void
    {
        $content = ImageUrlContent::fromGdImage(imagecreatetruecolor($width, $height), maxSize: $maxSize, format: 'png');

        [$encodedWidth, $encodedHeight] = getimagesize((string) $content->getUrl());
        $this->assertSame([$width, $height], [$encodedWidth, $encodedHeight]);
    }

    public function testFromGdImageWithResizeDoesNotDestroyOriginalImage(): void
    {
        $original = imagecreatetruecolor(200, 150);

        $content = ImageUrlContent::fromGdImage($original, maxSize: 10, format: 'png');
        [$width, $height] = getimagesize((string) $content->getUrl());
        $this->assertSame([10, 8], [$width, $height]);

        // The caller's image must remain usable after the call
        $this->assertSame(200, imagesx($original));
        $this->assertSame(150, imagesy($original));
    }

    public function testFromFile(): void
    {
        $content = ImageUrlContent::fromFile(__DIR__ . '/image.png');

        $this->assertEquals(
            $expected = 'data:image/png;base64,' . base64_encode(file_get_contents(__DIR__ . '/image.png')),
            $content->getUrl(),
        );

        $content = ImageUrlContent::fromFile(fopen(__DIR__ . '/image.png', 'r'));

        $this->assertEquals(
            $expected,
            $content->getUrl(),
        );
    }

    #[TestWith(['data://image/png;base64,c2VjcmV0'])]
    #[TestWith([__DIR__ . '/missing.png'])]
    #[TestWith([__DIR__])]
    public function testFromFileRejectsAnythingButAReadableLocalFile(string $path): void
    {
        try {
            ImageUrlContent::fromFile($path);
            $this->fail('Only readable local files are accepted.');
        } catch (RuntimeException $failure) {
            $this->assertSame('Expected a readable local file.', $failure->getMessage());
        }
    }

    public function testFromGdImageRejectsUnknownFormat(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Unsupported image format "bmp"');
        ImageUrlContent::fromGdImage(imagecreatetruecolor(10, 10), format: 'bmp');
    }

    public function testGetUrl(): void
    {
        $content = new ImageUrlContent(url: 'https://bycerfrance.fr');
        $this->assertEquals('https://bycerfrance.fr', $content->getUrl());

        $content = new ImageUrlContent(url: $expected = Uri::createFromString('https://bycerfrance.fr'));
        $this->assertSame($expected, $content->getUrl());
    }

    public function testGetDetail(): void
    {
        $content = new ImageUrlContent(url: 'https://bycerfrance.fr', detail: 'foo');
        $this->assertEquals('foo', $content->getDetail());

        $content = new ImageUrlContent(url: 'https://bycerfrance.fr');
        $this->assertNull($content->getDetail());
    }

    public function testJsonSerialize(): void
    {
        $content = new ImageUrlContent(url: 'https://bycerfrance.fr', detail: 'foo');
        $this->assertEquals(
            [
                'image_url' => [
                    'url' => 'https://bycerfrance.fr',
                    'detail' => 'foo',
                ],
                'type' => 'image_url',
            ],
            $content->jsonSerialize()
        );
    }

    public function testRequiredCapabilities(): void
    {
        $content = new ImageUrlContent(url: 'https://bycerfrance.fr');

        $this->assertEquals(
            [Capability::VISION],
            $content->requiredCapabilities(),
        );
    }
}
