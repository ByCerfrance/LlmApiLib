<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Tool;

use Opis\JsonSchema\SchemaLoader;

/** @internal Isolates a single validation from the configured Opis loader's caches. */
final class ToolSchemaLoader extends SchemaLoader
{
    public static function copyForValidation(SchemaLoader $loader): SchemaLoader
    {
        $copy = clone $loader;
        // The URI cache is a copy-on-write array; the object cache is a SplObjectStorage.
        $copy->dataCache = clone $copy->dataCache;

        return $copy;
    }
}
