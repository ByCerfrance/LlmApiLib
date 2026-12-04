<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

interface ImageProviderInterface extends ProviderInterface
{
    /** @param ProviderImageRequestInterface $request @return ImageResultInterface @throws \RuntimeException On provider failure. */
    public function generate(ProviderImageRequestInterface $request): ImageResultInterface;
}
