# Dependency update policy

This page explains which versions of PHP and of other packages the SDK supports, and how they are kept up to
date.

## PHP versions

Every 1.x release supports PHP 8.2 and later. Only a major release raises the minimum PHP version.

The continuous integration (CI) runs the tests on every supported PHP version. It also runs them on the next PHP
version while that version is still in development, so the SDK can support it on release day.

## Packages

The runtime dependencies of `mcp/sdk` and of its packages `mcp/schema`, `mcp/client` and `mcp/server` are listed in
their `composer.json` files. Their version ranges are wide, so that the SDK fits next to the other dependencies of
your application. For example, `symfony/uid` accepts the versions 5.4, 6.4, 7.3 and later, and 8.x.

CI tests every supported PHP version twice: once with the lowest versions these ranges allow, and once with the
highest.

Version ranges change as follows:

- A patch or minor release can add a new major version of a dependency to its range.
- Only a minor or major release removes a version from a range. `CHANGELOG.md` lists each removal.
  As an exception, a patch release can raise the lower bound of a range to a version that fixes a security
  vulnerability.

The SDK doesn't install optional packages for you. If a feature needs one, the SDK throws an exception that names
the package to install.

## Automated updates

Dependabot checks the Composer dependencies and the GitHub Actions workflows every week. When a new major version
of a dependency is released, it opens a pull request that adds the version to the range in the root
`composer.json`. The `composer.json` files of the packages are then updated by hand to the same range. Dependabot security
updates also cover the npm packages that the interoperability tests use.

## Security fixes

Report a vulnerability as explained in the
[security policy](https://github.com/modelcontextprotocol/php-sdk/blob/main/SECURITY.md). A fix for a vulnerability
in the SDK, or in one of its dependencies, ships in a patch release.
