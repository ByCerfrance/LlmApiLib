<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tests\Image;

use ByCerfrance\LlmApiLib\Image\ImageAsset;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use RuntimeException;

#[CoversClass(ImageAsset::class)]
class ImageAssetTest extends TestCase
{
    public function testClassCannotBeExtended(): void
    {
        $this->assertTrue((new ReflectionClass(ImageAsset::class))->isFinal());
    }

    public function testCanonicalBase64DataIsKeptAsSupplied(): void
    {
        $base64 = base64_encode('pixels');
        $image = ImageAsset::fromBase64($base64, 'image/png');
        $this->assertSame($base64, $image->getBase64());
        $this->assertSame('pixels', $image->getBytes());
        $this->assertSame('image/png', $image->getMimeType());
        $this->assertNull($image->getUrl());
        $this->assertNull($image->getLocalPath());
    }

    /** @return iterable<string, array{string}> */
    public static function nonCanonicalBase64(): iterable
    {
        $base64 = base64_encode('some pixels of an image');
        yield 'MIME line breaks' => [chunk_split($base64, 8)];
        yield 'spaces and tabs' => [' ' . substr($base64, 0, 6) . "\t" . substr($base64, 6) . ' '];
        yield 'missing padding' => [rtrim(base64_encode('some pixels of an image..'), '=')];
    }

    #[DataProvider('nonCanonicalBase64')]
    public function testBase64DataIsNormalizedToItsCanonicalForm(string $base64): void
    {
        $image = ImageAsset::fromBase64($base64, 'image/png');
        $this->assertNotSame($base64, $image->getBase64());
        $this->assertSame(base64_encode($image->getBytes()), $image->getBase64());
        $this->assertStringStartsWith('some pixels of an image', $image->getBytes());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidBase64(): iterable
    {
        yield 'invalid base64' => ['!!!'];
        yield 'empty' => [''];
        yield 'space only' => [' '];
        yield 'line break only' => ["\r\n"];
        yield 'padding only' => ['='];
        yield 'data URL' => ['data:image/png;base64,' . base64_encode('pixels')];
    }

    #[DataProvider('invalidBase64')]
    public function testInvalidOrEmptyBase64DataIsRejected(string $base64): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected non-empty, valid base64 image data.');
        ImageAsset::fromBase64($base64, 'image/png');
    }

    public function testBytesAreEncoded(): void
    {
        $image = ImageAsset::fromBytes('pixels', 'image/webp');
        $this->assertSame(base64_encode('pixels'), $image->getBase64());
        $this->assertSame('image/webp', $image->getMimeType());
        $this->assertNull($image->getUrl());
        $this->assertNull($image->getLocalPath());
    }

    /** @return iterable<string, array{string}> */
    public static function urls(): iterable
    {
        yield 'https' => ['https://example.test/image.png?size=1&v=%20'];
        yield 'data URL' => ['data:image/png;base64,' . base64_encode('pixels')];
        yield 'cloud storage' => ['gs://bucket/image.png'];
    }

    #[DataProvider('urls')]
    public function testUrlIsKeptWithOrWithoutMimeType(string $url): void
    {
        $typed = ImageAsset::fromUrl($url, 'image/png');
        $this->assertSame($url, $typed->getUrl());
        $this->assertSame('image/png', $typed->getMimeType());
        $this->assertNull($typed->getBase64());
        $this->assertNull($typed->getBytes());
        $this->assertNull($typed->getLocalPath());
        $untyped = ImageAsset::fromUrl($url);
        $this->assertSame($url, $untyped->getUrl());
        $this->assertNull($untyped->getMimeType());
    }

    /** @return iterable<string, array{string}> */
    public static function invalidUrls(): iterable
    {
        yield 'empty' => [''];
        yield 'space only' => [' '];
        yield 'tab only' => ["\t"];
        yield 'inner space' => ['https://example.test/my image.png'];
        yield 'surrounding space' => [' https://example.test/image.png'];
        yield 'line break' => ["https://example.test/image.png\n"];
        yield 'header injection' => ["https://example.test/image.png\r\nX-Header: value"];
        yield 'NUL byte' => ["https://example.test/image.png\0"];
        yield 'delete character' => ["https://example.test/image\x7f.png"];
    }

    #[DataProvider('invalidUrls')]
    public function testEmptyOrMalformedUrlIsRejected(string $url): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Expected a non-empty image URL without whitespace or control characters.');
        ImageAsset::fromUrl($url, 'image/png');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidMimeTypes(): iterable
    {
        yield 'non-image MIME type' => ['text/plain'];
        yield 'empty' => [''];
        yield 'empty MIME subtype' => ['image/'];
        yield 'wildcard' => ['image/*'];
        yield 'MIME parameters' => ['image/png; charset=binary'];
        yield 'smuggled data URL' => ['image/png;base64,ZXZpbA==;x'];
        yield 'trailing space' => ['image/png '];
        yield 'trailing line break' => ["image/png\n"];
        yield 'header injection' => ["image/png\r\nX: y"];
        yield 'upper-case type' => ['IMAGE/png'];
    }

    #[DataProvider('invalidMimeTypes')]
    public function testEverySourceRequiresAPlainImageMimeType(string $mimeType): void
    {
        $sources = [
            static fn (): ImageAsset => ImageAsset::fromBase64(base64_encode('pixels'), $mimeType),
            static fn (): ImageAsset => ImageAsset::fromBytes('pixels', $mimeType),
            static fn (): ImageAsset => ImageAsset::fromUrl('https://example.test/image.png', $mimeType),
            static fn (): ImageAsset => ImageAsset::fromLocalFile(__DIR__ . '/../Content/image.png', $mimeType),
        ];

        foreach ($sources as $source) {
            try {
                $source();
                $this->fail('An invalid image MIME type must be rejected.');
            } catch (InvalidArgumentException $failure) {
                $this->assertSame('Expected an image MIME type such as "image/png", without parameters.', $failure->getMessage());
            }
        }
    }

    public function testImageSubtypesWithPunctuationAreAccepted(): void
    {
        foreach (['image/svg+xml', 'image/vnd.microsoft.icon', 'image/x-icon'] as $mimeType) {
            $this->assertSame($mimeType, ImageAsset::fromBytes('pixels', $mimeType)->getMimeType());
        }
    }

    public function testLocalPathWithANulByteIsAnUnreadableFile(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Expected a readable local image file.');
        ImageAsset::fromLocalFile(__DIR__ . "/../Content/image.png\0.txt", 'image/png');
    }
}
