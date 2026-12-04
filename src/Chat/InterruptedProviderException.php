<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat;

use ByCerfrance\LlmApiLib\Chat\Conversation\ConversationInterface;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use ByCerfrance\LlmApiLib\Provider\ProviderException;
use Override;

/**
 * Provider failure on a later turn of a chat execution.
 *
 * Keeps the kind and metadata of the original failure, available as the previous exception.
 */
class InterruptedProviderException extends ProviderException implements InterruptedChatInterface
{
    /** @param list<ChatResultInterface> $turns */
    public function __construct(
        ProviderException $failure,
        private readonly array $turns,
        private readonly ConversationInterface $conversation,
    ) {
        parent::__construct(
            $failure->getMessage(),
            $failure->getCode(),
            $failure,
            $failure->getKind(),
            $failure->getRetryAfterMs(),
            $failure->getRequestId(),
            $failure->getProviderId(),
            $failure->getReportedUsage(),
            $failure->getFinishReason(),
            $failure->getProviderReason(),
            $failure->getProviderParameter(),
        );
    }

    #[Override]
    public function getTurns(): array
    {
        return $this->turns;
    }

    #[Override]
    public function getConversation(): ConversationInterface
    {
        return $this->conversation;
    }
}
