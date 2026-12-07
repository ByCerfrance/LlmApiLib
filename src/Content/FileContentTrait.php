<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Content;

use RuntimeException;

/** @internal Reads a local file or a stream for the content classes. */
trait FileContentTrait
{
    private static function fileToBase64(string $path, ?string &$mimeType = null): string
    {
        // Local regular files only: a stream wrapper (http://, php://, data://, phar://...) never resolves.
        $local = realpath($path);

        if ($local === false || !is_file($local) || !is_readable($local) || false === ($in = @fopen($local, 'rb'))) {
            // The path is kept out of the message.
            throw new RuntimeException('Expected a readable local file.');
        }

        try {
            return self::streamToBase64($in, $mimeType);
        } finally {
            fclose($in);
        }
    }

    private static function streamToBase64(mixed $in, ?string &$mimeType = null): string
    {
        if (false === extension_loaded('fileinfo')) {
            throw new RuntimeException('Fileinfo extension is required to create a content from a file/stream');
        }

        try {
            $mimeType = mime_content_type($in) ?: $mimeType;

            // Attach Base64 encoder as a READ filter (transform happens while reading)
            $filter = stream_filter_append(
                $in,
                'convert.base64-encode',
                STREAM_FILTER_READ,
                [
                    'line-length' => 0,
                    'line-breaks' => false,
                ]
            ) ?: throw new RuntimeException('Unable to attach Base64 READ filter');

            // Read back → you get Base64 text (not the original binary)
            return stream_get_contents($in, offset: 0) ?: throw new RuntimeException('Failed to read Base64 data');
        } finally {
            !empty($filter) && stream_filter_remove($filter);
        }
    }
}
