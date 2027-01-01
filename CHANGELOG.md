# Changelog

All notable changes to `particle-academy/fancy-git-bitbucket` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Pre-1.0:** breaking changes may land in MINOR releases.

## [Unreleased]

## [0.1.2] - 2027-01-01

### Security

- **Security change that stops HTTP-configured setups:** the base address must
  use HTTPS without credentials, query or fragment. Over plain HTTP the access
  token is readable by anything on the network path. **Consumer action:** switch
  to HTTPS and replace the token previously used with an HTTP base address.
- Requests remain on the configured origin across redirects, bounded to five
  hops. Same-origin redirects keep Guzzle's behavior, including writes and an
  app's strict setting/callback. Redirect refusals identify the cause without
  addresses, request bodies or credentials. Connection failures keep their reason
  with the token scrubbed and no client exception chain. Exceptions from app code
  pass through unchanged. A custom client that ignores Guzzle's request options must do its
  own redirect check. Update this package and its locked dependencies when
  handling remote API responses.
- Repository/ref operands and token values are checked before requesting.
  Guzzle's minimum is 7.17.4 for the response-header parsing advisory
  GHSA-q8xj-qg45-4pvq, which can affect redirects in this adapter. The local lock
  uses 7.19.1 with the existing promises/PSR-7 updates it requires. Also update
  `particle-academy/fancy-git` to 0.2.2 on this line, or 0.5.0 and later; its
  compatibility range is unchanged. No PHP minimum change or new dependency.

### Changed

- Widened the `particle-academy/fancy-git` requirement from `^0.1.0` to `>=0.1 <2.0`, so a sibling
  minor release is an upgrade and not a resolver conflict. **No action needed** —
  widening a range only adds candidates; the version you have today still resolves.

  A caret on a `0.x` range locks the MINOR, so every one of these pinned a
  sibling at whatever it happened to be on the day it was written, and each
  sibling release then read as a conflict to Composer/npm rather than an
  upgrade. Nothing in this package was using an API the newer minors removed
  — the range was the whole problem.

## [0.1.1] - 2026-07-23

### Security

- Raised the `guzzlehttp/guzzle` floor from `^7.9` to `^7.15.1` and refreshed the
  lockfile to 7.15.1. This closes four Guzzle advisories that `^7.9` still
  allowed (Proxy-Authorization leaking to origin on cross-host redirect,
  host-only cookie scope not preserved, unbounded response cookies DoS, and URI
  fragments disclosed in redirect `Referer` headers).

  **Action:** run `composer update guzzlehttp/guzzle` to pull 7.15.1. The raised
  floor means `composer update` can no longer resolve a vulnerable Guzzle for
  consumers of this package.
