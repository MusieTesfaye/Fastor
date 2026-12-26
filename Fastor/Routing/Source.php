<?php

declare(strict_types=1);

namespace Fastor\Routing;

/** Where the value of a parameter comes from. @internal */
enum Source
{
    case Path;
    case Query;
    /** Path parameter if the route has one with that name, query otherwise. */
    case PathOrQuery;
    case Header;
    case Cookie;
    case Body;
    /** One field of the body. */
    case BodyField;
    case File;
    case Files;
    case QueryObject;
    /** The value a registered or callable dependency returns. */
    case Dependency;
    /** An instance of a class. */
    case Service;
    case Request;
    case Response;
    case App;
    case BackgroundTasks;
    case Broadcast;
    case Connection;
    case Frame;
    case RawRequest;
    case RawResponse;
    case RawFrame;
    case Fallback;

    public function isInput(): bool
    {
        return match ($this) {
            self::Path, self::Query, self::PathOrQuery, self::Header, self::Cookie, self::Body, self::BodyField, self::File, self::Files, self::QueryObject => true,
            default => false,
        };
    }

    /** False for what is the same for all requests of a worker. */
    public function needsRequest(): bool
    {
        return !in_array($this, [self::Service, self::Dependency, self::App, self::Broadcast, self::Fallback], true);
    }
}
