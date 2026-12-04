<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Mistral;

use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\StreamingTrait;
use ByCerfrance\LlmApiLib\Provider\StreamingChatProviderInterface;

readonly class StreamingMistral extends Mistral implements StreamingChatProviderInterface
{
    use StreamingTrait;

    /** Reasoning turns stream the content as chunk lists: the answer text is emitted, the reasoning is collected. */
    protected function normalizeStreamDelta(array $delta, int $toolCount, array &$state): array
    {
        if (!is_array($delta['content'] ?? null)) {
            return $delta;
        }

        foreach ($delta['content'] as $chunk) {
            if (is_array($chunk) && ($chunk['type'] ?? null) === 'thinking' && is_array($chunk['thinking'] ?? null)) {
                $state['reasoning'] = ($state['reasoning'] ?? '') . self::chunksToText($chunk['thinking']);
            }
        }
        $delta['content'] = self::chunksToText($delta['content']);

        return $delta;
    }

    /** Rebuilds the chunk list of a synchronous answer, so that the reasoning is kept with the tool calls. */
    protected function completeStreamMessage(array $message, array $state): array
    {
        if (($state['reasoning'] ?? '') !== '') {
            $message['content'] = [
                ['type' => 'thinking', 'thinking' => [['type' => 'text', 'text' => $state['reasoning']]]],
                ['type' => 'text', 'text' => $message['content']],
            ];
        }

        return $message;
    }
}
