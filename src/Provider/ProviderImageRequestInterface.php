<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider;

use ByCerfrance\LlmApiLib\Image\ImageRequestInterface;
use ByCerfrance\LlmApiLib\Model\ModelInterface;

interface ProviderImageRequestInterface
{
    /** @return ModelInterface The model selected by the executor. */
    public function getModel(): ModelInterface;

    /** @return ImageRequestInterface Prompt, image inputs and options after normalization. */
    public function getRequest(): ImageRequestInterface;
}
