<?php

declare(strict_types=1);

namespace Fastor\Middleware;

use Fastor\Http\Request;

/**
 * Behind a proxy such as nginx: makes $request->ip() and $request->scheme()
 * those of the client. Anyone can send X-Forwarded headers, so they only count
 * when they come from an address that is listed here.
 */
class TrustedProxyMiddleware
{
    /** @var list<array{string, int}> Address in binary, and how many of its bits matter. */
    private array $proxies = [];

    /** @param list<string> $proxies "127.0.0.1", or ranges such as "10.0.0.0/8" */
    public function __construct(array $proxies)
    {
        foreach ($proxies as $proxy) {
            [$address, $bits] = explode('/', $proxy, 2) + [1 => null];
            $binary = @inet_pton($address);
            $size = $binary === false ? 0 : strlen($binary) * 8;
            if ($binary === false || ($bits !== null && (!ctype_digit($bits) || (int) $bits > $size))) {
                throw new \InvalidArgumentException("Invalid proxy address '$proxy'");
            }
            $this->proxies[] = [$binary, $bits === null ? $size : (int) $bits];
        }
    }

    public function __invoke(Request $request, callable $next): mixed
    {
        $ip = $request->ip();
        if ($ip === null || !$this->isTrusted($ip)) {
            return $next($request);
        }

        // Every proxy appends the address it saw, so only the end of the list is reliable.
        foreach (array_reverse(explode(',', (string) $request->header('x-forwarded-for', ''))) as $address) {
            $address = trim($address);
            if (filter_var($address, FILTER_VALIDATE_IP) === false) {
                break;
            }
            $ip = $address;
            if (!$this->isTrusted($address)) {
                break;
            }
        }
        $schemes = explode(',', (string) $request->header('x-forwarded-proto', ''));
        $scheme = strtolower(trim(end($schemes)));
        $request->setForwarded($ip, $scheme === 'https' || $scheme === 'http' ? $scheme : $request->scheme());

        return $next($request);
    }

    private function isTrusted(string $ip): bool
    {
        $binary = @inet_pton($ip);
        if ($binary === false) {
            return false;
        }
        foreach ($this->proxies as [$proxy, $bits]) {
            $bytes = intdiv($bits, 8);
            $mask = (0xff << (8 - $bits % 8)) & 0xff;
            if (strlen($proxy) === strlen($binary) && strncmp($proxy, $binary, $bytes) === 0
                && ($bits % 8 === 0 || (ord($proxy[$bytes]) & $mask) === (ord($binary[$bytes]) & $mask))) {
                return true;
            }
        }

        return false;
    }
}
