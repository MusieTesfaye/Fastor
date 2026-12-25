<?php

declare(strict_types=1);

namespace Fastor\WebSocket;

/** What the hub knows about an accepted client. @internal */
final class Client
{
    /** @var list<object> Frames that wait for the one being handled. */
    public array $queue = [];
    public int $queuedBytes = 0;
    public bool $busy = true;
    public bool $gone = false;

    public function __construct(
        public readonly Connection $connection,
        /** The handshake request of the server. */
        public readonly object $raw,
        public readonly array $pathParams,
        public readonly array $attributes,
        public readonly WebSocketRoute $route,
    ) {}
}
