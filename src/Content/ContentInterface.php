<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Content;

use ByCerfrance\LlmApiLib\Model\CapabilityRequirementInterface;
use JsonSerializable;
use Override;

interface ContentInterface extends CapabilityRequirementInterface, JsonSerializable
{
    /**
     * Serialize the content in the OpenAI chat-completions content shape, which provider builders translate.
     *
     * @param bool $encapsulated True returns the content as a typed part, such as
     *                           `['type' => 'text', 'text' => ...]`, as used inside a list of parts; false returns
     *                           the bare form, a string for plain text. Content that only exists as a typed part
     *                           (image, audio, document) returns it in both cases
     *
     * @return mixed
     */
    #[Override]
    public function jsonSerialize(bool $encapsulated = false): mixed;
}
