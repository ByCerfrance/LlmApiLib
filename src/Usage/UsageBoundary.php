<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Usage;

/**
 * Accounting method of the records fed to a UsageCollector.
 *
 * PROVIDER and CHAT can count the same turn, so one collector accepts only one of them; IMAGE is compatible with both.
 */
enum UsageBoundary: string
{
    /** One record per provider attempt (ObservedProvider with a UsageObserver). */
    case PROVIDER = 'provider';
    /** One record per returned chat turn (ChatUsage, StreamingChatUsage). */
    case CHAT = 'chat';
    /** One record per standalone image generation (ImageUsage). */
    case IMAGE = 'image';
}
