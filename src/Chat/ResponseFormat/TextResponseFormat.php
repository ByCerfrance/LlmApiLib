<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat\ResponseFormat;

use ByCerfrance\LlmApiLib\Model\Capability;
use Override;

class TextResponseFormat implements ResponseFormatInterface
{
    #[Override]
    public function jsonSerialize(): mixed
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
