<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Mistral;

use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use ByCerfrance\LlmApiLib\Chat\ToolChoice;
use ByCerfrance\LlmApiLib\Payload\BuildContext;
use ByCerfrance\LlmApiLib\Payload\BuilderInterface;
use ByCerfrance\LlmApiLib\Payload\ChatPayload;
use InvalidArgumentException;
use Override;
use Psr\Log\LoggerInterface;

/**
 * @internal Mistral mappings; incompatible explicit options are rejected, except the unsupported service tier, a
 *     processing preference that is omitted, and the reasoning effort, which Mistral only switches on or off.
 */
readonly class MistralChatBuilder implements BuilderInterface
{
    /** Tool-call field carrying the reasoning chunks of an assistant turn between two requests. */
    public const string REASONING_FIELD = 'mistral_reasoning';

    public function __construct(
        private ?LoggerInterface $logger = null,
    ) {
    }

    #[Override]
    public function supports(mixed $value, BuildContext $context): bool
    {
        return $value instanceof ChatPayload;
    }

    #[Override]
    public function build(mixed $value, BuildContext $context): array
    {
        if (!$value instanceof ChatPayload) {
            throw new InvalidArgumentException('Expected a root chat payload.');
        }
        $payload = $value->jsonSerialize();

        if (isset($payload['max_completion_tokens'])) {
            if (isset($payload['max_tokens'])) {
                throw new InvalidArgumentException('Specify only one maximum token option.');
            }
            $payload['max_tokens'] = $payload['max_completion_tokens'];
            unset($payload['max_completion_tokens']);
        }

        if (isset($payload['max_tokens']) && (!is_int($payload['max_tokens']) || $payload['max_tokens'] < 1)) {
            throw new InvalidArgumentException('Maximum tokens must be a positive integer.');
        }

        if (isset($payload['seed'])) {
            if (isset($payload['random_seed'])) {
                throw new InvalidArgumentException('Specify only one seed option.');
            }
            $payload['random_seed'] = $payload['seed'];
            unset($payload['seed']);
        }

        if (isset($payload['service_tier'])) {
            unset($payload['service_tier']);
            $this->logger?->warning(
                'Unsupported generation parameter omitted.',
                ['parameter' => 'service_tier', 'model' => $context->model?->getName()]
            );
        }
        $effort = $payload['reasoning_effort'] ?? null;

        if ($effort !== null) {
            $requested = $effort instanceof ReasoningEffort ? $effort : ReasoningEffort::tryFrom(is_string($effort) ? $effort : '');

            if ($requested === null) {
                throw new InvalidArgumentException('Mistral reasoning_effort must be a known reasoning effort.');
            }
            // Mistral reasons or does not: every level that asks for reasoning becomes "high".
            $sent = $requested === ReasoningEffort::NONE ? ReasoningEffort::NONE : ReasoningEffort::HIGH;

            if ($sent !== $requested) {
                $this->logger?->warning(
                    'Reasoning effort adjusted to a level the provider supports.',
                    ['requested' => $requested->value, 'sent' => $sent->value, 'model' => $context->model?->getName()]
                );
            }
            $payload['reasoning_effort'] = $sent->value;
        }

        if (($payload['tool_choice'] ?? null) === ToolChoice::REQUIRED || ($payload['tool_choice'] ?? null) === 'required') {
            $payload['tool_choice'] = 'any';
        }

        foreach ($payload['messages'] ?? [] as $index => $message) {
            if (!is_array($message)) {
                continue;
            }

            foreach (is_array($message['content'] ?? null) ? $message['content'] : [] as $position => $part) {
                if (!is_array($part) || ($part['type'] ?? null) !== 'document_url') {
                    continue;
                }
                $document = $part['document_url'] ?? null;

                // Mistral expects the document URL as a string, not as an object with a detail.
                if (is_array($document) && is_string($document['url'] ?? null)) {
                    $payload['messages'][$index]['content'][$position]['document_url'] = $document['url'];
                }
            }

            if (!is_array($message['tool_calls'] ?? null)) {
                continue;
            }
            $reasoning = [];

            foreach ($message['tool_calls'] as $position => $call) {
                if (!is_array($call) || !array_key_exists(self::REASONING_FIELD, $call)) {
                    continue;
                }

                if (is_array($call[self::REASONING_FIELD])) {
                    array_push($reasoning, ...array_values($call[self::REASONING_FIELD]));
                }
                unset($payload['messages'][$index]['tool_calls'][$position][self::REASONING_FIELD]);
            }

            if ($reasoning !== []) {
                // Send the reasoning back where Mistral produced it: in the content, before the answer text.
                $text = $message['content'] ?? null;
                $payload['messages'][$index]['content'] = is_string($text) && $text !== ''
                    ? [...$reasoning, ['type' => 'text', 'text' => $text]]
                    : $reasoning;
            }
        }

        return $payload;
    }
}
