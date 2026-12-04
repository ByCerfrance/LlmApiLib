<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

use ByCerfrance\LlmApiLib\Image\ImageRequest;
use ByCerfrance\LlmApiLib\Image\ImageRequestInterface;
use ByCerfrance\LlmApiLib\Model\ModelInterface;
use Override;

readonly class ProviderImageRequest implements ProviderImageRequestInterface
{
    /** @throws \InvalidArgumentException When the request breaks the ImageRequest invariants, whatever its implementation. */
    public function __construct(private ModelInterface $model, private ImageRequestInterface $request)
    {
        new ImageRequest($request->getPrompt(), $request->getCount(), $request->getOptions(), $request->getAspectRatio(), $request->getImages());
    }

    #[Override]
    public function getModel(): ModelInterface
    {
        return $this->model;
    }

    #[Override]
    public function getRequest(): ImageRequestInterface
    {
        return $this->request;
    }
}
