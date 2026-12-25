<?php

declare(strict_types=1);

namespace Fastor\Runtime;

use Fastor\Http\Request;

/**
 * Coroutine-local "current request", behind the request() and response() helpers.
 */
final class Context
{
    private const string KEY = 'fastor.request';

    /** Used only where there are no coroutines (tests, CLI scripts). */
    private static Request|false|null $current = null;

    public static function set(Request|false|null $request): void
    {
        $id = Engine::coroutineId();
        if ($id < 0) {
            self::$current = $request;
            return;
        }

        $context = Engine::coroutineContext($id);
        if ($request === null) {
            unset($context[self::KEY]);
        } else {
            $context[self::KEY] = $request;
        }
    }

    /** The current request, or null when there is none. */
    public static function current(): ?Request
    {
        return self::find() ?: null;
    }

    /** @throws \LogicException Outside of a request, and while a singleton is created. */
    public static function request(): Request
    {
        $request = self::find();
        if ($request === false) {
            throw new \LogicException(
                'A singleton must not use the current request, because all later requests would share it. '
                . 'Register it with provide() instead.'
            );
        }

        return $request ?? throw new \LogicException('There is no current request here.');
    }

    /**
     * Run something that must not depend on the current request.
     *
     * @template T
     * @param \Closure(): T $callback
     * @return T
     */
    public static function detached(\Closure $callback): mixed
    {
        $previous = self::own();
        self::set(false);
        try {
            return $callback();
        } finally {
            self::set($previous);
        }
    }

    /** False while detached. Looks through parent coroutines too, so it works inside go(). */
    private static function find(): Request|false|null
    {
        $id = Engine::coroutineId();
        if ($id < 0) {
            return self::$current;
        }

        while ($id > 0) {
            $request = Engine::coroutineContext($id)[self::KEY] ?? null;
            if ($request !== null) {
                return $request;
            }
            $id = Engine::parentCoroutineId($id);
        }

        return null;
    }

    private static function own(): Request|false|null
    {
        $id = Engine::coroutineId();

        return $id < 0 ? self::$current : Engine::coroutineContext($id)[self::KEY] ?? null;
    }
}
