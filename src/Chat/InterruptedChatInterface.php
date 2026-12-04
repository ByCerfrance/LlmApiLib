<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat;

use ByCerfrance\LlmApiLib\Chat\Conversation\ConversationInterface;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use Throwable;

/**
 * Failure of a chat execution that had already completed provider turns.
 *
 * Carries what happened before the failure: the turns that were paid for and the history reached.
 */
interface InterruptedChatInterface extends Throwable
{
    /**
     * Get the provider turns completed before the failure.
     *
     * @return list<ChatResultInterface>
     */
    public function getTurns(): array;

    /**
     * Get the conversation reached before the failure.
     *
     * It ends with the results of the tools that completed. After a provider failure it can be sent again as is.
     * After a tool failure, the last assistant message still has invocations without a result.
     *
     * @return ConversationInterface
     */
    public function getConversation(): ConversationInterface;
}
