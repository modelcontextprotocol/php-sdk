<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

use Mcp\Client\Client;
use Mcp\Client\Exception\ConnectionException;
use Mcp\Client\Exception\LogicException;
use Mcp\Client\Exception\RequestException;
use Mcp\Client\Exception\RuntimeException;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\Enum\ProtocolVersion;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Response;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Log\AbstractLogger;

require dirname(__DIR__, 4).'/vendor/autoload.php';

$version = ProtocolVersion::from($argv[1]);
$catchNested = 'caught' === $argv[2];
$scenario = $argv[3] ?? 'progress';
$http = new class($version, $scenario) implements ClientInterface {
    /** @var list<string> */
    public array $calls = [];

    public function __construct(private readonly ProtocolVersion $version, private readonly string $scenario)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $contents = (string) $request->getBody();
        $message = '' === $contents ? null : json_decode($contents, true, 512, \JSON_THROW_ON_ERROR);
        if (!is_array($message) || !is_int($message['id'] ?? null) || !is_string($message['method'] ?? null)) {
            return new Response(202);
        }

        if ('initialize' === $message['method']) {
            $result = ['protocolVersion' => $this->version->value, 'capabilities' => ['tools' => []], 'serverInfo' => ['name' => 'test-server', 'version' => '1']];
        } elseif ('server/discover' === $message['method']) {
            $result = ['resultType' => 'complete', 'supportedVersions' => [$this->version->value], 'capabilities' => ['tools' => []], 'serverInfo' => ['name' => 'test-server', 'version' => '1']];
        } else {
            $parameters = is_array($message['params'] ?? null) ? $message['params'] : [];
            $name = is_string($parameters['name'] ?? null) ? $parameters['name'] : '';
            $this->calls[] = $name;
            if ('fails' === $name) {
                if ('transport-error' === $this->scenario) {
                    throw new ConnectionException('Temporary connection failure');
                }

                return new Response(200, ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'error' => ['code' => -32603, 'message' => 'Temporary server error']], \JSON_THROW_ON_ERROR));
            }
            $result = ['resultType' => 'complete', 'content' => [['type' => 'text', 'text' => $name.'-result']]];
            if ('outer' === $name) {
                $meta = is_array($parameters['_meta'] ?? null) ? $parameters['_meta'] : [];
                $token = $meta['progressToken'] ?? null;
                if (!is_string($token) && !is_int($token)) {
                    throw new RuntimeException('The outer request must carry a progress token.');
                }
                $events = [];
                foreach ([1, 2] as $progress) {
                    $events[] = ['jsonrpc' => '2.0', 'method' => 'notifications/progress', 'params' => ['progressToken' => $token, 'progress' => $progress, 'total' => 2]];
                }
                $events[] = ['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result];
                $body = '';
                foreach ($events as $event) {
                    $body .= 'data: '.json_encode($event, \JSON_THROW_ON_ERROR)."\n\n";
                }

                return new Response(200, ['Content-Type' => 'text/event-stream'], $body);
            }
        }

        return new Response(200, ['Content-Type' => 'application/json'], json_encode(['jsonrpc' => '2.0', 'id' => $message['id'], 'result' => $result], \JSON_THROW_ON_ERROR));
    }
};
$logger = new class extends AbstractLogger {
    /** @var list<string> */
    public array $callbackFailures = [];

    /** @param string|Stringable $message */
    public function log($level, $message, array $context = []): void
    {
        if ('Progress callback failed' === $message && ($context['exception'] ?? null) instanceof LogicException) {
            $this->callbackFailures[] = $context['exception']->getMessage();
        }
    }
};
$factory = new Psr17Factory();
$transport = new HttpTransport('http://localhost/mcp', [], $http, $factory, $factory);
$client = Client::builder()->setProtocolVersion($version)->setRequestTimeout(1)->setMaxRetries(0)->setLogger($logger)->build();
$client->connect($transport);
$progressEvents = [];
$caught = [];
$error = null;

try {
    if ('progress' === $scenario) {
        $result = $client->callTool('outer', onProgress: static function (float $progress) use ($client, $catchNested, &$progressEvents, &$caught): void {
            $progressEvents[] = $progress;
            if (!$catchNested) {
                $client->callTool('inner');

                return;
            }

            try {
                $client->callTool('inner');
            } catch (LogicException $e) {
                $caught[] = $e->getMessage();
            }
        });
    } else {
        try {
            $client->callTool('fails');
        } catch (ConnectionException|RequestException $e) {
            $error = $e::class;
        }
    }
    $after = $client->callTool('after');
} finally {
    $client->disconnect();
}

echo json_encode([
    'outer' => isset($result) ? $result->content[0]->jsonSerialize() : null,
    'after' => $after->content[0]->jsonSerialize(),
    'progress' => $progressEvents,
    'calls' => $http->calls,
    'caught' => $caught,
    'logged' => $logger->callbackFailures,
    'error' => $error,
], \JSON_THROW_ON_ERROR | \JSON_PRESERVE_ZERO_FRACTION);
