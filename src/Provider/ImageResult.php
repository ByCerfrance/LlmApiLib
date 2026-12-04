<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

use ByCerfrance\LlmApiLib\Image\ImageAsset;
use ByCerfrance\LlmApiLib\Usage\TokenUsageInterface;
use InvalidArgumentException;
use Override;

readonly class ImageResult implements ImageResultInterface
{
    /** @param non-empty-list<ImageAsset> $images */
    public function __construct(
        private array $images,
        private TokenUsageInterface $usage,
        private string $providerId,
        private string $modelName,
        private ?string $requestId = null,
    ) {
        if ($images === [] || !array_is_list($images)) {
            throw new InvalidArgumentException('Expected a non-empty image list.');
        }

        foreach ($images as $image) {
            if (!$image instanceof ImageAsset) {
                throw new InvalidArgumentException('Expected ImageAsset results.');
            }
        }
    }

    #[Override]
    public function getImages(): array
    {
        return $this->images;
    }

    #[Override]
    public function getUsage(): TokenUsageInterface
    {
        return $this->usage;
    }

    #[Override]
    public function getProviderId(): string
    {
        return $this->providerId;
    }

    #[Override]
    public function getModelName(): string
    {
        return $this->modelName;
    }

    #[Override]
    public function getRequestId(): ?string
    {
        return $this->requestId;
    }
}
