<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Content;

use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Model\Capability;
use Override;

readonly class ImageContent implements ContentInterface
{
    public function __construct(private ImageAsset $image)
    {
    }

    public function getImage(): ImageAsset
    {
        return $this->image;
    }

    #[Override]
    public function jsonSerialize(bool $encapsulated = false): array
    {
        return ['type' => 'image_url', 'image_url' => ['url' => $this->image->getUrl() ?? sprintf('data:%s;base64,%s', $this->image->getMimeType(), $this->image->getBase64())]];
    }

    #[Override]
    public function requiredCapabilities(): array
    {
        return [Capability::VISION];
    }
}
