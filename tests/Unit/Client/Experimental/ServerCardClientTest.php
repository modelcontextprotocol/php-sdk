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

final class ServerCardClientTest extends TestCase
{
    public function testCatalogResolvesHostedAndInlineCardsWithDifferentTrust(): void
    {
        $card = self::card('https://mcp.example:443/mcp');
        $entries = [
            ['identifier' => 'urn:air:example:mcp:hosted', 'type' => ServerCard::MEDIA_TYPE, 'url' => 'https://mcp.example/card'],
            ['identifier' => 'urn:air:example:mcp:inline', 'type' => ServerCard::MEDIA_TYPE, 'data' => json_decode($card, flags: \JSON_THROW_ON_ERROR)],
            ['identifier' => 'other', 'type' => 'application/other+json', 'url' => 'https://example/other'],
        ];
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->exactly(2))->method('sendRequest')->willReturnCallback(static function (RequestInterface $request) use ($entries, $card): Response {
            self::assertSame('GET', $request->getMethod());
            self::assertFalse($request->hasHeader('Authorization'));
            if ('https://catalog.example/.well-known/ai-catalog.json' === (string) $request->getUri()) {
                self::assertSame(AiCatalog::MEDIA_TYPE, $request->getHeaderLine('Accept'));

                return new Response(200, ['Content-Type' => AiCatalog::MEDIA_TYPE], json_encode(['specVersion' => '1.0', 'entries' => $entries], \JSON_THROW_ON_ERROR));
            }

            self::assertSame('https://mcp.example/card', (string) $request->getUri());
            self::assertSame(ServerCard::MEDIA_TYPE, $request->getHeaderLine('Accept'));

            return new Response(200, ['Content-Type' => ServerCard::MEDIA_TYPE], $card);
        });
        $client = new ServerCardClient($http, new Psr17Factory());
        $found = $client->fetchCatalog('https://catalog.example/start');

        $this->assertCount(2, $found);
        $hosted = $client->resolve($found[0]);
        $this->assertNotNull($hosted->trustedExtensionsInfo(0));
        $this->assertObjectNotHasProperty('extensionsInfo', $hosted->advisoryDocument()->remotes[0]);
        $this->assertNull($client->resolve($found[1])->trustedExtensionsInfo(0));
    }

    #[DataProvider('remoteOrigins')]
    /** @param array<string, string> $variables */
    public function testTrustUsesTheResolvedHttpsOrigin(string $remote, string $source, array $variables, bool $trusted): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->once())->method('sendRequest')->willReturn(new Response(200, ['Content-Type' => ServerCard::MEDIA_TYPE], self::card($remote)));
        $result = (new ServerCardClient($http, new Psr17Factory()))->fetchCard($source);

        $this->assertSame($trusted, null !== $result->trustedExtensionsInfo(0, $variables));
    }

    /** @return iterable<array{string, string, array<string, string>, bool}> */
    public static function remoteOrigins(): iterable
    {
        yield ['https://mcp.example:444/mcp', 'https://mcp.example/card', [], false];
        yield ['https://elsewhere.example/mcp', 'https://mcp.example/card', [], false];
        yield ['http://localhost/mcp', 'http://localhost/card', [], false];
        yield ['https://{tenant}.example/mcp', 'https://mcp.example/card', [], false];
        yield ['https://{tenant}.example/mcp', 'https://mcp.example/card', ['tenant' => 'mcp'], true];
    }

    public function testRevalidationUsesOnlyTheValidatorForTheSameUrl(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->exactly(3))->method('sendRequest')->willReturnCallback(static function (RequestInterface $request): Response {
            if ('/different-card' === $request->getUri()->getPath()) {
                self::assertFalse($request->hasHeader('If-None-Match'));

                return new Response(304);
            }
            if ($request->hasHeader('If-None-Match')) {
                self::assertSame('"v1"', $request->getHeaderLine('If-None-Match'));

                return new Response(304, ['Cache-Control' => 'public, max-age=60']);
            }

            return new Response(200, ['Content-Type' => ServerCard::MEDIA_TYPE, 'ETag' => '"v1"'], self::card('https://mcp.example/mcp'));
        });
        $client = new ServerCardClient($http, new Psr17Factory());
        $cached = $client->fetchCard('https://mcp.example/card');
        $result = $client->fetchCard('https://mcp.example/card', $cached);
        $this->assertEquals($cached->advisoryDocument(), $result->advisoryDocument());
        $this->assertSame('public, max-age=60', $result->cacheControl);
        $this->assertNotNull($result->trustedExtensionsInfo(0));

        $this->expectException(RequestException::class);
        $client->fetchCard('https://mcp.example/different-card', $cached);
    }

    public function testRedirectIsNotFollowed(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->once())->method('sendRequest')->willReturn(new Response(302, ['Location' => 'https://other.example/card']));

        $this->expectException(RequestException::class);
        (new ServerCardClient($http, new Psr17Factory()))->fetchCard('https://mcp.example/card');
    }

    public function testCatalogRejectsEntriesWithBothCarriersEvenWhenOneIsNull(): void
    {
        $http = $this->createMock(ClientInterface::class);
        $http->expects($this->once())->method('sendRequest')->willReturn(new Response(
            200,
            ['Content-Type' => AiCatalog::MEDIA_TYPE],
            json_encode(['specVersion' => '1.0', 'entries' => [[
                'identifier' => 'example',
                'type' => ServerCard::MEDIA_TYPE,
                'url' => 'https://mcp.example/card',
                'data' => null,
            ]]], \JSON_THROW_ON_ERROR),
        ));

        $this->expectExceptionMessage('exactly one of url or data');
        (new ServerCardClient($http, new Psr17Factory()))->fetchCatalog('https://mcp.example');
    }

    private static function card(string $remote): string
    {
        return json_encode([
            '$schema' => ServerCard::SCHEMA,
            'name' => 'com.example/weather',
            'description' => 'Weather forecasts',
            'version' => '1.0.0',
            'remotes' => [[
                'url' => $remote,
                'type' => 'streamable-http',
                'extensionsInfo' => ['io.example/events' => ['region' => 'US']],
            ]],
        ], \JSON_THROW_ON_ERROR);
    }
}
