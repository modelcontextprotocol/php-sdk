# Roadmap

This roadmap lists the work toward version 1.0.0 of the SDK, and toward Tier 1 of the
[MCP SDK tiers](https://modelcontextprotocol.io/community/sdk-tiers) after that. Where the SDK stands on each tier
requirement is shown in [SDK tier target](docs/sdk-tier.md).

## Toward 1.0.0

1.0.0 comes after two pre-releases: `1.0.0-BETA1` and `1.0.0-RC1`. From 1.0.0 on, the SDK follows the backward
compatibility promise described in [Versioning and deprecations](docs/deprecation-policy.md).

### Breaking changes before 1.0.0-BETA1

All planned breaking changes land before the first beta. A breaking change that misses it moves to 2.0.

- [ ] Split `RegistryInterface` by role and let element sources return values
  ([#495](https://github.com/modelcontextprotocol/php-sdk/issues/495))
- [ ] Give handlers a type that can be decorated, in place of a bare `Closure`
  ([#468](https://github.com/modelcontextprotocol/php-sdk/issues/468))
- [ ] Add the extension points of SEP-3371 and freeze the extension interfaces
  ([#778](https://github.com/modelcontextprotocol/php-sdk/issues/778),
  [#782](https://github.com/modelcontextprotocol/php-sdk/issues/782))
- [ ] Split the transport API into a public `TransportInterface` and an internal part for fibers and callbacks
  ([SEP-3498](https://github.com/modelcontextprotocol/modelcontextprotocol/pull/3498))
- [ ] Generate tool schemas with `symfony/json-schema`
  ([#356](https://github.com/modelcontextprotocol/php-sdk/issues/356),
  [#740](https://github.com/modelcontextprotocol/php-sdk/pull/740))
- [ ] Answer invalid tool arguments with a tool error, and let session stores report failures
  ([#763](https://github.com/modelcontextprotocol/php-sdk/issues/763),
  [#809](https://github.com/modelcontextprotocol/php-sdk/issues/809))
- [ ] Settle the client API for sending requests, including input-required rounds
  ([#767](https://github.com/modelcontextprotocol/php-sdk/issues/767))
- [ ] Mark experimental code with `@experimental`
- [ ] Make the STDIO framing replaceable, so that HTTP/2 over STDIO can be added
  ([SEP-3646](https://github.com/modelcontextprotocol/modelcontextprotocol/pull/3646))
- [x] Split the SDK into the packages `mcp/schema`, `mcp/client` and `mcp/server`
  ([#489](https://github.com/modelcontextprotocol/php-sdk/issues/489))

### Stabilizing before 1.0.0

- [ ] Fix the open bugs
- [ ] Document every core feature, the extension points and what `@experimental` means
- [ ] Keep all conformance tests passing on revisions `2025-11-25` and `2026-07-28`
- [ ] Release `1.0.0-RC1`, then 1.0.0 when no blocker is reported

### After 1.0.0

- [ ] Request a tier assessment, see [Moving to Tier 2](docs/sdk-tier.md#moving-to-tier-2)

## Toward Tier 1

Tier 1 requires more than Tier 2 in four areas:

- [ ] Pass every conformance test on the latest stable release. The SDK passes all of them on `main` today.
- [ ] Triage new issues within two business days, and fix critical bugs within seven days.
- [ ] Support the features of a new protocol revision before the revision is released, on a timeline agreed
  for each revision.
- [ ] Document every feature with an example. The last audit named these gaps: subscribing to and unsubscribing
  from resources, embedded resources in prompts, URL-mode and default values in elicitation, `ping` and
  cancellation.

## Protocol extensions

Protocol extensions don't count for any tier. The SDK tags an extension as `@experimental` while the
specification lists it as Experimental or Beta, so it can still change after 1.0.0.

- [x] MCP Apps (SEP-1865, Stable)
- [x] OAuth client credentials and enterprise-managed authorization (Stable); announcing them as extensions is
  still open ([#721](https://github.com/modelcontextprotocol/php-sdk/issues/721))
- [ ] Tasks (SEP-2663, Beta, [#776](https://github.com/modelcontextprotocol/php-sdk/pull/776))
- [ ] Skills (Beta, [#372](https://github.com/modelcontextprotocol/php-sdk/pull/372)) and groups
  ([#785](https://github.com/modelcontextprotocol/php-sdk/pull/785))

## Out of scope

- Acting as an OAuth authorization server. The server SDK is a resource server only, see
  [ADR 0001](adr/0001-oauth-authorization-server-out-of-scope.md) and [ADR 0002](adr/0002-resource-server-only.md).
- The features listed in [Intentionally not implemented](docs/sdk-tier.md#intentionally-not-implemented).
