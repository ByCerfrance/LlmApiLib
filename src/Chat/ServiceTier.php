<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat;

/**
 * Service tier for the API request.
 *
 * Controls the processing priority and pricing tier.
 *
 * @see https://platform.openai.com/docs/api-reference/chat/create#chat-create-service_tier
 */
enum ServiceTier: string
{
    case AUTO = 'auto';
    case DEFAULT = 'default';
    case FLEX = 'flex';
    case PRIORITY = 'priority';
}
