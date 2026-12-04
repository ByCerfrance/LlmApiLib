<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Image;

use ByCerfrance\LlmApiLib\Image\ImageAsset;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

#[CoversClass(ImageAsset::class)]
class ImageAssetTest extends TestCase
{
    public function testBase64DataIsKeptAsSupplied(): void
    {
        $base64 = base64_encode('pixels');
        $image = ImageAsset::fromBase64($base64, 'image/png');
        $this->assertSame($base64, $image->getBase64());
        $this->assertSame('pixels', $image->getBytes());
        $this->assertSame('image/png', $image->getMimeType());
        $this->assertNull($image->getUrl());
        $this->assertNull($image->getLocalPath());
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidBase64(): iterable
    {
        yield 'invalid base64' => ['!!!', 'image/png'];
        yield 'empty' => ['', 'image/png'];
        yield 'non-image MIME type' => [base64_encode('pixels'), 'text/plain'];
    }

    #[DataProvider('invalidBase64')]
    public function testInvalidBase64DataIsRejected(string $base64, string $mimeType): void
    {
        $this->expectException(InvalidArgumentException::class);
        ImageAsset::fromBase64($base64, $mimeType);
    }

    public function testBytesAreEncoded(): void
    {
        $image = ImageAsset::fromBytes('pixels', 'image/webp');
        $this->assertSame(base64_encode('pixels'), $image->getBase64());
        $this->assertSame('image/webp', $image->getMimeType());
        $this->assertNull($image->getUrl());
        $this->assertNull($image->getLocalPath());
    }

    public function testUrlIsKeptWithOrWithoutMimeType(): void
    {
        $typed = ImageAsset::fromUrl('https://example.test/image.png', 'image/png');
        $this->assertSame('https://example.test/image.png', $typed->getUrl());
        $this->assertSame('image/png', $typed->getMimeType());
        $this->assertNull($typed->getBase64());
        $this->assertNull($typed->getBytes());
        $this->assertNull($typed->getLocalPath());
        $untyped = ImageAsset::fromUrl('https://example.test/image');
        $this->assertSame('https://example.test/image', $untyped->getUrl());
        $this->assertNull($untyped->getMimeType());
    }

    /** @return iterable<string, array{string, string|null}> */
    public static function invalidUrls(): iterable
    {
        yield 'empty URL' => ['', null];
        yield 'empty URL with MIME type' => ['', 'image/png'];
        yield 'non-image MIME type' => ['https://example.test/page.html', 'text/html'];
    }

    #[DataProvider('invalidUrls')]
    public function testInvalidUrlIsRejected(string $url, ?string $mimeType): void
    {
        $this->expectException(InvalidArgumentException::class);
        ImageAsset::fromUrl($url, $mimeType);
    }

    /** @return iterable<string, array{string}> */
    public static function invalidLocalFileMimeTypes(): iterable
    {
        yield 'non-image MIME type' => ['text/plain'];
        yield 'empty MIME subtype' => ['image/'];
        yield 'MIME parameters' => ['image/png; charset=utf-8'];
    }

    #[DataProvider('invalidLocalFileMimeTypes')]
    public function testLocalFileRequiresAPlainImageMimeType(string $mimeType): void
    {
        $this->expectException(InvalidArgumentException::class);
        ImageAsset::fromLocalFile(__DIR__ . '/../Content/image.png', $mimeType);
    }
}
