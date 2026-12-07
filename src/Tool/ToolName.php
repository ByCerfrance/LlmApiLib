<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

/** @internal Names under which remote tools are exposed: providers reject a request when one name is refused. */
readonly class ToolName
{
    private const string PATTERN = '/^[a-zA-Z0-9_-]{1,64}$/D';

    /**
     * Whether providers accept the name, so that a tool can be exposed under it.
     */
    public static function isExposable(string $name): bool
    {
        return preg_match(self::PATTERN, $name) === 1;
    }

    /**
     * Name under which a remote tool is exposed: any other character becomes "_", up to 64 characters.
     */
    public static function sanitize(string $name): string
    {
        // A name that is not valid UTF-8 is replaced byte by byte.
        $sanitized = preg_replace('/[^a-zA-Z0-9_-]/u', '_', $name)
            ?? (string) preg_replace('/[^a-zA-Z0-9_-]/', '_', $name);

        return substr($sanitized, 0, 64);
    }
}
