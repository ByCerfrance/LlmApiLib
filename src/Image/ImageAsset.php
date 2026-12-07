<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Image;

use InvalidArgumentException;
use RuntimeException;

final readonly class ImageAsset
{
    /**
     * Create inline image data without interpreting the bytes or fetching a URL.
     *
     * @throws InvalidArgumentException For empty data or an invalid image MIME type.
     */
    public static function fromBytes(string $bytes, string $mimeType): self
    {
        if ($bytes === '') {
            throw new InvalidArgumentException('Expected non-empty image data.');
        }

        return new self($mimeType, base64_encode($bytes));
    }

    /**
     * Retain a local regular file path; its contents are read only when requested.
     * Stream wrappers and remote URLs are not accepted.
     *
     * @throws InvalidArgumentException For an invalid image MIME type.
     * @throws RuntimeException When the local file cannot be read.
     */
    public static function fromLocalFile(string $path, string $mimeType): self
    {
        // realpath() throws a ValueError for a path holding a NUL byte.
        $local = str_contains($path, "\0") ? false : realpath($path);

        if ($local === false || !is_file($local) || !is_readable($local)) {
            throw new RuntimeException('Expected a readable local image file.');
        }

        return new self($mimeType, localPath: $local);
    }

    /**
     * Keep inline base64 image data in its canonical form: line breaks and spaces are removed, padding is restored.
     *
     * @throws InvalidArgumentException For invalid base64 data, data that decodes to nothing, or an invalid image MIME type.
     */
    public static function fromBase64(string $base64, string $mimeType): self
    {
        $bytes = base64_decode(str_replace([' ', "\t", "\r", "\n"], '', $base64), true);

        if ($bytes === false || $bytes === '') {
            throw new InvalidArgumentException('Expected non-empty, valid base64 image data.');
        }

        return new self($mimeType, base64_encode($bytes));
    }

    /**
     * Reference an image by URL; the URL is never fetched and its scheme is not checked.
     *
     * @param string|null $mimeType Image MIME type, or null when unknown.
     * @throws InvalidArgumentException For an empty URL, a URL holding whitespace or control characters, or an invalid image MIME type.
     */
    public static function fromUrl(string $url, ?string $mimeType = null): self
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7f]/', $url) === 1) {
            throw new InvalidArgumentException('Expected a non-empty image URL without whitespace or control characters.');
        }

        return new self($mimeType, url: $url);
    }

    private function __construct(
        private ?string $mimeType,
        private ?string $base64 = null,
        private ?string $url = null,
        private ?string $localPath = null,
    ) {
        // The named constructors pass exactly one source, which they have already checked.
        if ($mimeType !== null && preg_match('~^image/[a-zA-Z0-9][a-zA-Z0-9.+-]*$~D', $mimeType) !== 1) {
            throw new InvalidArgumentException('Expected an image MIME type such as "image/png", without parameters.');
        }
    }

    /** @return string|null Image MIME type; null only for a URL of unknown type. */
    public function getMimeType(): ?string
    {
        return $this->mimeType;
    }

    /** @return string|null URL reference, or null for inline data and local files. */
    public function getUrl(): ?string
    {
        return $this->url;
    }

    /** @return string|null Absolute local file path, or null for inline data and URLs. */
    public function getLocalPath(): ?string
    {
        return $this->localPath;
    }

    /**
     * @return string|null Non-empty image bytes, or null for a URL.
     * @throws RuntimeException When a local file is missing, unreadable or empty at read time.
     */
    public function getBytes(): ?string
    {
        if ($this->localPath !== null) {
            clearstatcache(true, $this->localPath);

            if (!is_file($this->localPath) || !is_readable($this->localPath)) {
                throw new RuntimeException('Expected a readable local image file.');
            }
            $bytes = @file_get_contents($this->localPath);

            if ($bytes === false || $bytes === '') {
                throw new RuntimeException('Unable to read non-empty local image data.');
            }

            return $bytes;
        }

        return $this->base64 === null ? null : base64_decode($this->base64, true);
    }

    /**
     * @return string|null Canonical base64 data (no whitespace, padded), or null for a URL.
     * @throws RuntimeException When a local file is missing, unreadable or empty at read time.
     */
    public function getBase64(): ?string
    {
        return $this->localPath === null ? $this->base64 : base64_encode($this->getBytes());
    }
}
