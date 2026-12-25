<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

use Fastor\Routing\Endpoint;

/** @internal */
final readonly class WebSocketRoute
{
    public function __construct(
        public ?Endpoint $message,
        public ?Endpoint $close,
    ) {}
}
