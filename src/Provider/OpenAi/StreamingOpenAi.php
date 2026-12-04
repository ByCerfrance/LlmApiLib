<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\OpenAi;

use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\StreamingTrait;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;

readonly class StreamingOpenAi extends OpenAi implements StreamingChatProviderInterface
{
    use StreamingTrait;
}
