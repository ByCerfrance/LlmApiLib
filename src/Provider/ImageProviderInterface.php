<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

interface ImageProviderInterface extends ProviderInterface
{
    /**
     * @param ProviderImageRequestInterface $request Model and normalized image request.
     * @return ImageResultInterface Generated images, usage and execution metadata.
     * @throws \InvalidArgumentException When the provider rejects the request, its options or the model before sending it.
     * @throws \RuntimeException On provider failure; transport, HTTP and response errors are ProviderExceptions.
     */
    public function generate(ProviderImageRequestInterface $request): ImageResultInterface;
}
