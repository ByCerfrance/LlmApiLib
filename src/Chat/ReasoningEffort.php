<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat;

/**
 * Reasoning effort level for reasoning models.
 *
 * Controls how much reasoning the model performs before generating a response.
 *
 * @see https://platform.openai.com/docs/api-reference/chat/create#chat-create-reasoning_effort
 */
enum ReasoningEffort: string
{
    case NONE = 'none';
    case MINIMAL = 'minimal';
    case LOW = 'low';
    case MEDIUM = 'medium';
    case HIGH = 'high';
    case XHIGH = 'xhigh';
}
