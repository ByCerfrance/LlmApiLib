<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Google;

use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\StreamingTrait;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;

readonly class StreamingGoogle extends Google implements StreamingChatProviderInterface
{
    use StreamingTrait;

    /** Gemini sends each tool call whole, without the index used to assemble fragments. */
    protected function normalizeStreamDelta(array $delta, int $toolCount, array &$state): array
    {
        $calls = $delta['tool_calls'] ?? null;

        if (!is_array($calls) || !array_is_list($calls)) {
            return $delta;
        }

        foreach ($calls as $position => $call) {
            if (is_array($call) && !isset($call['index'])) {
                $delta['tool_calls'][$position]['index'] = $toolCount + $position;
            }
        }

        return $delta;
    }
}
