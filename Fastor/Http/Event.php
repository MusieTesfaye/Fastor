<?php

declare(strict_types=1);

namespace Fastor\Http;

/** One message of $response->events(), when it needs more than data. */
final readonly class Event
{
    /**
     * @param mixed $data Strings are sent as they are, everything else as JSON.
     * @param string|null $event Name to listen for. Browsers use "message" without one.
     * @param string|null $id Sent back in the Last-Event-ID header when the browser reconnects.
     * @param int|null $retry Milliseconds the browser waits before it reconnects.
     */
    public function __construct(
        public mixed $data,
        public ?string $event = null,
        public ?string $id = null,
        public ?int $retry = null,
    ) {
        if (strpbrk($event . $id, "\r\n\0") !== false) {
            throw new \InvalidArgumentException('The name and id of an event must not contain line breaks');
        }
    }

    public function __toString(): string
    {
        $data = is_string($this->data) ? $this->data : Json::encode($this->data);

        return ($this->event === null ? '' : "event: $this->event\n")
            . ($this->id === null ? '' : "id: $this->id\n")
            . ($this->retry === null ? '' : "retry: $this->retry\n")
            . 'data: ' . preg_replace('/\r\n|\r|\n/', "\ndata: ", $data) . "\n\n";
    }
}
