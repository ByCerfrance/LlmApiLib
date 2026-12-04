<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Google;

use Berlioz\Http\Message\Uri;
use ByCerfrance\LlmApiLib\Payload\BuilderInterface;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use Override;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;

/** Google Gemini's OpenAI compatibility endpoint, not the native Gemini API. */
readonly class Google extends AbstractOpenAiCompatible
{
    #[Override]
    protected function createUri(): UriInterface
    {
        return Uri::createFromString('https://generativelanguage.googleapis.com/v1beta/openai/chat/completions');
    }

    /** @return iterable<BuilderInterface> */
    #[Override]
    protected function getPayloadBuilders(): iterable
    {
        return [...parent::getPayloadBuilders(), new GoogleChatBuilder($this->getParameterPolicy(), $this->getLogger())];
    }

    /**
     * The compatibility endpoint counts thinking tokens in the total only: they are added to the output tokens.
     */
    #[Override]
    protected function parseResult(#[SensitiveParameter] array $data, ?string $requestId): ChatResultInterface
    {
        $usage = is_array($data['usage'] ?? null) ? $data['usage'] : [];
        $prompt = $usage['prompt_tokens'] ?? null;
        $completion = $usage['completion_tokens'] ?? null;
        $total = $usage['total_tokens'] ?? null;

        if (is_int($prompt) && is_int($completion) && is_int($total)
            && $prompt >= 0 && $completion >= 0 && $total > $prompt + $completion) {
            $data['usage']['completion_tokens'] = $total - $prompt;
        }

        return parent::parseResult($data, $requestId);
    }

    /** Gemini streams each tool call whole, without the index used to assemble fragments. */
    #[Override]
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
