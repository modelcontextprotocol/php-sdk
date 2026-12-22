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
use Mcp\Client\Transport\NoRedirects;
use Mcp\Schema\Exception\InvalidArgumentException as SchemaInvalidArgumentException;
use Mcp\Schema\Experimental\ServerCard\AiCatalog;
use Mcp\Schema\Experimental\ServerCard\DiscoveryUrl;
use Mcp\Schema\Experimental\ServerCard\ServerCard;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Explicit, pre-connection discovery without MCP session state or credentials.
 *
 * @experimental
 *
 * @phpstan-import-type CardEntry from AiCatalog
 *
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class ServerCardClient
{
    private const MAX_BODY_BYTES = 1_048_576;

    private readonly ClientInterface $httpClient;

    /**
     * The PSR-18 client must verify TLS, return redirects unchanged, and send no credentials.
     */
    public function __construct(
        ClientInterface $httpClient,
        private readonly RequestFactoryInterface $requests,
    ) {
        $this->httpClient = NoRedirects::apply($httpClient);
    }

    /**
     * @return list<CardEntry>
     */
    public function fetchCatalog(string $domainUrl): array
    {
        try {
            $url = DiscoveryUrl::origin($domainUrl, allowLoopbackHttp: true).AiCatalog::WELL_KNOWN_PATH;
        } catch (SchemaInvalidArgumentException $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }

        $response = $this->get($url, AiCatalog::MEDIA_TYPE);
        try {
            return AiCatalog::serverCardEntries($this->document($response, AiCatalog::MEDIA_TYPE));
        } catch (SchemaInvalidArgumentException $e) {
            throw new RequestException($e->getMessage(), previous: $e);
        } finally {
            $response->getBody()->close();
        }
    }

    /**
     * @param CardEntry $entry
     */
    public function resolve(array $entry, ?DiscoveredServerCard $cached = null): DiscoveredServerCard
    {
        if (isset($entry['data'])) {
            return new DiscoveredServerCard($entry['data']);
        }

        return $this->fetchCard($entry['url'], $cached);
    }

    public function fetchCard(string $url, ?DiscoveredServerCard $cached = null): DiscoveredServerCard
    {
        try {
            DiscoveryUrl::origin($url, allowLoopbackHttp: true);
        } catch (SchemaInvalidArgumentException $e) {
            throw new InvalidArgumentException($e->getMessage(), previous: $e);
        }

        $etag = $url === $cached?->sourceUrl ? $cached->etag : null;
        $response = $this->get($url, ServerCard::MEDIA_TYPE, $etag);
        try {
            $newEtag = self::header($response, 'ETag');
            $cacheControl = self::header($response, 'Cache-Control');
            if (304 === $response->getStatusCode() && null !== $cached && null !== $etag) {
                return $cached->revalidated($newEtag, $cacheControl);
            }

            return new DiscoveredServerCard(ServerCard::fromDocument($this->document($response, ServerCard::MEDIA_TYPE)), $url, $newEtag, $cacheControl);
        } catch (SchemaInvalidArgumentException $e) {
            throw new RequestException($e->getMessage(), previous: $e);
        } finally {
            $response->getBody()->close();
        }
    }

    private function get(string $url, string $mediaType, ?string $etag = null): ResponseInterface
    {
        $request = $this->requests->createRequest('GET', $url)->withHeader('Accept', $mediaType);
        if (null !== $etag) {
            $request = $request->withHeader('If-None-Match', $etag);
        }

        try {
            return $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new RequestException('Discovery request failed: '.$e->getMessage(), previous: $e);
        }
    }

    private function document(ResponseInterface $response, string $mediaType): \stdClass
    {
        if (200 !== $status = $response->getStatusCode()) {
            throw new RequestException(\sprintf('Discovery request returned HTTP %d; redirects are not followed.', $status));
        }

        $contentType = strtolower(trim(explode(';', $response->getHeaderLine('Content-Type'), 2)[0]));
        if ($mediaType !== $contentType && 'application/json' !== $contentType) {
            throw new RequestException('Unexpected discovery media type: '.$contentType);
        }

        $json = '';
        $body = $response->getBody();
        while (true) {
            $chunk = $body->read(min(8192, self::MAX_BODY_BYTES + 1 - \strlen($json)));
            if ('' === $chunk) {
                if ($body->eof()) {
                    break;
                }

                throw new RequestException('The discovery response stream stopped producing data.');
            }
            $json .= $chunk;
            if (\strlen($json) > self::MAX_BODY_BYTES) {
                throw new RequestException('The discovery response exceeds the maximum body size.');
            }
        }

        try {
            $data = json_decode($json, false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new RequestException('Invalid discovery JSON: '.$e->getMessage(), previous: $e);
        }
        if (!$data instanceof \stdClass) {
            throw new RequestException('The discovery response must be a JSON object.');
        }

        return $data;
    }

    private static function header(ResponseInterface $response, string $name): ?string
    {
        $value = $response->getHeaderLine($name);

        return '' === $value ? null : $value;
    }
}
