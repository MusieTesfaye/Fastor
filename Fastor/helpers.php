<?php

use Fastor\App;

if (!function_exists('app')) {
    /**
     * Get the App instance.
     *
     * @return App
     */
    function app(): \Fastor\App
    {
        return \Fastor\App::getInstance();
    }
}

if (!function_exists('cache')) {
    /**
     * Get the Cache configurator instance.
     *
     * @return \Fastor\Cache\CacheConfigurator
     */
    function cache(): \Fastor\Cache\CacheConfigurator
    {
        return app()->cache();
    }
}

if (!function_exists('env')) {
    /**
     * Gets the value of an environment variable.
     *
     * @param string $key
     * @param mixed $default
     * @return mixed
     */
    function env(string $key, mixed $default = null): mixed
    {
        $value = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);

        if ($value === false) {
            return $default;
        }

        $value = (string) $value;

        switch (strtolower($value)) {
            case 'true':
            case '(true)':
                return true;
            case 'false':
            case '(false)':
                return false;
            case 'empty':
            case '(empty)':
                return '';
            case 'null':
            case '(null)':
                return null;
        }

        if (($valueLength = strlen($value)) > 1 && $value[0] === '"' && $value[$valueLength - 1] === '"') {
            return substr($value, 1, -1);
        }

        return $value;
    }
}

if (!function_exists('abort')) {
    /**
     * Stop the request with an HTTP error.
     */
    function abort(int $code, string $message = ''): never
    {
        throw new \Fastor\Exceptions\HttpException($code, $message);
    }
}
if (!function_exists('request')) {
    /**
     * Get the current Request instance.
     */
    function request(): \Fastor\Http\Request
    {
        return \Fastor\Runtime\Context::request()
            ?? throw new \LogicException('request() was called outside of a request');
    }
}

if (!function_exists('response')) {
    /**
     * Get the current Response instance.
     */
    function response(): \Fastor\Http\Response
    {
        return request()->scope->response;
    }
}

if (!function_exists('cpu_count')) {
    /**
     * Get the number of CPU cores.
     */
    function cpu_count(): int
    {
        return \Fastor\Runtime\Engine::cpuCount();
    }
}
