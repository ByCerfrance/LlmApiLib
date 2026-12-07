<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat\Conversation\Message;

use JsonSerializable;
use Override;

enum RoleEnum: string implements JsonSerializable
{
    case USER = 'user';
    case ASSISTANT = 'assistant';
    case SYSTEM = 'system';
    case TOOL = 'tool';

    /** Kept so that PayloadBuilder, which resolves JsonSerializable values only, gives builders the role as a string. */
    #[Override]
    public function jsonSerialize(): string
    {
        return $this->value;
    }
}
