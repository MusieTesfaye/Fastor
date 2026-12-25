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
    private static ?Request $current = null;

    public static function set(?Request $request): void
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

    /** Looks through parent coroutines too, so it works inside go(). */
    public static function request(): ?Request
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
}
