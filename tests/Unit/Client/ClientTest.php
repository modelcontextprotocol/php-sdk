<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace Mcp\Tests\Unit\Client;

use Mcp\Client\Builder;
use Mcp\Client\Client;
use Mcp\Client\Exception\ConnectionException;
use Mcp\Client\Exception\InvalidArgumentException;
use Mcp\Client\Exception\RuntimeException;
use Mcp\Client\State\ClientStateInterface;
use Mcp\Client\Transport\BaseTransport;
use Mcp\Client\Transport\TransportInterface;
use Mcp\Schema\ClientCapabilities;
use Mcp\Schema\Enum\LoggingLevel;
use Mcp\Schema\Enum\ProtocolVersion;
use Mcp\Schema\Exception\InvalidArgumentException as SchemaInvalidArgumentException;
use Mcp\Schema\JsonRpc\Error;
use Mcp\Schema\JsonRpc\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestDox;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class ClientTest extends TestCase
{
    /** @return iterable<string, array{ProtocolVersion, bool}> */
    public static function reentrantCalls(): iterable
    {
        yield 'handshake-caught' => [ProtocolVersion::V2025_11_25, true];
        yield 'handshake-uncaught' => [ProtocolVersion::V2025_11_25, false];
        yield 'modern-caught' => [ProtocolVersion::V2026_07_28, true];
        yield 'modern-uncaught' => [ProtocolVersion::V2026_07_28, false];
    }

    #[DataProvider('reentrantCalls')]
    public function testReentrantCallLeavesTheActiveRequestIntact(ProtocolVersion $version, bool $caught): void
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/Fixtures/reentrant-request.php', $version->value, $caught ? 'caught' : 'uncaught']);
        $process->setTimeout(5);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame('outer-result', $result['outer']['text']);
        $this->assertSame('after-result', $result['after']['text']);
        $this->assertSame([1.0, 2.0], $result['progress']);
        $this->assertSame(['outer', 'after'], $result['calls']);
        $this->assertCount($caught ? 2 : 0, $result['caught']);
        $this->assertCount($caught ? 0 : 2, $result['logged']);
        foreach ([...$result['caught'], ...$result['logged']] as $message) {
            $this->assertStringContainsString('already running a request', $message);
        }
    }

    /** @return iterable<string, array{string, class-string<\Throwable>}> */
    public static function failedRequests(): iterable
    {
        yield 'transport error' => ['transport-error', ConnectionException::class];
        yield 'server error' => ['server-error', \Mcp\Client\Exception\RequestException::class];
    }

    /** @param class-string<\Throwable> $exception */
    #[DataProvider('failedRequests')]
    public function testFailedRequestAllowsTheNextCall(string $scenario, string $exception): void
    {
        $process = new Process([\PHP_BINARY, __DIR__.'/Fixtures/reentrant-request.php', ProtocolVersion::V2026_07_28->value, 'caught', $scenario]);
        $process->setTimeout(5);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 512, \JSON_THROW_ON_ERROR);

        $this->assertSame($exception, $result['error']);
        $this->assertSame('after-result', $result['after']['text']);
        $this->assertSame(['fails', 'after'], $result['calls']);
    }

    public function testReconnectClosesPreviousTransport(): void
    {
        $client = Client::builder()->build();
        $firstTransport = $this->createMock(TransportInterface::class);
        $firstTransport->expects($this->once())->method('close');
        $firstTransport->method('setState')->willReturnCallback(static function (ClientStateInterface $state): void {
            $state->setInitialized(true);
        });

        $secondTransport = $this->createMock(TransportInterface::class);
        $secondTransport->expects($this->once())->method('close');
        $secondTransport->method('setState')->willReturnCallback(static function (ClientStateInterface $state): void {
            $state->setInitialized(true);
        });

        $client->connect($firstTransport);
        $client->connect($secondTransport);

        $this->assertTrue($client->isConnected());

        $client->disconnect();
    }

    #[TestDox('builder() returns a Builder instance')]
    public function testBuilderReturnsBuilderInstance(): void
    {
        $this->assertInstanceOf(Builder::class, Client::builder());
    }

    #[TestDox('readResource() refuses an empty URI before it reaches the wire')]
    public function testReadResourceRejectsAnEmptyUri(): void
    {
        $client = Client::builder()->build();

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Resource URI must not be empty.');

        $client->readResource('');
    }

    #[TestDox('connect() succeeds on the first attempt without retrying')]
    public function testConnectSucceedsWithoutRetrying(): void
    {
        $transport = new FakeTransport([FakeTransport::ACCEPT]);

        $client = Client::builder()->build();
        $client->connect($transport);

        $this->assertSame(1, $transport->connectCalls);
        $this->assertSame(0, $transport->closeCalls);
        $this->assertTrue($client->isConnected());
    }

    #[TestDox('setting the log level after disconnecting a modern connection fails like any other call')]
    public function testSetLoggingLevelRequiresAConnection(): void
    {
        $client = Client::builder()->setProtocolVersion(ProtocolVersion::V2026_07_28)->build();
        $client->connect(new FakeTransport([FakeTransport::ACCEPT_MODERN]));
        $this->assertSame(ProtocolVersion::V2026_07_28, $client->getProtocolVersion());
        $client->disconnect();

        $this->expectException(ConnectionException::class);

        $client->setLoggingLevel(LoggingLevel::Info);
    }

    #[TestDox('connect() retries a failed attempt and succeeds on a later one')]
    public function testConnectRetriesUntilItSucceeds(): void
    {
        $transport = new FakeTransport([FakeTransport::REJECT, FakeTransport::REJECT, FakeTransport::ACCEPT]);

        $client = Client::builder()->setMaxRetries(3)->build();
        $client->connect($transport);

        $this->assertSame(3, $transport->connectCalls);
        $this->assertTrue($client->isConnected());
        $this->assertSame('Test Server', $client->getServerInfo()?->name);
    }

    #[TestDox('connect() closes the transport between two attempts')]
    public function testConnectClosesTransportBetweenAttempts(): void
    {
        $transport = new FakeTransport([FakeTransport::REJECT, FakeTransport::ACCEPT]);

        $client = Client::builder()->setMaxRetries(1)->build();
        $client->connect($transport);

        $this->assertSame(2, $transport->connectCalls);
        $this->assertSame(1, $transport->closeCalls, 'the failed attempt must be cleaned up before the retry');
    }

    #[TestDox('connect() rethrows once the retries are exhausted')]
    public function testConnectThrowsWhenRetriesAreExhausted(): void
    {
        $transport = new FakeTransport([FakeTransport::REJECT, FakeTransport::REJECT, FakeTransport::REJECT]);

        $client = Client::builder()->setMaxRetries(2)->build();

        try {
            $client->connect($transport);
            $this->fail(\sprintf('Expected a "%s" to be thrown.', ConnectionException::class));
        } catch (ConnectionException) {
            // Expected.
        }

        $this->assertSame(3, $transport->connectCalls, 'one initial attempt plus two retries');
        $this->assertSame(3, $transport->closeCalls, 'the last attempt must be cleaned up as well');
        $this->assertFalse($client->isConnected());
    }

    #[TestDox('setMaxRetries(0) disables retrying')]
    public function testZeroRetriesAttemptsToConnectOnce(): void
    {
        $transport = new FakeTransport([FakeTransport::REJECT, FakeTransport::ACCEPT]);

        $client = Client::builder()->setMaxRetries(0)->build();

        $this->expectException(ConnectionException::class);

        try {
            $client->connect($transport);
        } finally {
            $this->assertSame(1, $transport->connectCalls);
        }
    }

    #[TestDox('a negative retry count is rejected')]
    public function testNegativeRetryCountIsRejected(): void
    {
        $builder = Client::builder()->setMaxRetries(-1);

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('The maximum number of retries must be zero or greater, got -1.');

        $builder->build();
    }

    #[TestDox('a connection breaking after the handshake result does not leave the client connected')]
    public function testFailureAfterHandshakeResultDoesNotLeaveClientConnected(): void
    {
        $transport = new FakeTransport([FakeTransport::BREAK_AFTER_ACCEPT]);

        $client = Client::builder()->setMaxRetries(0)->build();

        try {
            $client->connect($transport);
            $this->fail(\sprintf('Expected a "%s" to be thrown.', ConnectionException::class));
        } catch (ConnectionException) {
            // Expected.
        }

        $this->assertFalse($client->isConnected());
    }

    #[TestDox('a malformed handshake result fails with a ConnectionException and closes the transport')]
    public function testMalformedHandshakeResultClosesTheTransport(): void
    {
        $transport = new FakeTransport([FakeTransport::MALFORMED]);

        $client = Client::builder()->setMaxRetries(2)->build();

        try {
            $client->connect($transport);
            $this->fail(\sprintf('Expected a "%s" to be thrown.', ConnectionException::class));
        } catch (ConnectionException $e) {
            $this->assertInstanceOf(SchemaInvalidArgumentException::class, $e->getPrevious());
        }

        $this->assertSame(1, $transport->connectCalls, 'a malformed result is not retried');
        $this->assertSame(1, $transport->closeCalls);
        $this->assertFalse($client->isConnected());
    }

    #[TestDox('a timed out attempt does not leave state behind that fails the retry')]
    public function testTimedOutAttemptDoesNotPoisonTheRetry(): void
    {
        // The shortest allowed init timeout, so this waits out about a second.
        $transport = new FakeTransport([FakeTransport::IGNORE, FakeTransport::ACCEPT]);

        $client = Client::builder()->setInitTimeout(1)->setMaxRetries(1)->build();
        $client->connect($transport);

        $this->assertSame(2, $transport->connectCalls);
        $this->assertTrue($client->isConnected());
    }

    public function testSendRootsListChangedSendsNotificationWhenCapabilityDeclared(): void
    {
        $sent = [];
        $transport = $this->createMock(TransportInterface::class);
        $transport->method('send')->willReturnCallback(static function (string $data) use (&$sent): void {
            $sent[] = $data;
        });
        // Stand in for a completed initialize handshake, which the transport drives.
        $transport->method('setState')->willReturnCallback(static function (ClientStateInterface $state): void {
            $state->setInitialized(true);
        });

        $client = Client::builder()
            ->setClientInfo('Roots Test', '1.0.0')
            ->setCapabilities(new ClientCapabilities(roots: true, rootsListChanged: true))
            ->build();

        $client->connect($transport);
        $client->sendRootsListChanged();

        $this->assertCount(1, $sent);
        $decoded = json_decode($sent[0], true);
        $this->assertSame('notifications/roots/list_changed', $decoded['method']);
    }

    public function testSendRootsListChangedThrowsWhenCapabilityNotDeclared(): void
    {
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects($this->never())->method('send');

        $client = Client::builder()
            ->setClientInfo('Roots Test', '1.0.0')
            ->setCapabilities(new ClientCapabilities(roots: true))
            ->build();

        $client->connect($transport);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('roots.listChanged');

        $client->sendRootsListChanged();
    }

    public function testSendRootsListChangedThrowsWhenNotConnected(): void
    {
        $client = Client::builder()
            ->setClientInfo('Roots Test', '1.0.0')
            ->setCapabilities(new ClientCapabilities(roots: true, rootsListChanged: true))
            ->build();

        $this->expectException(ConnectionException::class);
        $this->expectExceptionMessage('Client is not connected.');

        $client->sendRootsListChanged();
    }
}

/**
 * Transport whose connection attempts succeed or fail on command.
 *
 * Requests are answered from the polling loop rather than from send(), the way
 * a stdio transport does, with each connect() call answering according to the
 * next configured outcome.
 *
 * @phpstan-import-type McpFiber from TransportInterface
 */
final class FakeTransport extends BaseTransport
{
    /** The initialize request is answered with a result. */
    public const ACCEPT = 'accept';

    /** The `server/discover` probe is answered as a modern server would, settling the connection on 2026-07-28. */
    public const ACCEPT_MODERN = 'accept_modern';

    /** The initialize request is answered with a JSON-RPC error. */
    public const REJECT = 'reject';

    /** The initialize request is not answered at all and has to time out. */
    public const IGNORE = 'ignore';

    /** The initialize request is answered, but the connection breaks right after. */
    public const BREAK_AFTER_ACCEPT = 'break_after_accept';

    /** The initialize request is answered with a result lacking `serverInfo.version`. */
    public const MALFORMED = 'malformed';

    public int $connectCalls = 0;
    public int $closeCalls = 0;

    private string $outcome = self::ACCEPT;

    /** @var list<string> Answers not yet delivered to the client */
    private array $outbox = [];

    /**
     * @param list<self::ACCEPT|self::ACCEPT_MODERN|self::REJECT|self::IGNORE|self::BREAK_AFTER_ACCEPT|self::MALFORMED> $attempts How each successive connect() call behaves
     */
    public function __construct(private array $attempts = [self::ACCEPT])
    {
        parent::__construct();
    }

    public function connect(): void
    {
        ++$this->connectCalls;
        $this->outcome = array_shift($this->attempts) ?? self::ACCEPT;

        $result = $this->runRequest(new \Fiber(fn () => $this->handleInitialize()));

        if ($result instanceof Error) {
            throw new ConnectionException('Initialization failed: '.$result->message);
        }
    }

    public function send(string $data): void
    {
        if (self::IGNORE === $this->outcome) {
            return;
        }

        $message = json_decode($data, true, 512, \JSON_THROW_ON_ERROR);

        if (!isset($message['id'])) {
            if (self::BREAK_AFTER_ACCEPT === $this->outcome) {
                throw new ConnectionException('Connection lost');
            }

            return; // A notification, nothing to answer.
        }

        if (self::ACCEPT_MODERN === $this->outcome && 'server/discover' === ($message['method'] ?? null)) {
            $this->outbox[] = json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => [
                'resultType' => 'complete',
                'supportedVersions' => [ProtocolVersion::V2026_07_28->value],
                'capabilities' => [],
            ]], \JSON_THROW_ON_ERROR);

            return;
        }

        $answer = self::REJECT === $this->outcome
            ? ['error' => ['code' => Error::INTERNAL_ERROR, 'message' => 'Server unavailable']]
            : ['result' => [
                'protocolVersion' => ProtocolVersion::V2025_11_25->value,
                'capabilities' => [],
                'serverInfo' => self::MALFORMED === $this->outcome
                    ? ['name' => 'Test Server']
                    : ['name' => 'Test Server', 'version' => '1.0.0'],
            ]];

        $this->outbox[] = json_encode(['jsonrpc' => '2.0', 'id' => $message['id']] + $answer, \JSON_THROW_ON_ERROR);
    }

    public function runRequest(\Fiber $fiber, ?callable $onProgress = null): Response|Error
    {
        $fiber->start();

        // Polls at the same 1ms interval as the real transports, so a request
        // left unanswered runs into its timeout in real time.
        for ($poll = 0; !$fiber->isTerminated(); ++$poll) {
            if ($poll > 5000) {
                throw new \LogicException('The fiber never terminated, no pending request became resolvable.');
            }

            foreach ($this->outbox as $answer) {
                $this->handleMessage($answer);
            }
            $this->outbox = [];

            $this->resumeFiber($fiber);

            usleep(1000);
        }

        return $fiber->getReturn();
    }

    public function close(): void
    {
        ++$this->closeCalls;

        $this->handleClose('Transport closed');
    }

    /**
     * @param McpFiber $fiber
     */
    private function resumeFiber(\Fiber $fiber): void
    {
        if (!$fiber->isSuspended() || null === $this->state) {
            return;
        }

        foreach ($this->state->getPendingRequests() as $pending) {
            $response = $this->state->consumeResponse($pending['request_id']);

            if (null !== $response) {
                $fiber->resume($response);

                return;
            }

            if (time() - $pending['timestamp'] >= $pending['timeout']) {
                $fiber->resume(Error::forInternalError('Request timed out', $pending['request_id']));

                return;
            }
        }
    }
}
