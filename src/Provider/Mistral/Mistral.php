<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Mistral;

use Berlioz\Http\Message\Uri;
use ByCerfrance\LlmApiLib\Payload\BuilderInterface;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use Override;
use Psr\Http\Message\UriInterface;
use SensitiveParameter;

readonly class Mistral extends AbstractOpenAiCompatible
{
    #[Override]
    protected function createUri(): UriInterface
    {
        return Uri::createFromString('https://api.mistral.ai/v1/chat/completions');
    }

    /** @return iterable<BuilderInterface> */
    #[Override]
    protected function getPayloadBuilders(): iterable
    {
        return [...parent::getPayloadBuilders(), new MistralChatBuilder($this->getLogger())];
    }

    /**
     * Mistral returns the content as a list of chunks when the model reasons.
     *
     * @see https://docs.mistral.ai/inference/conversations/reasoning
     */
    #[Override]
    protected function parseResult(#[SensitiveParameter] array $data, ?string $requestId): ChatResultInterface
    {
        $content = $data['choices'][0]['message']['content'] ?? null;

        if (is_array($content)) {
            $data['choices'][0]['message']['content'] = self::chunksToText($content);
        }

        return parent::parseResult($data, $requestId);
    }

    /**
     * Keeps the answer text of a chunk list; the reasoning trace is not part of the answer.
     *
     * @param array<mixed> $chunks
     */
    protected static function chunksToText(array $chunks): string
    {
        $text = '';

        foreach ($chunks as $chunk) {
            if (is_array($chunk) && ($chunk['type'] ?? null) === 'text' && is_string($chunk['text'] ?? null)) {
                $text .= $chunk['text'];
            }
        }

        return $text;
    }
}
