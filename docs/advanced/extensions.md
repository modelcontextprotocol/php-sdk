# Protocol extensions

MCP protocol extensions advertise additional, optional capabilities alongside the regular ones.
A server opts in with `Builder::enableExtension()`. The SDK announces the extension in the
`initialize` result of the handshake era, and in the `server/discover` result on revision
`2026-07-28`:

```php
use Mcp\Schema\Extension\Apps\McpApps;
use Mcp\Server\Server;

$server = Server::builder()
    ->setServerInfo('My Server', '1.0.0')
    ->enableExtension(new McpApps())
    ->build();
```

Pass one or more `ExtensionInterface` instances; multiple extensions can
be enabled in a single call. Enabling the same extension twice throws a
`LogicException`.

Clients (hosts) advertise the extensions they support the same way, via
`Client\Builder::enableExtension()`; the payload lands under
`capabilities.extensions` in the initialize request — or, on a modern revision,
under the client capabilities carried in each request's `_meta` envelope.

> Note: extensions enabled via `enableExtension()` are merged into the
> `extensions` capability even when you supply your own `ServerCapabilities` /
> `ClientCapabilities` via `setCapabilities()`. An enabled extension overrides
> any entry under the same id already present in those capabilities.

## Checking what the client negotiated

An extension is only in effect when both sides advertise it. On the server, a
handler can ask the `ClientGateway` from the injected `RequestContext` whether the
connected client did:

```php
use Mcp\Schema\Extension\Apps\McpApps;
use Mcp\Server\RequestContext;

public function getWeather(string $city, RequestContext $context): string
{
    if (!$context->getClientGateway()->supportsExtension(McpApps::EXTENSION_ID)) {
        // text-only fallback for hosts without MCP Apps support
    }
    // ...
}
```

A handshake-era client on a server without sessions always counts as not supporting the extension, see
[Serving without sessions](../run/sessions.md#serving-without-sessions).

## Writing your own extension

An extension implements `Mcp\Schema\Extension\ExtensionInterface`. If it only announces a
capability, extend `AbstractExtension` and define the identifier and the capability payload:

```php
use Mcp\Schema\Extension\AbstractExtension;
use Mcp\Schema\Extension\ExtensionIdentifier;

final class AuditExtension extends AbstractExtension
{
    public function getId(): ExtensionIdentifier
    {
        // a prefix is required, e.g. "com.example/"
        return new ExtensionIdentifier('com.example/audit');
    }

    public function getCapabilities(): array
    {
        // sent under capabilities.extensions["com.example/audit"]
        return ['retentionDays' => 30];
    }
}
```

Enable it with `Builder::enableExtension(new AuditExtension())`.

!!! warning
    A prefix whose second label is `modelcontextprotocol` or `mcp` (e.g. `io.modelcontextprotocol/`) is reserved for
    official extensions. The SDK doesn't refuse such an identifier, so choose a prefix of your own.

An extension that adds JSON-RPC methods also implements `getMessages()`, which returns the
request and notification classes of the new methods, so the SDK can parse them. To answer
those methods on a server, it implements `Mcp\Server\Extension\ServerExtensionInterface`,
whose `getRequestHandlers()` returns the [request handlers](custom-handlers.md) that answer
them. If two enabled extensions define
the same method, `enableExtension()` throws a `LogicException`. Extensions bring no
notification handlers: add those with `Builder::addNotificationHandler()`. They
[don't run on revision `2026-07-28`](custom-handlers.md#protocol-2026-07-28).

## Groups (`io.modelcontextprotocol/groups`)

The [groups extension][ext-groups] (a draft) lets a server bundle tools a model only needs for some tasks.
A client lists the groups with `groups/list` and fetches one with `groups/get`, which returns the group's
instructions and the complete definitions of its tools. Scoped tools leave `tools/list`, so the model starts
with a smaller tool list and pulls a group in when the task calls for it.

```php
use Mcp\Server\Server;

$server = Server::builder()
    ->addGroup(
        'billing',
        description: 'Refund orders and send invoices.',
        title: 'Billing',
        instructions: 'Look the order up with `lookup_order` before refunding it.',
    )
    ->addTool($lookupOrder, 'lookup_order')
    ->addTool($refundOrder, 'refund_order', groups: ['billing'])
    ->addTool($sendInvoice, 'send_invoice', groups: ['billing'])
    ->build();
```

`addGroup()` enables the extension. A tool discovered from attributes joins groups the same way, with
`#[McpTool(groups: ['billing'])]`. A tool can belong to several groups. A group needs instructions or at least
one tool, and a tool can only join a group declared with `addGroup()`: otherwise loading the elements throws
a `ConfigurationException`. Group names are 1 to 64 lowercase letters, digits and hyphens.

Scoping only changes what a client discovers:

- `tools/list` leaves scoped tools out for a client that declared the extension in its capabilities, and
  lists them as usual for any other client. The decision is made on every request, from the capabilities
  that request carries. If a shared cache sits in front of the server, key it on those capabilities, or keep
  `tools/list` private in your `CachePolicy`.
- `tools/call` runs a scoped tool whether or not the client fetched its group. Protect a tool with
  [authorization](../run/authorization.md), never by scoping it.
- `groups/list` and `groups/get` carry the `ttlMs` and `cacheScope` of the [`CachePolicy`](../run/caching.md) set with
  `Builder::setCachePolicy()`, under the method names `groups/list` and `groups/get`. By default they are not
  cached.
- `groups/get` for an unknown group answers `-32002`.

Scoped prompts and resources, and nested groups, are not supported yet.

## MCP Apps (`io.modelcontextprotocol/ui`)

The [MCP Apps extension][ext-apps] lets servers expose interactive HTML UIs as
resources. Clients that support it render them in sandboxed iframes and bridge
tool calls between the iframe (the *View*) and the server via the host.

A UI consists of two pieces wired together by `_meta.ui`:

1. **A resource** with URI scheme `ui://` and MIME type
   `text/html;profile=mcp-app`, returning the HTML body.
2. **A tool** linked to that resource via `UiToolMeta`, so the client knows to
   open the UI when the tool is invoked.

```php
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Extension\Apps\McpApps;
use Mcp\Schema\Extension\Apps\ToolVisibility;
use Mcp\Schema\Extension\Apps\UiResourceContentMeta;
use Mcp\Schema\Extension\Apps\UiResourceCsp;
use Mcp\Schema\Extension\Apps\UiResourcePermissions;
use Mcp\Schema\Extension\Apps\UiToolMeta;
use Mcp\Server\Server;

$server = Server::builder()
    ->enableExtension(new McpApps())
    ->addResource(
        fn () => new TextResourceContents(
            uri: 'ui://my-app',
            mimeType: McpApps::MIME_TYPE,
            text: file_get_contents(__DIR__.'/app.html'),
            meta: ['ui' => new UiResourceContentMeta(
                csp: new UiResourceCsp(connectDomains: ['https://api.example.com']),
                permissions: new UiResourcePermissions(geolocation: true),
                prefersBorder: true,
            )],
        ),
        'ui://my-app',
        mimeType: McpApps::MIME_TYPE,
        meta: ['ui' => McpApps::resourceMarker()],
    )
    ->addTool(
        $myToolHandler,
        'my_tool',
        meta: ['ui' => new UiToolMeta(
            resourceUri: 'ui://my-app',
            visibility: [ToolVisibility::Model, ToolVisibility::App],
        )],
    )
    ->build();
```

Note the two distinct `_meta.ui` shapes: the resource *descriptor* (its
`resources/list` entry) carries only an empty marker — `McpApps::resourceMarker()` —
flagging it as an MCP App, while the resource *content* returned by `resources/read`
carries the structured `UiResourceContentMeta` with the actual CSP and permission
configuration. The marker is a convention of this SDK. The MCP Apps specification doesn't
define it: it allows the structured metadata on the descriptor too, and its example descriptor
has no `_meta`.

### Attribute-based discovery

The same linkage works with `#[McpResource]` / `#[McpTool]`, since both accept a
`meta` array and PHP allows `new` in attribute arguments. The one difference is the
descriptor marker: `McpApps::resourceMarker()` is a method call and cannot appear
in an attribute, so spell it as `new \stdClass()` there.

```php
use Mcp\Schema\Content\TextResourceContents;
use Mcp\Schema\Extension\Apps\McpApps;
use Mcp\Schema\Extension\Apps\ToolVisibility;
use Mcp\Schema\Extension\Apps\UiToolMeta;
use Mcp\Server\Capability\Attribute\McpResource;
use Mcp\Server\Capability\Attribute\McpTool;

final class WeatherApp
{
    #[McpResource(uri: 'ui://my-app', mimeType: McpApps::MIME_TYPE, meta: ['ui' => new \stdClass()])]
    public function view(): TextResourceContents { /* as above */ }

    #[McpTool(name: 'my_tool', meta: ['ui' => new UiToolMeta(resourceUri: 'ui://my-app', visibility: [ToolVisibility::Model, ToolVisibility::App])])]
    public function myTool(string $city): string { /* ... */ }
}
```

### Server-side DTOs

| Class | Purpose |
| --- | --- |
| `McpApps` | Extension marker; provides `EXTENSION_ID`, `MIME_TYPE`, `URI_SCHEME` constants. |
| `UiToolMeta` | Tool `_meta.ui` payload: `resourceUri` + `visibility`. |
| `ToolVisibility` | Enum: `Model`, `App`. |
| `UiResourceContentMeta` | Resource content `_meta.ui`: `csp`, `permissions`, `domain`, `prefersBorder`. |
| `UiResourceCsp` | CSP allow-lists: `connectDomains`, `resourceDomains`, `frameDomains`, `baseUriDomains`. |
| `UiResourcePermissions` | Sandbox permissions: `camera`, `microphone`, `geolocation`, `clipboardWrite`. |

### Writing the HTML view

The View and host exchange `JSONRPCMessage` **objects** (not JSON strings) via
`window.parent.postMessage`. Before the host forwards `tools/call`,
`tool-input`, or `tool-result`, the View must complete the spec-mandated
handshake:

1. View → Host: `ui/initialize` request
2. Host → View: response with `hostCapabilities`, `hostInfo`, `hostContext`
3. View → Host: `ui/notifications/initialized`

After the handshake, the View sends `ui/notifications/size-changed` whenever the
iframe wants to resize.

See the [`ext-apps` repository][ext-apps] for the full protocol, official
TypeScript SDK (`@modelcontextprotocol/ext-apps`), and view-side examples. A
working minimal view is included in
[`examples/server/mcp-apps/weather-app.html`](https://github.com/modelcontextprotocol/php-sdk/blob/main/examples/server/mcp-apps/weather-app.html).

[ext-apps]: https://github.com/modelcontextprotocol/ext-apps
[ext-groups]: https://github.com/modelcontextprotocol/progressive-disclosure-wg/pull/19
