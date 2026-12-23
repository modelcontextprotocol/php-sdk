<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Client\Experimental;

use Mcp\Client\Exception\InvalidArgumentException;
use Mcp\Client\Exception\RequestException;
use Mcp\Client\Experimental\ServerCard\ServerCardClient;
use Mcp\Schema\Experimental\ServerCard\AiCatalog;
use Mcp\Schema\Experimental\ServerCard\ServerCard;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

/**
 * @author Sam Morrow <SamMorrowDrums@users.noreply.github.com>
 */
final class ServerCardClientTest extends TestCase
{
    public function testFetchCardAndRevalidate(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $requests = $this->exactly(2);
        $http->expects($requests)->method('sendRequest')->willReturnCallback(static function (RequestInterface $request) use ($requests): Response {
            self::assertSame('GET', $request->getMethod());
            self::assertSame('https://example.com/mcp/server-card', (string) $request->getUri());
            self::assertSame(ServerCard::MEDIA_TYPE, $request->getHeaderLine('Accept'));
            self::assertFalse($request->hasHeader('Authorization'));
            if (1 === $requests->numberOfInvocations()) {
                self::assertFalse($request->hasHeader('If-None-Match'));

                return new Response(200, ['ETag' => '"1"', 'Cache-Control' => 'max-age=60'], json_encode(self::card(), \JSON_THROW_ON_ERROR));
            }

            self::assertSame('"1"', $request->getHeaderLine('If-None-Match'));

            return new Response(304);
        });

        $client = new ServerCardClient($http, new Psr17Factory(), clientDoesNotFollowRedirects: true);
        $url = 'https://example.com/mcp/server-card';
        $result = $client->fetchCard($url);
        $this->assertFalse($result['notModified']);
        $this->assertSame('com.example/weather', $result['card']->jsonSerialize()->name);
        $this->assertSame('https://example.com', $result['trustedOrigin']);
        $this->assertSame('max-age=60', $result['cacheControl']);
        $this->assertSame(['notModified' => true, 'etag' => '"1"', 'cacheControl' => null], $client->fetchCard($url, $result['etag']));
    }

    public function testCatalogDiscoversInlineAndHostedCardsAndIsolatesFailures(): void
    {
        $client = $this->client([
            'https://example.com/.well-known/ai-catalog.json' => new Response(200, [], json_encode([
                'specVersion' => '1.0',
                'entries' => [
                    ['type' => 'application/other+json', 'identifier' => 'other', 'url' => 'https://example.com/other'],
                    ['type' => ServerCard::MEDIA_TYPE, 'identifier' => 'invalid-inline', 'data' => (object) []],
                    ['type' => ServerCard::MEDIA_TYPE, 'identifier' => 'unavailable', 'url' => 'https://example.net/missing'],
                    ['type' => ServerCard::MEDIA_TYPE, 'identifier' => 'inline', 'data' => self::card()],
                    ['type' => ServerCard::MEDIA_TYPE, 'identifier' => 'hosted', 'url' => 'https://example.net/card'],
                ],
            ], \JSON_THROW_ON_ERROR)),
            'https://example.net/missing' => new Response(404),
            'https://example.net/card' => new Response(200, [], json_encode(self::card(), \JSON_THROW_ON_ERROR)),
        ], true);

        $catalog = $client->fetchCatalog('example.com');
        $this->assertFalse($catalog['notModified']);
        $cards = $client->discoverCards($catalog['catalog']);
        $this->assertSame(['invalid-inline', 'unavailable', 'inline', 'hosted'], array_column($cards, 'identifier'));
        $this->assertInstanceOf(RequestException::class, $cards[0]['error'] ?? null);
        $this->assertSame(404, ($cards[1]['error'] ?? null)?->getCode());
        $this->assertInstanceOf(ServerCard::class, $cards[2]['card'] ?? null);
        $this->assertNull($cards[2]['trustedOrigin'] ?? null);
        $this->assertSame('https://example.net', $cards[3]['trustedOrigin'] ?? null);
    }

    public function testInvalidCatalogAtExplicitUrl(): void
    {
        $url = 'https://example.com/metadata/catalog.json';
        $client = $this->client([$url => new Response(200, [], '{"specVersion":"1.0","entries":{}}')]);
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage('Invalid AI Catalog');
        $client->fetchCatalog($url);
    }

    #[DataProvider('trustCases')]
    public function testTrustRequiresRedirectAttestationAndSameHttpsOrigin(string $url, bool $attestation, string $remoteUrl, bool $trusted): void
    {
        $client = $this->client([$url => new Response(200, [], json_encode(self::card(), \JSON_THROW_ON_ERROR))], $attestation);
        $result = $client->fetchCard($url);
        $this->assertFalse($result['notModified']);
        $remote = $result['card']->jsonSerialize()->remotes[0];
        $this->assertSame($trusted ? $remote->extensionsInfo : null, $client->trustedExtensionsInfo($remote, $remoteUrl, $result['trustedOrigin']));
    }

    /** @return iterable<string, array{string, bool, string, bool}> */
    public static function trustCases(): iterable
    {
        yield 'same HTTPS origin including default port' => ['https://example.com/card', true, 'https://EXAMPLE.COM:443/mcp', true];
        yield 'no redirect attestation' => ['https://example.com/card', false, 'https://example.com/mcp', false];
        yield 'substitution to another origin' => ['https://example.com/card', true, 'https://example.net/mcp', false];
        yield 'different port' => ['https://example.com/card', true, 'https://example.com:8443/mcp', false];
        yield 'different scheme' => ['https://example.com/card', true, 'http://example.com/mcp', false];
        yield 'loopback HTTP' => ['http://localhost/card', true, 'http://localhost/mcp', false];
    }

    #[DataProvider('failedResponses')]
    public function testFetchRejectsBadResponses(int $status, string $body, string $message): void
    {
        $url = 'https://example.com/card';
        $client = $this->client([$url => new Response($status, ['Location' => '/next'], $body)], true);
        $this->expectException(RequestException::class);
        $this->expectExceptionMessage($message);
        $client->fetchCard($url);
    }

    /** @return iterable<string, array{int, string, string}> */
    public static function failedResponses(): iterable
    {
        yield 'redirect' => [302, '', 'HTTP 302'];
        yield 'unsolicited 304' => [304, '', 'HTTP 304'];
        yield 'invalid JSON' => [200, '{', 'Cannot read discovery JSON'];
        yield 'invalid card' => [200, '{}', 'Invalid Server Card'];
    }

    public function testNonLoopbackHttpIsRejectedBeforeSending(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->client([])->fetchCard('http://example.com/card');
    }

    /** @param array<string, Response> $responses */
    private function client(array $responses, bool $attestation = false): ServerCardClient
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->exactly(\count($responses)))->method('sendRequest')->willReturnCallback(static function (RequestInterface $request) use ($responses): Response {
            $url = (string) $request->getUri();
            self::assertArrayHasKey($url, $responses);
            self::assertSame(str_contains($url, 'catalog.json') ? AiCatalog::MEDIA_TYPE : ServerCard::MEDIA_TYPE, $request->getHeaderLine('Accept'));

            return $responses[$url];
        });

        return new ServerCardClient($http, new Psr17Factory(), $attestation);
    }

    /** @return array<string, mixed> */
    private static function card(): array
    {
        return [
            '$schema' => ServerCard::SCHEMA,
            'name' => 'com.example/weather',
            'version' => '1.0.0',
            'description' => 'Weather forecasts',
            'remotes' => [[
                'type' => 'streamable-http',
                'url' => '{endpoint}/mcp',
                'extensionsInfo' => ['com.example/extension' => (object) ['example' => true]],
            ]],
        ];
    }
}
