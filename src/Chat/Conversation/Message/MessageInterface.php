<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Chat\Conversation\Message;

use ByCerfrance\LlmApiLib\Content\ContentInterface;
use ByCerfrance\LlmApiLib\Model\CapabilityRequirementInterface;
use JsonSerializable;

interface MessageInterface extends CapabilityRequirementInterface, JsonSerializable
{
    /**
     * Get role of message.
     *
     * @return Role
     */
    public function getRole(): Role;

    /**
     * Get message content.
     *
     * @return ContentInterface
     */
    public function getContent(): ContentInterface;
}
