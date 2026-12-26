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

use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Server\Server;
use Mcp\Server\Transport\StreamableHttpTransport;
use Mcp\Tests\Unit\Server\Session\Fixture\RejectingWriteSessionStore;
use Nyholm\Psr7\Factory\Psr17Factory;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

final class SessionWriteFailureTest extends TestCase
{
    private Psr17Factory $factory;
    private RejectingWriteSessionStore $store;
    private Server $server;

    protected function setUp(): void
    {
        $this->factory = new Psr17Factory();
        $this->store = new RejectingWriteSessionStore();
        $this->server = Server::builder()
            ->setServerInfo('test', '1.0.0')
            ->setSession($this->store)
            ->build();
    }

    /**
     * @return iterable<string, array{bool}>
     */
    public static function provideSaveFailures(): iterable
    {
        yield 'store throws' => [true];
        yield 'store reports false' => [false];
    }

    #[DataProvider('provideSaveFailures')]
    public function testInitializeIsRefusedWhenTheSessionStoreRejectsTheWrite(bool $throws): void
    {
        $this->store->rejectWrites = true;
        $this->store->throwOnWrite = $throws;

        $response = $this->serve($this->request($this->initializeRequest()));

        $this->assertSame(503, $response->getStatusCode());
        $this->assertFalse($response->hasHeader('Mcp-Session-Id'));

        $decoded = json_decode((string) $response->getBody(), true, flags: \JSON_THROW_ON_ERROR);
        $this->assertSame(Error::INTERNAL_ERROR, $decoded['error']['code']);
        $this->assertSame(1, $decoded['id']);
        $this->assertArrayNotHasKey('result', $decoded);
    }

    public function testInitializeSucceedsOnceTheSessionStoreAcceptsWritesAgain(): void
    {
        $this->store->rejectWrites = true;
        $this->serve($this->request($this->initializeRequest()));

        $this->store->rejectWrites = false;
        $response = $this->serve($this->request($this->initializeRequest()));

        $this->assertSame(200, $response->getStatusCode());
        $session = $response->getHeaderLine('Mcp-Session-Id');
        $this->assertNotSame('', $session);

        $ping = '{"jsonrpc":"2.0","id":2,"method":"ping"}';
        $this->assertSame(200, $this->serve($this->request($ping, $session))->getStatusCode());
    }

    private function serve(ServerRequestInterface $request): ResponseInterface
    {
        return $this->server->run(new StreamableHttpTransport($request, $this->factory, $this->factory));
    }

    private function request(string $body, ?string $session = null): ServerRequestInterface
    {
        $request = $this->factory->createServerRequest('POST', 'http://localhost/mcp')
            ->withHeader('Host', 'localhost')
            ->withHeader('Content-Type', 'application/json')
            ->withHeader('Accept', 'application/json, text/event-stream')
            ->withBody($this->factory->createStream($body));

        if (null !== $session) {
            $request = $request
                ->withHeader('Mcp-Session-Id', $session)
                ->withHeader('MCP-Protocol-Version', ProtocolVersion::V2025_11_25->value);
        }

        return $request;
    }

    private function initializeRequest(): string
    {
        return json_encode([
            'jsonrpc' => '2.0',
            'id' => 1,
            'method' => 'initialize',
            'params' => [
                'protocolVersion' => ProtocolVersion::V2025_11_25->value,
                'capabilities' => new \stdClass(),
                'clientInfo' => ['name' => 'client', 'version' => '1.0.0'],
            ],
        ], \JSON_THROW_ON_ERROR);
    }
}
