<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

enum ProviderStreamEventType: string
{
    case TEXT_DELTA = 'text.delta';
    case TOOL_DELTA = 'tool.delta';
    case TURN_COMPLETED = 'turn.completed';
}
