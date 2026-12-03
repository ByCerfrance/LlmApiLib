<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

use ByCerfrance\LlmApiLib\Chat\Conversation\Message\MessageInterface;
use ByCerfrance\LlmApiLib\Chat\Conversation\Message\RoleEnum;
use ByCerfrance\LlmApiLib\Content\ContentInterface;
use ByCerfrance\LlmApiLib\Content\JsonContent;
use ByCerfrance\LlmApiLib\Content\TextContent;
use ByCerfrance\LlmApiLib\Model\Capability;
use InvalidArgumentException;
use JsonException;
use Override;

/**
 * Represents the result of a tool execution, formatted as a message.
 */
readonly class ToolResult implements MessageInterface
{
    private ContentInterface $content;
    private string $contentText;

    public function __construct(
        private string $toolCallId,
        string|array|ContentInterface $content,
    ) {
        $this->content = match (true) {
            is_string($content) => new TextContent($content),
            is_array($content) => new JsonContent($content),
            default => $content,
        };

        // A tool message is text: media would only reach the model as its encoded bytes.
        foreach ($this->content->requiredCapabilities() as $capability) {
            if ($capability !== Capability::TEXT) {
                throw new InvalidArgumentException(sprintf(
                    'Tool result content must be text; content requiring "%s" is not supported. Return a path, URL or identifier instead.',
                    $capability->value,
                ));
            }
        }

        // Resolve once during execution, while serialization failures still fall under the tool error policy.
        try {
            $value = $this->content->jsonSerialize();
            $this->contentText = match (true) {
                $value === null => '',
                is_string($value) => $value,
                default => json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            };
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Tool result content is not JSON encodable.', previous: $exception);
        }

        if (is_string($value) && preg_match('//u', $value) !== 1) {
            throw new InvalidArgumentException('Tool result text must be valid UTF-8.');
        }
    }

    public function getToolCallId(): string
    {
        return $this->toolCallId;
    }

    #[Override]
    public function getRole(): RoleEnum
    {
        return RoleEnum::TOOL;
    }

    #[Override]
    public function getContent(): ContentInterface
    {
        return $this->content;
    }

    public function getContentText(): string
    {
        return $this->contentText;
    }

    #[Override]
    public function jsonSerialize(): array
    {
        return [
            'role' => $this->getRole(),
            'tool_call_id' => $this->toolCallId,
            'content' => $this->contentText,
        ];
    }

    #[Override]
    public function requiredCapabilities(): array
    {
        return [Capability::TOOLS];
    }
}
