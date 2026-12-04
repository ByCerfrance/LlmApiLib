<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Image;

use ByCerfrance\LlmApiLib\Provider\ImageResultInterface;
use ByCerfrance\LlmApiLib\Usage\TokenUsageInterface;
use Override;

readonly class ImageResponse implements ImageResponseInterface
{
    public function __construct(private ImageResultInterface $result)
    {
    }

    #[Override]
    public function getImages(): array
    {
        return $this->result->getImages();
    }

    #[Override]
    public function getUsage(): TokenUsageInterface
    {
        return $this->result->getUsage();
    }

    #[Override]
    public function getResult(): ImageResultInterface
    {
        return $this->result;
    }
}
