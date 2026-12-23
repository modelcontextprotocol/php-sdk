<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Server\Experimental\ServerCard;

use Mcp\Schema\Experimental\ServerCard\AiCatalog;
use Mcp\Schema\Experimental\ServerCard\ServerCard;
use Mcp\Server\Exception\InvalidArgumentException;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Message\StreamFactoryInterface;

/**
 * Publishes one registered Server Card through a domain AI Catalog.
 *
 * @experimental
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class ServerCardDiscovery
{
    private readonly ?string $cardPath;
    private readonly string $catalogJson;
    private readonly string $cardJson;

    public function __construct(ServerCard $card, string $endpoint, string $identifier, bool $inline = false)
    {
        $origin = self::origin($endpoint);
        if ('' === trim($identifier)) {
            throw new InvalidArgumentException('The Server Card catalog identifier must not be empty.');
        }

        $path = (string) parse_url($endpoint, \PHP_URL_PATH);
        $this->cardPath = $inline ? null : rtrim($path, '/').'/server-card';
        $entry = ['identifier' => $identifier, 'type' => ServerCard::MEDIA_TYPE];
        $entry += $inline ? ['data' => $card] : ['url' => $origin.$this->cardPath];
        $this->catalogJson = json_encode(['specVersion' => '1.0', 'entries' => [$entry]], \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
        $this->cardJson = json_encode($card, \JSON_THROW_ON_ERROR | \JSON_UNESCAPED_SLASHES);
    }

    /**
     * @internal
     */
    public function respond(ServerRequestInterface $request, ResponseFactoryInterface $responses, StreamFactoryInterface $streams): ?ResponseInterface
    {
        $path = $request->getUri()->getPath();
        $document = match ($path) {
            AiCatalog::WELL_KNOWN_PATH => [$this->catalogJson, AiCatalog::MEDIA_TYPE],
            $this->cardPath => [$this->cardJson, ServerCard::MEDIA_TYPE],
            default => null,
        };
        if (null === $document) {
            return null;
        }

        $response = $responses->createResponse()
            ->withHeader('Access-Control-Allow-Origin', '*')
            ->withHeader('Access-Control-Allow-Methods', 'GET')
            ->withHeader('Access-Control-Allow-Headers', 'Content-Type, If-None-Match')
            ->withHeader('Access-Control-Expose-Headers', 'ETag');

        if ('OPTIONS' === $request->getMethod()) {
            return $response->withStatus(204);
        }
        if ('GET' !== $request->getMethod()) {
            return $response->withStatus(405)->withHeader('Allow', 'GET, OPTIONS');
        }

        [$json, $mediaType] = $document;
        $etag = '"'.hash('sha256', $json).'"';
        $response = $response
            ->withHeader('Cache-Control', 'public, max-age=3600')
            ->withHeader('ETag', $etag);
        $condition = trim($request->getHeaderLine('If-None-Match'));
        if ('*' === $condition || self::matches($condition, $etag)) {
            return $response->withStatus(304);
        }

        return $response->withHeader('Content-Type', $mediaType)->withBody($streams->createStream($json));
    }

    private static function origin(string $endpoint): string
    {
        $parts = parse_url($endpoint);
        if (!\is_array($parts) || !isset($parts['scheme'], $parts['host']) || isset($parts['user']) || isset($parts['fragment'])) {
            throw new InvalidArgumentException('The Server Card endpoint must be an absolute URL without credentials or a fragment.');
        }

        $scheme = strtolower($parts['scheme']);
        $host = strtolower($parts['host']);
        if ('https' !== $scheme && !('http' === $scheme && \in_array($host, ['localhost', '127.0.0.1', '[::1]'], true))) {
            throw new InvalidArgumentException('The Server Card endpoint must use HTTPS except on loopback.');
        }

        $port = $parts['port'] ?? null;

        return $scheme.'://'.$host.(null === $port || $port === ('https' === $scheme ? 443 : 80) ? '' : ':'.$port);
    }

    private static function matches(string $condition, string $etag): bool
    {
        $tag = '(?:W/)?"[\x21\x23-\x7e\x80-\xff]*"';
        if (!preg_match('~\A'.$tag.'(?:[ \t]*,[ \t]*'.$tag.')*\z~', $condition)) {
            return false;
        }

        preg_match_all('~'.$tag.'~', $condition, $matches);

        return \in_array($etag, $matches[0], true) || \in_array('W/'.$etag, $matches[0], true);
    }
}
