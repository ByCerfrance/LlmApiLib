<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Mistral;

use Berlioz\Http\Message\Uri;
use ByCerfrance\LlmApiLib\Payload\BuilderInterface;
use ByCerfrance\LlmApiLib\Provider\ChatResultInterface;
use ByCerfrance\LlmApiLib\Provider\OpenAiCompatible\AbstractOpenAiCompatible;
use Override;
use Psr\Http\Message\UriInterface;
use RuntimeException;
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
     * The answer text becomes the content. The reasoning that led to tool calls is kept with the first
     * invocation: Mistral calls the tools again unless that reasoning is sent back with them.
     *
     * @see https://docs.mistral.ai/inference/conversations/reasoning
     */
    #[Override]
    protected function parseResult(#[SensitiveParameter] array $data, ?string $requestId): ChatResultInterface
    {
        $finishReason = $data['choices'][0]['finish_reason'] ?? null;

        if ($finishReason === 'error') {
            throw new RuntimeException('Mistral reported a generation error.');
        }

        if ($finishReason === 'model_length') {
            // The context length was reached: a truncation, like the output limit.
            $data['choices'][0]['finish_reason'] = 'length';
        }
        $message = $data['choices'][0]['message'] ?? null;

        if (is_array($message) && is_array($message['content'] ?? null)) {
            $chunks = $message['content'];
            $data['choices'][0]['message']['content'] = self::chunksToText($chunks);
            $reasoning = array_values(array_filter(
                $chunks,
                static fn (mixed $chunk): bool => is_array($chunk) && ($chunk['type'] ?? null) === 'thinking',
            ));

            if ($reasoning !== [] && is_array($message['tool_calls'][0] ?? null)) {
                $data['choices'][0]['message']['tool_calls'][0][MistralChatBuilder::REASONING_FIELD] = $reasoning;
            }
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
