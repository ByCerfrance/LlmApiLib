<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Usage\TokenUsageInterface;

interface ImageResultInterface
{
    /** @return non-empty-list<ImageAsset> Generated images, in provider order. */
    public function getImages(): array;

    /** @return TokenUsageInterface Usage for this provider call only. */
    public function getUsage(): TokenUsageInterface;

    /** @return string Configured provider connection ID. */
    public function getProviderId(): string;

    /** @return string Model identifier reported by the provider, or the requested one. */
    public function getModelName(): string;

    /** @return string|null Provider HTTP request identifier, if supplied. */
    public function getRequestId(): ?string;
}
