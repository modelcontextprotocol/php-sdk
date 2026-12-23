# Server Cards (experimental)

[SEP-2127](https://github.com/modelcontextprotocol/modelcontextprotocol/pull/2127)
Server Cards advertise how to reach a remote MCP server before connecting.
They do not describe local installs or list tools, resources, or prompts.

## Publish a card

Build a card from the same public identity and endpoint you use at runtime:

```php
use Mcp\Schema\Experimental\ServerCard\ServerCard;
use Mcp\Server\Experimental\ServerCard\ServerCardDiscovery;
use Mcp\Server\Transport\StreamableHttpTransport;

$endpoint = 'https://example.com/mcp';
$card = ServerCard::fromDocument([
    '$schema' => ServerCard::SCHEMA,
    'name' => 'com.example/weather',
    'version' => '1.0.0',
    'title' => 'Weather',
    'description' => 'Weather forecasts',
    'remotes' => [['type' => 'streamable-http', 'url' => $endpoint]],
]);

$discovery = new ServerCardDiscovery($card, $endpoint, 'urn:air:example.com:mcp:weather');
$response = $server->run(new StreamableHttpTransport($request, serverCardDiscovery: $discovery));
```

Route both `/.well-known/ai-catalog.json` and `/mcp/server-card` to this
transport as well as `/mcp`. Pass `inline: true` to include the card in
the catalog without serving a separate card route. The discovery routes are
public and run outside the MCP middleware stack. Do not put credentials or
private endpoints in the card; use HTTPS in production and apply any host-level
rate limits at the edge.
