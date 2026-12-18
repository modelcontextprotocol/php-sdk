<?php

/*
 * This file is part of the official PHP MCP SDK.
 *
 * A collaboration between Symfony and the PHP Foundation.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

/**
 * Floo HTTP Client Example.
 *
 * This example connects to Floo, a remote MCP server that lets an agent build
 * and run production web apps (hosting, Postgres, auth, scheduled jobs and
 * storage), and lists the tools it exposes.
 *
 * Floo authenticates with an API key sent as a bearer token. Create a key in
 * the Floo dashboard and export it before running:
 *
 *   export FLOO_KEY=your-floo-api-key
 *   php examples/client/http_floo_client.php
 *
 * Set MCP_SERVER_URL to point at a different Floo endpoint.
 *
 * Docs: https://getfloo.com/docs/guides/mcp
 */

require_once __DIR__.'/../../vendor/autoload.php';

use Mcp\Client\Auth\BearerToken;
use Mcp\Client\Client;
use Mcp\Client\Transport\HttpTransport;
use Mcp\Schema\Content\TextContent;

$endpoint = getenv('MCP_SERVER_URL') ?: 'https://api.getfloo.com/mcp';
$apiKey = getenv('FLOO_KEY');

if (false === $apiKey || '' === trim($apiKey)) {
    echo "Set the FLOO_KEY environment variable to your Floo API key first.\n";
    echo "See https://getfloo.com/docs/guides/mcp for how to create one.\n";

    exit(1);
}

$client = Client::builder()
    ->setClientInfo('Floo Example Client', '1.0.0')
    ->setInitTimeout(30)
    ->setRequestTimeout(60)
    ->build();

$transport = new HttpTransport($endpoint, auth: new BearerToken($apiKey));

$status = 0;

try {
    echo "Connecting to Floo at {$endpoint}...\n";
    $client->connect($transport);

    $serverInfo = $client->getServerInfo();
    echo 'Connected to: '.($serverInfo->name ?? 'unknown')."\n\n";

    echo "Available tools:\n";
    $toolNames = [];
    foreach ($client->listTools()->tools as $tool) {
        $toolNames[] = $tool->name;
        echo "  - {$tool->name}: {$tool->description}\n";
    }
    echo "\n";

    if (\in_array('list_orgs', $toolNames, true)) {
        echo "Calling 'list_orgs'...\n";
        $result = $client->callTool('list_orgs');
        foreach ($result->content as $content) {
            if ($content instanceof TextContent) {
                echo $content->text."\n";
            }
        }
    }
} catch (Throwable $e) {
    echo "Error: {$e->getMessage()}\n";
    $status = 1;
} finally {
    $client->disconnect();
}

exit($status);
