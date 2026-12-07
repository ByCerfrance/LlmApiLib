<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Image;

interface ImageGeneratorInterface
{
    /**
     * @param ImageRequestInterface|string $request Strings are the prompt of a single image with default settings.
     * @return ImageResponseInterface Generated images and their usage.
     * @throws \InvalidArgumentException When the request or the model is rejected before the provider is called.
     * @throws \RuntimeException On generation failure; a provider failure is a ProviderException.
     */
    public function generate(ImageRequestInterface|string $request): ImageResponseInterface;
}
