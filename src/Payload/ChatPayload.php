<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Payload;

use JsonSerializable;
use Override;

/**
 * Root of a chat request payload, passed through the payload builders.
 *
 * A builder tests `instanceof ChatPayload` to adapt the root only, so that nested arrays such as tool schemas
 * are never rewritten.
 */
readonly class ChatPayload implements JsonSerializable
{
    /** @param array<string, mixed> $payload */
    public function __construct(private array $payload)
    {
    }

    /** @return array<string, mixed> */
    #[Override]
    public function jsonSerialize(): array
    {
        return $this->payload;
    }
}
