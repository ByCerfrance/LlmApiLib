<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat\Streaming;

enum ChatEventType: string
{
    case TEXT_DELTA = 'text.delta';
    case TOOL_DELTA = 'tool.delta';
    case TOOL_STARTED = 'tool.started';
    case TOOL_COMPLETED = 'tool.completed';
    case COMPLETED = 'completed';
}
