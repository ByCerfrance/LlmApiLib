<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat\ResponseFormat;

use ByCerfrance\LlmApiLib\Model\Capability;
use Override;

readonly class TextResponseFormat implements ResponseFormatInterface
{
    #[Override]
    public function jsonSerialize(): array
    {
        return ['type' => 'text'];
    }

    #[Override]
    public function requiredCapabilities(): array
    {
        return [
            Capability::TEXT,
        ];
    }
}
