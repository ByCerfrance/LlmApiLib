<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Model;

interface CapabilityRequirementInterface
{
    /**
     * Required LLM capabilities.
     *
     * @return Capability[]
     */
    public function requiredCapabilities(): array;
}
