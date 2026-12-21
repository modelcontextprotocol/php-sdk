# Versioning and deprecations

The SDK follows [Semantic Versioning](https://semver.org/). This page explains which changes a release can
contain, which code the backward compatibility promise covers and how the SDK deprecates features.

## Versions before 1.0

Until 1.0.0, any release can contain breaking changes. `CHANGELOG.md` lists each one with a `[BC Break]` marker,
grouped by component.

## From 1.0 on

From 1.0.0 on, the SDK follows
[Symfony's backward compatibility promise](https://symfony.com/doc/current/contributing/code/bc.html):

- A patch release (e.g. `1.0.1`) fixes bugs.
- A minor release (e.g. `1.1.0`) adds features and can deprecate code. It doesn't break code that uses the SDK.
- Only a major release (e.g. `2.0.0`) removes deprecated code or contains other breaking changes.

Like Symfony, the SDK can break backward compatibility in a minor or patch release when this is the only way to
fix a security issue.

Pre-releases such as `1.0.0-BETA1` and `1.0.0-RC1` come before 1.0.0. The promise starts with 1.0.0 itself.

### What the promise covers

The promise covers the public PHP API of `mcp/sdk` and of its packages `mcp/schema`, `mcp/client` and
`mcp/server`. Symfony's page explains which changes this allows, for example to a class that you extend or to an
interface that you implement.

Two kinds of code are not covered:

- Code tagged `@internal` is used by the SDK itself. Don't use it in your application. It can change in any
  release.
- Code tagged `@experimental` follows the rules of
  [Symfony's experimental features](https://symfony.com/doc/current/contributing/code/experimental.html). It can
  change or be removed in any release. The tag is meant for features whose specification can still change,
  for example protocol extensions that the specification doesn't list as Stable yet.

## Deprecations

The MCP specification (SEP-2596) defines a formal feature lifecycle: **Active → Deprecated → Removed**,
with a minimum of twelve months between a feature being marked deprecated and its earliest possible removal.
Deprecating a feature needs a SEP. Once the window has elapsed, the Core Maintainers decide on the removal,
which needs no SEP of its own.

The PHP SDK mirrors that window for anything it deprecates, whether the deprecation originates in the spec
or is SDK-internal (an API shape the SDK wants to retire independently of the protocol). From 1.0 on, a
deprecated element stays for at least twelve months. After that, a major release can remove it.

### What a deprecation looks like here

A deprecated element carries a PHP `@deprecated` tag naming the protocol revision (or SDK version, for an
SDK-internal deprecation) that introduced the deprecation and the earliest removal date, twelve months out:

```php
/**
 * @deprecated since protocol revision 2026-07-28 (SEP-2577), earliest removal 2027-07-28.
 */
```

The deprecated `ClientGateway` methods (`log()`, `sample()` and `listRoots()`) and the client's handlers for
logging, sampling and roots also call `trigger_deprecation()`. This raises a silenced `E_USER_DEPRECATED`
error, which your error handler or test tooling can report. Schema classes only carry the tag.
