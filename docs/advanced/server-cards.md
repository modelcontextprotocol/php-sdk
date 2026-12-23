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

## Discover cards before connecting

Inject a PSR-18 client and a PSR-17 request factory. Use a dedicated HTTP client
that does not send credentials or cookies.

```php
use Mcp\Client\Experimental\ServerCard\ServerCardClient;

$discovery = new ServerCardClient($httpClient, $requestFactory);
$catalog = $discovery->fetchCatalog('example.com')['catalog'];
foreach ($discovery->discoverCards($catalog) as $entry) {
    if (isset($entry['error'])) {
        // Report the failure for this entry and continue.
        continue;
    }

    $card = $entry['card']->jsonSerialize();
}

$result = $discovery->fetchCard('https://example.com/mcp/server-card');
```

`fetchCatalog()` also accepts the exact URL of a hosted catalog. Both fetch methods
expose `etag` and `cacheControl` for a caller-managed cache. Pass the cached ETag
for the same URL on revalidation; when `notModified` is `true`, keep the cached
document. Verify advisory claims such as the server name and version against
`serverInfo` from the live connection.

PSR-18 does not expose redirect history. Only set `clientDoesNotFollowRedirects: true`
when the supplied client verifies TLS and never follows redirects. With that
option, pass the card result's `trustedOrigin` and the remote's URL after variable
substitution to `trustedExtensionsInfo($remote, $remoteUrl, $trustedOrigin)`. It
returns extension information only for the same HTTPS origin. Inline cards and
local HTTP cards remain advisory. Extension support is negotiated on the live
connection, not inferred from the card.
