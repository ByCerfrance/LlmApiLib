<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Observation;

enum ExecutionPhase: string
{
    case PROVIDER_STARTED = 'provider.started';
    case PROVIDER_COMPLETED = 'provider.completed';
    case PROVIDER_FAILED = 'provider.failed';
    case TOOL_STARTED = 'tool.started';
    case TOOL_COMPLETED = 'tool.completed';
    case TOOL_FAILED = 'tool.failed';
    case TOOL_REUSED = 'tool.reused';
}
