<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Model;

enum Capability: string
{
    case AUDIO = 'audio';
    case DOCUMENT = 'document';
    case IMAGE_OUTPUT = 'image_output';
    case JSON_OUTPUT = 'json_output';
    case JSON_SCHEMA = 'json_schema';
    case REASONING = 'reasoning';
    case TEXT = 'text';
    case TOOLS = 'tools';
    case VIDEO = 'video';
    case VISION = 'vision';
}
