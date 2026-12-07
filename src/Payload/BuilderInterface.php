<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Payload;

use InvalidArgumentException;

interface BuilderInterface
{
    /**
     * Whether this builder transforms the value.
     *
     * PayloadBuilder offers every JsonSerializable object of the payload (the root ChatPayload, a message, a
     * content, a tool...) to each builder, then every array, including the ones the objects resolve to.
     *
     * @param mixed $value JsonSerializable object or array found in the payload
     * @param BuildContext $context Provider and model the payload is built for
     *
     * @return bool
     */
    public function supports(mixed $value, BuildContext $context): bool;

    /**
     * Transform a supported value.
     *
     * Return an array or a scalar to end the processing of an object: the array is then offered to the builders
     * supporting arrays and its items are resolved in turn. Return a JsonSerializable object to let the next
     * builders see it: a root builder returns a ChatPayload so that later builders still recognise the root, as
     * ModelChatBuilder does.
     *
     * @param mixed $value Value accepted by supports()
     * @param BuildContext $context Provider and model the payload is built for
     *
     * @return mixed Array, scalar, null or JsonSerializable replacement
     * @throws InvalidArgumentException If the value cannot be sent to the provider or the model
     */
    public function build(mixed $value, BuildContext $context): mixed;
}
