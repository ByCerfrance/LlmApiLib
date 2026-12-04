<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Content;

use ByCerfrance\LlmApiLib\Model\Capability;
use Override;
use RuntimeException;
use Stringable;

readonly class TextContent implements ContentInterface, Stringable
{
    public static function fromFile(mixed $file, array $placeholders = [], ?TextFormat $format = null): self
    {
        if (is_string($file)) {
            // Local regular files only: a stream wrapper (http://, php://, data://, phar://...) never resolves.
            $local = realpath($file);

            if ($local === false || !is_file($local) || !is_readable($local)) {
                throw new RuntimeException('Expected a readable local file.');
            }
            $file = $local;
        }

        $content = match ($debugType = get_debug_type($file)) {
            'string' => @file_get_contents($file),
            'resource (stream)' => stream_get_contents($file, offset: 0),
            default => throw new RuntimeException(sprintf('Unable to get content from a %s', $debugType)),
        };

        if (false === $content) {
            throw new RuntimeException(sprintf('Unable to get content from a %s', $debugType));
        }

        return new self($content, $placeholders, $format);
    }

    public function __construct(
        private string|int|float|Stringable $content,
        private array $placeholders = [],
        private ?TextFormat $format = null,
    ) {
    }

    #[Override]
    public function __toString(): string
    {
        return $this->getContent();
    }

    /**
     * Get content.
     *
     * @return string
     */
    public function getContent(): string
    {
        $replacements = [];

        foreach ($this->placeholders as $key => $value) {
            $replacements[sprintf('{%s}', $key)] = (string)$value;
        }

        // Single pass: a substituted value is never expanded again.
        return strtr((string)$this->content, $replacements);
    }

    /** Local format declaration; null lets the normalizer choose its default. */
    public function getFormat(): ?TextFormat
    {
        return $this->format;
    }

    #[Override]
    public function jsonSerialize(bool $encapsulated = false): array|string
    {
        if (true === $encapsulated) {
            return [
                'type' => 'text',
                'text' => $this->getContent(),
            ];
        }

        return $this->getContent();
    }

    #[Override]
    public function requiredCapabilities(): array
    {
        return [
            Capability::TEXT,
        ];
    }
}
