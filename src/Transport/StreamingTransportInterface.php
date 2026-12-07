<?php

declare(strict_types=1);

namespace ByCerfrance\LlmApiLib\Transport;

use Psr\Http\Message\RequestInterface;
use SensitiveParameter;

interface StreamingTransportInterface
{
    /**
     * @param RequestInterface $request
     * @return StreamingResponseInterface A non-buffering response.
     * @throws \RuntimeException On transport failure; a provider reports it as a transient failure.
     * @throws \LogicException When the transport cannot work on this host, e.g. a missing extension; never retried.
     */
    public function open(#[SensitiveParameter] RequestInterface $request): StreamingResponseInterface;
}
