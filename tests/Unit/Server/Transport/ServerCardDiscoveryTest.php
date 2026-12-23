<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Server\Transport;

use Mcp\Schema\Exception\InvalidArgumentException;
use Mcp\Schema\Experimental\ServerCard\AiCatalog;
use Mcp\Schema\Experimental\ServerCard\ServerCard;
use Mcp\Server\Exception\InvalidArgumentException as ServerInvalidArgumentException;
use Mcp\Server\Experimental\ServerCard\ServerCardDiscovery;
use Mcp\Server\Transport\StreamableHttpTransport;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;

final class ServerCardDiscoveryTest extends TestCase
{
    public function testHostedCatalogAndCardAreServedWithoutChangingTheMcpEndpoint(): void
    {
        $discovery = new ServerCardDiscovery(self::card(), 'https://mcp.example/mcp/', 'urn:air:example:mcp:test');
        $catalog = self::request('GET', AiCatalog::WELL_KNOWN_PATH, $discovery);
        $this->assertSame(AiCatalog::MEDIA_TYPE, $catalog->getHeaderLine('Content-Type'));
        $this->assertJsonStringEqualsJsonString(
            '{"specVersion":"1.0","entries":[{"identifier":"urn:air:example:mcp:test","type":"application/mcp-server-card+json","url":"https://mcp.example/mcp/server-card"}]}',
            (string) $catalog->getBody(),
        );

        $card = self::request('GET', '/mcp/server-card', $discovery);
        $this->assertSame(200, $card->getStatusCode());
        $this->assertSame(ServerCard::MEDIA_TYPE, $card->getHeaderLine('Content-Type'));
        $this->assertSame('*', $card->getHeaderLine('Access-Control-Allow-Origin'));
        $this->assertSame('ETag', $card->getHeaderLine('Access-Control-Expose-Headers'));
        $this->assertSame('public, max-age=3600', $card->getHeaderLine('Cache-Control'));
        $this->assertJsonStringEqualsJsonString(json_encode(self::card(), \JSON_THROW_ON_ERROR), (string) $card->getBody());
        $this->assertSame(405, self::request('POST', '/mcp/server-card', $discovery)->getStatusCode());
        $this->assertFalse(self::request('GET', '/mcp', $discovery)->hasHeader('ETag'));
        $this->assertFalse(self::request('GET', '/mcp/server-card')->hasHeader('ETag'));
    }

    public function testPreflightAndConditionalRequests(): void
    {
        $path = '/mcp/server-card';
        $discovery = new ServerCardDiscovery(self::card(), 'https://mcp.example/mcp', 'weather');
        $preflight = self::request('OPTIONS', $path, $discovery);
        $this->assertSame(204, $preflight->getStatusCode());
        $this->assertSame('GET', $preflight->getHeaderLine('Access-Control-Allow-Methods'));
        $this->assertSame('Content-Type, If-None-Match', $preflight->getHeaderLine('Access-Control-Allow-Headers'));

        $etag = self::request('GET', $path, $discovery)->getHeaderLine('ETag');
        foreach (['*', '"other,tag", W/'.$etag] as $condition) {
            $response = self::request('GET', $path, $discovery, $condition);
            $this->assertSame(304, $response->getStatusCode());
            $this->assertSame('', (string) $response->getBody());
            $this->assertSame($etag, $response->getHeaderLine('ETag'));
        }
        $this->assertSame(200, self::request('GET', $path, $discovery, '"stale"')->getStatusCode());
    }

    public function testInlineCatalogDoesNotCreateACardRoute(): void
    {
        $discovery = new ServerCardDiscovery(self::card(), 'https://mcp.example/mcp', 'weather', inline: true);
        $response = self::request('GET', AiCatalog::WELL_KNOWN_PATH, $discovery);
        $this->assertJsonStringEqualsJsonString(
            json_encode(['specVersion' => '1.0', 'entries' => [['identifier' => 'weather', 'type' => ServerCard::MEDIA_TYPE, 'data' => self::card()]]], \JSON_THROW_ON_ERROR),
            (string) $response->getBody(),
        );
        $this->assertFalse(self::request('GET', '/mcp/server-card', $discovery)->hasHeader('ETag'));
    }

    /** @param array<string, mixed> $fields */
    #[DataProvider('invalidFields')]
    public function testRejectsInvalidOrLocalCards(array $fields): void
    {
        $this->expectException(InvalidArgumentException::class);
        self::card($fields);
    }

    /** @return iterable<array{array<string, mixed>}> */
    public static function invalidFields(): iterable
    {
        yield [['$schema' => 'https://example/schema']];
        yield [['name' => 'invalid name']];
        yield [['packages' => []]];
        yield [['remotes' => [['type' => 'stdio', 'url' => 'https://mcp.example/mcp']]]];
    }

    #[DataProvider('invalidEndpoints')]
    public function testRejectsEndpointsThatAreNotPublicHttps(string $endpoint): void
    {
        $this->expectException(ServerInvalidArgumentException::class);
        new ServerCardDiscovery(self::card(), $endpoint, 'weather');
    }

    /** @return iterable<array{string}> */
    public static function invalidEndpoints(): iterable
    {
        yield ['/mcp'];
        yield ['http://mcp.example/mcp'];
        yield ['https://user@mcp.example/mcp'];
    }

    /** @param array<string, mixed> $fields */
    private static function card(array $fields = []): ServerCard
    {
        return ServerCard::fromDocument($fields + [
            '$schema' => ServerCard::SCHEMA,
            'name' => 'com.example/weather',
            'description' => 'Weather forecasts',
            'version' => '1.0.0',
            'remotes' => [['type' => 'streamable-http', 'url' => 'https://mcp.example/mcp']],
        ]);
    }

    private static function request(string $method, string $path, ?ServerCardDiscovery $discovery = null, ?string $validator = null): ResponseInterface
    {
        $factory = new Psr17Factory();
        $request = $factory->createServerRequest($method, 'https://mcp.example'.$path)->withHeader('Origin', 'https://another.example');
        if (null !== $validator) {
            $request = $request->withHeader('If-None-Match', $validator);
        }

        return (new StreamableHttpTransport($request, $factory, $factory, serverCardDiscovery: $discovery))->listen();
    }
}
