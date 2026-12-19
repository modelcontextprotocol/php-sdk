# SDK tier target

The MCP project sorts its SDKs into three [tiers](https://modelcontextprotocol.io/community/sdk-tiers):
Tier 1 (Fully Supported), Tier 2 (Commitment to Full Support) and Tier 3 (Experimental). Each tier has
requirements for conformance, releases, issue handling, documentation and policies. This page shows where the
PHP SDK stands on each of them.

## Current tier

The PHP SDK is in Tier 3. This comes from the last audit, in
[modelcontextprotocol/modelcontextprotocol#3274](https://github.com/modelcontextprotocol/modelcontextprotocol/issues/3274)
(2026-08-19). At that time, client conformance and the missing stable release blocked Tier 2.

The SDK targets Tier 2 with its 1.0.0 release, and Tier 1 after that.

## Tier 2 requirements

| Requirement             | Where the SDK stands                                                                         |
|-------------------------|----------------------------------------------------------------------------------------------|
| Conformance tests       | Met. The weekly runs pass every check, see [Conformance](#conformance).                      |
| New protocol features   | Met. Revision `2026-07-28` was supported in less than a month.                               |
| Issue triage            | Met. Every open issue has a label.                                                           |
| Critical bug resolution | Met. No issue with the `P0` label is open.                                                   |
| Stable release          | **Open.** No release 1.0.0 or later yet, see the [releases][releases].                        |
| Documentation           | Met. This documentation covers the server and the client, with [examples](examples.md).      |
| Dependency policy       | Met. See [Dependency update policy](dependency-policy.md).                                   |
| Roadmap                 | Met. See [ROADMAP.md][roadmap], which plans the way to 1.0.0 and to Tier 1.                   |

The SDK also documents its breaking change policy, which Tier 1 requires. See
[Versioning and deprecations](deprecation-policy.md).

[releases]: https://github.com/modelcontextprotocol/php-sdk/releases
[roadmap]: https://github.com/modelcontextprotocol/php-sdk/blob/main/ROADMAP.md

## Conformance

The [conformance test suite](https://github.com/modelcontextprotocol/conformance) runs against the server and the
client of the SDK, once for revision `2025-11-25` and once for `2026-07-28`. It runs on every pull request and
every week, and the [README](https://github.com/modelcontextprotocol/php-sdk#protocol-conformance) shows the
weekly scores.

The files `tests/Conformance/conformance-baseline-2025-11-25.yml` and
`tests/Conformance/conformance-baseline-2026-07-28.yml` list the scenarios that are expected to fail. Both lists
are empty.

## Moving to Tier 2

The tiers count conformance on the latest stable release. So the request for Tier 2 follows the 1.0.0 release:

1. Release 1.0.0 with all conformance tests passing.
2. Check the SDK against the tier requirements again.
3. Open an issue in [modelcontextprotocol/modelcontextprotocol](https://github.com/modelcontextprotocol/modelcontextprotocol)
   with the results. The SDK Working Group decides on the tier.

[ROADMAP.md][roadmap] lists the work before 1.0.0, and what Tier 1 needs on top of Tier 2.

## Intentionally not implemented

- **The HTTP+SSE transport** of revision `2024-11-05`. The specification
  deprecates it in favor of Streamable HTTP, the only HTTP transport of the
  SDK's server and client.
- **`notifications/elicitation/complete`**. On revision `2025-11-25`, a server
  may send this optional notification when a URL-mode elicitation finishes.
  The SDK neither sends nor handles it.
