<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Schema\Experimental\ServerCard;

use Mcp\Schema\Exception\InvalidArgumentException;

/**
 * @internal
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class DiscoveryUrl
{
    public static function origin(string $url, bool $allowLoopbackHttp = false): string
    {
        if (preg_match('/[\x00-\x20\x7f\\\\{}]/', $url) || !\is_array($parts = parse_url($url))
            || !isset($parts['scheme'], $parts['host'])
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('Expected an absolute discovery URL without credentials or a fragment.');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if (!preg_match('/\A[a-z0-9.-]+\z/D', $host)
            && !(str_starts_with($host, '[') && str_ends_with($host, ']') && filter_var(substr($host, 1, -1), \FILTER_VALIDATE_IP, \FILTER_FLAG_IPV6))) {
            throw new InvalidArgumentException('Invalid discovery URL host.');
        }

        if ('https' !== $scheme && !('http' === $scheme && $allowLoopbackHttp && \in_array($host, ['localhost', '127.0.0.1', '[::1]'], true))) {
            throw new InvalidArgumentException('Discovery URLs must use HTTPS except on loopback.');
        }

        $defaultPort = 'https' === $scheme ? 443 : 80;
        $port = $parts['port'] ?? $defaultPort;

        return $scheme.'://'.$host.($port === $defaultPort ? '' : ':'.$port);
    }
}
