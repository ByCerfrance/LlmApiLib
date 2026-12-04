<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Content;

use ByCerfrance\LlmApiLib\Model\CapabilityRequirementInterface;
use JsonSerializable;
use Override;

interface ContentInterface extends CapabilityRequirementInterface, JsonSerializable
{
    #[Override]
    public function jsonSerialize(bool $encapsulated = false): mixed;
}
