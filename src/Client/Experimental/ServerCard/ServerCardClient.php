<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Client\Experimental\ServerCard;

use Mcp\Client\Exception\InvalidArgumentException;
use Mcp\Client\Exception\RequestException;
use Mcp\Schema\Exception\InvalidArgumentException as SchemaInvalidArgumentException;
use Mcp\Schema\Experimental\ServerCard\AiCatalog;
use Mcp\Schema\Experimental\ServerCard\ServerCard;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\UriInterface;

/**
 * @experimental
 *
 * @phpstan-type Unmodified array{notModified: true, etag: string, cacheControl: ?string}
 * @phpstan-type FetchedCard array{notModified: false, card: ServerCard, trustedOrigin: ?string, etag: ?string, cacheControl: ?string}
 * @phpstan-type DiscoveryEntry array{identifier: string, card: ServerCard, trustedOrigin: ?string}|array{identifier: string, error: InvalidArgumentException|RequestException}
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class ServerCardClient
{
    /**
     * Use a dedicated HTTP client that does not send credentials.
     *
     * @param bool $clientDoesNotFollowRedirects Set only if the supplied client verifies TLS and never follows redirects
     */
    public function __construct(
        private readonly ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requests,
        private readonly bool $clientDoesNotFollowRedirects = false,
    ) {
    }

    /**
     * @return FetchedCard|Unmodified
     */
    public function fetchCard(string $url, ?string $etag = null): array
    {
        $request = $this->request($url);
        [$document, $etag, $cacheControl] = $this->get($request, ServerCard::MEDIA_TYPE, $etag);
        if (null === $document) {
            return ['notModified' => true, 'etag' => $etag, 'cacheControl' => $cacheControl];
        }

        $uri = $request->getUri();

        return [
            'notModified' => false,
            'card' => self::card($document),
            'trustedOrigin' => $this->clientDoesNotFollowRedirects && 'https' === $uri->getScheme() ? self::origin($uri) : null,
            'etag' => $etag,
            'cacheControl' => $cacheControl,
        ];
    }

    /**
     * @return array{notModified: false, catalog: AiCatalog, etag: ?string, cacheControl: ?string}|Unmodified
     */
    public function fetchCatalog(string $domainOrUrl, ?string $etag = null): array
    {
        $request = $this->request(str_contains($domainOrUrl, '://') ? $domainOrUrl : 'https://'.$domainOrUrl);
        $uri = $request->getUri();
        if (('' === $uri->getPath() || '/' === $uri->getPath()) && '' === $uri->getQuery()) {
            $request = $request->withUri($uri->withPath(AiCatalog::WELL_KNOWN_PATH));
        }

        [$document, $etag, $cacheControl] = $this->get($request, AiCatalog::MEDIA_TYPE, $etag);
        if (null === $document) {
            return ['notModified' => true, 'etag' => $etag, 'cacheControl' => $cacheControl];
        }

        try {
            $catalog = AiCatalog::fromDocument($document);
        } catch (SchemaInvalidArgumentException $e) {
            throw new RequestException($e->getMessage(), previous: $e);
        }

        return ['notModified' => false, 'catalog' => $catalog, 'etag' => $etag, 'cacheControl' => $cacheControl];
    }

    /**
     * @return list<DiscoveryEntry>
     */
    public function discoverCards(AiCatalog $catalog): array
    {
        $results = [];
        foreach ($catalog->serverCardEntries as $entry) {
            $identifier = $entry['identifier'];
            try {
                if (isset($entry['data'])) {
                    $results[] = ['identifier' => $identifier, 'card' => self::card($entry['data']), 'trustedOrigin' => null];
                } else {
                    $fetched = $this->fetchCard($entry['url']);
                    \assert(!$fetched['notModified']);
                    $results[] = ['identifier' => $identifier, 'card' => $fetched['card'], 'trustedOrigin' => $fetched['trustedOrigin']];
                }
            } catch (InvalidArgumentException|RequestException $e) {
                $results[] = ['identifier' => $identifier, 'error' => $e];
            }
        }

        return $results;
    }

    /**
     * Pass the remote URL after variable substitution and the origin returned by discovery.
     */
    public function trustedExtensionsInfo(object $remote, string $remoteUrl, ?string $trustedOrigin): ?\stdClass
    {
        if (null === $trustedOrigin || !$this->clientDoesNotFollowRedirects || !(($remote->extensionsInfo ?? null) instanceof \stdClass) || !str_starts_with(strtolower($remoteUrl), 'https://')) {
            return null;
        }

        $uri = $this->request($remoteUrl)->getUri();

        return 'https' === $uri->getScheme() && $trustedOrigin === self::origin($uri) ? $remote->extensionsInfo : null;
    }

    private function request(string $url): RequestInterface
    {
        if (preg_match('/[\x00-\x20\x7f{}#]/', $url) || str_contains($url, '\\')) {
            throw new InvalidArgumentException('Invalid discovery URL: '.$url);
        }

        try {
            $request = $this->requests->createRequest('GET', $url);
        } catch (\InvalidArgumentException $e) {
            throw new InvalidArgumentException('Invalid discovery URL.', previous: $e);
        }

        $uri = $request->getUri();
        $host = strtolower($uri->getHost());
        $loopbackHttp = 'http' === $uri->getScheme() && \in_array($host, ['localhost', '127.0.0.1', '[::1]'], true);
        if ('' === $host || '' !== $uri->getUserInfo() || (!$loopbackHttp && 'https' !== $uri->getScheme())) {
            throw new InvalidArgumentException('Discovery URLs must use HTTPS without credentials; HTTP is allowed only on loopback.');
        }

        return $request;
    }

    private static function origin(UriInterface $uri): string
    {
        $port = $uri->getPort();
        $defaultPort = 'https' === $uri->getScheme() ? 443 : 80;

        return $uri->getScheme().'://'.strtolower($uri->getHost()).(null === $port || $defaultPort === $port ? '' : ':'.$port);
    }

    /**
     * @return array{null, string, ?string}|array{\stdClass, ?string, ?string}
     */
    private function get(RequestInterface $request, string $mediaType, ?string $etag): array
    {
        $request = $request->withHeader('Accept', $mediaType);
        if (null !== $etag) {
            $request = $request->withHeader('If-None-Match', $etag);
        }

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new RequestException('Discovery request failed: '.$e->getMessage(), previous: $e);
        }

        $body = $response->getBody();
        try {
            $status = $response->getStatusCode();
            $newEtag = $response->getHeaderLine('ETag');
            $cacheControl = $response->getHeaderLine('Cache-Control');
            $cacheControl = '' === $cacheControl ? null : $cacheControl;
            if (304 === $status && null !== $etag) {
                return [null, '' === $newEtag ? $etag : $newEtag, $cacheControl];
            }
            if ($status < 200 || $status >= 300) {
                throw new RequestException(\sprintf('Discovery request returned HTTP %d.', $status), $status);
            }

            try {
                $document = json_decode($body->getContents(), false, 512, \JSON_THROW_ON_ERROR);
            } catch (\RuntimeException|\JsonException $e) {
                throw new RequestException('Cannot read discovery JSON: '.$e->getMessage(), previous: $e);
            }
            if (!$document instanceof \stdClass) {
                throw new RequestException('Discovery document must be a JSON object.');
            }

            return [$document, '' === $newEtag ? null : $newEtag, $cacheControl];
        } finally {
            $body->close();
        }
    }

    private static function card(\stdClass $document): ServerCard
    {
        try {
            return ServerCard::fromDocument($document);
        } catch (SchemaInvalidArgumentException $e) {
            throw new RequestException($e->getMessage(), previous: $e);
        }
    }
}
