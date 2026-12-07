<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Provider\Mistral;

use ByCerfrance\LlmApiLib\Chat\ReasoningEffort;
use ByCerfrance\LlmApiLib\Payload\BuildContext;
use ByCerfrance\LlmApiLib\Payload\BuilderInterface;
use ByCerfrance\LlmApiLib\Payload\ChatPayload;
use InvalidArgumentException;
use Override;
use Psr\Log\LoggerInterface;

/**
 * @internal Maps the reasoning effort to the two levels Mistral knows. It runs before the model constraints, so
 *     that a model declared with the values Mistral accepts ("high", "none") is checked against the level sent.
 */
readonly class MistralReasoningBuilder implements BuilderInterface
{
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
    public function build(mixed $value, BuildContext $context): ChatPayload
    {
        if (!$value instanceof ChatPayload) {
            throw new InvalidArgumentException('Expected a root chat payload.');
        }
        $payload = $value->jsonSerialize();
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

        // Keep the marker so the following builders still see the root.
        return new ChatPayload($payload);
    }
}
