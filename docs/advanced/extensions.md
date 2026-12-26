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

## Skills (`io.modelcontextprotocol/skills`)

The [Skills extension][ext-skills] (SEP-2640) lets servers ship **skills** —
multi-step workflow instructions that tell an agent *how to orchestrate* tools to
reach a goal. Each skill file is served through the existing **Resources**
primitive (`skill://<skill-path>/SKILL.md` plus any supporting files), and the
extension adds two mandatory RPC methods:

- `skills/list` — enumerates the skills a server serves, paginated like
  `resources/list`.
- `skills/get` — returns the entry for a single skill by its `SKILL.md` URI.

Both return a `Skill` entry: the skill's frontmatter verbatim, and a complete,
`{uri, digest, size}` manifest of every file the skill comprises (`SKILL.md`
included), so a host can build its registry, present the skill for approval, and
verify every later read without fetching anything first.

The simplest way to expose a directory of skills is `addSkillsFromDirectory()`,
which auto-enables the extension and registers every skill it finds:

```php
use Mcp\Server\Server;

$server = Server::builder()
    ->setServerInfo('My Server', '1.0.0')
    ->addSkillsFromDirectory(__DIR__.'/skills')
    ->build();
```

Given this layout, the following `skill://` resources are registered, and a
matching `Skill` entry is added to the `skills/list`/`skills/get` catalog:

```
skills/
├── code-review/
│   ├── SKILL.md                 → skill://code-review/SKILL.md
│   └── references/SECURITY.md   → skill://code-review/references/SECURITY.md
└── acme/billing/refunds/
    └── SKILL.md                 → skill://acme/billing/refunds/SKILL.md
```

Each `SKILL.md` is served as `text/markdown`. Its YAML frontmatter's `name` and
`description` become the resource `name`/`description`; any remaining frontmatter
keys are exposed under the `io.modelcontextprotocol.skills/` `_meta` namespace on
the resource, and pass through verbatim in the `skills/list`/`skills/get` entry's
`frontmatter`. Supporting files are served with a MIME type guessed from their
extension/content.

```yaml
---
name: code-review
description: Review a pull request for correctness, security, and style.
metadata:
  version: "1.0.0"
  tags: "review quality"
---

# Code Review
...
```

> The frontmatter `name` **must** equal the final segment of the skill's directory
> path (`code-review/` → `name: code-review`), and `description` is required. The
> name follows the Agent Skills rules: 1 to 64 characters of lowercase letters,
> digits and single hyphens, with no hyphen at the start or end. The description
> has at most 1024 characters. A violation throws an `InvalidArgumentException`.

A `SKILL.md` without frontmatter inside a skill, such as a template the skill ships, is
served as a plain file. A nested skill's supporting files are part of both manifests.

`compatibility` must be a string of 1 to 500 characters, as the Agent Skills
specification says. `metadata`, `allowed-tools` and every other field pass through
unchanged. Frontmatter that cannot be sent as JSON (`.inf`, `!!binary`) or that uses a PHP
tag (`!php/object`) is rejected.

Two skills must not share a path. A second skill at an already registered `skill://` path
throws an `InvalidArgumentException`.

Hidden files and folders (`.env`, `.git/`) are neither listed nor served. File
and folder names are percent-encoded in the URIs, so `my docs/a b.md` becomes
`skill://my-skill/my%20docs/a%20b.md`.

The server declares the `resources` capability whenever the extension is enabled.
`setCapabilities()` therefore has to keep `resources` on.

The frontmatter is sent as parsed, so a host that compares it with the file sees
the same content. YAML reads an unquoted date like `2025-01-02` as a date, which has
no single JSON form. Such a value throws an `InvalidArgumentException`, so quote it
(`"2025-01-02"`). The Agent Skills specification keeps custom fields like `version`
and `tags` under `metadata`, as strings, as the example above does.

A file that changes after `addSkillsFromDirectory()` ran is no longer served, because
it would not match the digest in the manifest. `resources/read` fails until the
server restarts.

The extension fixes two per-skill limits so every conforming host knows what it
must accept: 512 resources and 16 MiB total content. `addSkillsFromDirectory()`
throws if a skill exceeds either.

Parsing `SKILL.md` frontmatter requires the [`symfony/yaml`][symfony-yaml]
component, which is a dependency of this SDK.

### Server-side classes

| Class | Purpose |
| --- | --- |
| `McpSkills` | Schema side of the extension: `EXTENSION_ID`, `MIME_TYPE`, `URI_SCHEME`, `ENTRY_POINT`, `META_PREFIX` constants, the capability payload and the two messages. |
| `SkillsExtension` | Server side: answers `skills/list` and `skills/get` from a `SkillRegistry`. |
| `SkillProvider` | Walks a directory and registers each skill (and its files) as `skill://` resources, recording each skill's manifest in a `SkillRegistry`. |
| `SkillRegistry` | The skills a server serves, keyed by `SKILL.md` URI; backs `skills/list`/`skills/get`. |
| `FrontmatterParser` | Splits a `SKILL.md` into its YAML frontmatter and markdown body. |
| `SkillMetadata` | Value object for parsed frontmatter: `name`, `description`, `extra`. |
| `Skill` | One `skills/list`/`skills/get` entry: `uri`, `frontmatter`, `resources`. |
| `SkillResource` | One file of a skill's manifest: `uri`, `digest`, `size`. |

A complete example lives in
[`examples/server/skills/`](https://github.com/modelcontextprotocol/php-sdk/blob/main/examples/server/skills/).

[ext-skills]: https://github.com/modelcontextprotocol/ext-skills
[symfony-yaml]: https://github.com/symfony/yaml

[ext-apps]: https://github.com/modelcontextprotocol/ext-apps
