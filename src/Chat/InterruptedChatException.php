<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat;

use ByCerfrance\LlmApiLib\Chat\Conversation\ConversationInterface;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use Override;
use RuntimeException;
use Throwable;

/**
 * Exception thrown when the tool loop stops after provider turns have completed: a tool failed under
 * ToolErrorPolicy::STOP, the iteration limit was reached, or tools were requested but not enabled.
 */
class InterruptedChatException extends RuntimeException implements InterruptedChatInterface
{
    /** @param list<ChatResultInterface> $turns */
    public function __construct(
        string $message,
        private readonly array $turns,
        private readonly ConversationInterface $conversation,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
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
