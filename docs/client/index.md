# Clients

The client side is for applications that *use* MCP servers: you connect to a server,
discover what it offers, and call it. The API is synchronous — every method returns a
result or throws. A tool can report its own failure in the result, see
[Tool errors](errors.md#tool-errors).

A client runs one request at a time. Calling a request method such as `callTool()` or
`listTools()` from an active request's callback throws `LogicException` before the new
request is sent. Run follow-up requests after the current call returns, or use a separate
client with its own transport.

```php
use Mcp\Client\Client;
use Mcp\Client\Transport\StdioTransport;

// Build and configure the client
$client = Client::builder()
    ->setClientInfo('My Client', '1.0.0')
    ->setInitTimeout(30)
    ->setRequestTimeout(120)
    ->build();

// Create a transport
$transport = new StdioTransport(
    command: 'php',
    args: ['/path/to/server.php'],
);

// Connect and use the server
$client->connect($transport);
$tools = $client->listTools();
$client->disconnect();
```

* **[Connecting to a server](connecting.md)** — the builder, the connection lifecycle,
  and what the server told you about itself when connecting.
* **[Transports](transports.md)** — launching a local server process (STDIO) or talking
  to a remote one (HTTP).
* **[Authorization](authorization.md)** — connecting to a server that wants an OAuth
  token, and how the client goes and gets one.
* **[Tools, resources & prompts](capabilities.md)** — listing and calling everything a
  server exposes, including progress callbacks and completions.
* **[Server-initiated requests](server-requests.md)** — the other direction: log
  messages, sampling requests, and elicitations the server sends *you*.
* **[Error handling](errors.md)** — which exception means what, plus a complete
  end-to-end example.
* **[Protocol versions](../protocol-versions.md#speaking-it-from-a-client)**: the client
  prefers revision `2026-07-28` and falls back to `2025-11-25` when the server doesn't speak it.
