<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Ovh;

use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\StreamingTrait;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;

readonly class StreamingOvh extends Ovh implements StreamingChatProviderInterface
{
    use StreamingTrait;
}
