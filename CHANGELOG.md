# Changelog

All notable changes to `particle-academy/fancy-git-bitbucket` are documented here.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

> **Pre-1.0:** breaking changes may land in MINOR releases.

## [Unreleased]

## [0.4.1] - 2027-01-01

### Security

- API redirects stay on the configured scheme, host and effective port, with
  at most five hops. Same-origin redirects retain Guzzle's behavior for reads
  and writes, including an app's strict setting and redirect callback. Redirect
  refusals name the cause without an address, body or token. Connection failures
  retain their diagnostic reason with the token scrubbed and no client exception
  chain; exceptions from app code keep their type and instance.
  **Consumer action:** update the adapter and its locked dependencies. Update
  `particle-academy/fancy-git` to 0.2.2 on its maintenance line, or 0.5.0 and later.
  A custom `ClientInterface` implementation that ignores Guzzle request options
  must enforce its own redirect boundary. No dependency or platform floor changes.

## [0.4.0] - 2026-12-26

### Security

- **A base URL must use https.** The constructor accepted a
  plain `http` base URL and sent the access token over it unencrypted, readable by
  anything on the network path. It is now refused with `invalid_argument` before
  anything is sent, as the GitLab adapter already does. So is a base URL that is
  empty or relative, has credentials, a query, a fragment, whitespace, a control
  character or a backslash, or whose path is not made of plain segments. The
  message never repeats the URL, which may hold a password.

  **What you must do:** upgrade. If you pass an `http` base URL, change it to
  `https` and replace the token, because it has been sent in the clear. If your base
  URL carries a user name or password, take it out. The default needs
  no change.

### Changed

- **BREAKING: `listReviews` with no `state` returns reviews in every state.** It
  returned only the open ones, while the contract and the GitHub adapter mean "all"
  by leaving it out. `open` and `draft` still return the open ones.

  **What you must do:** pass `['state' => 'open']` to keep the old list.

### Fixed

- **A draft is a draft.** `createReview` ignored `draft`, so the pull request opened
  ready to merge; it now sends Bitbucket's `draft` field when `draft` is true. An open
  pull request Bitbucket marks as a draft now has the state `draft`, where it read
  as `open`. `['state' => 'open']` still lists both, as in the GitHub adapter.

  **What you must do:** if you compare a returned state with `open`, also accept
  `draft` where you want drafts included.
- **`limit` is held to 10 to 50 in `listReviews`.** It was sent as given.
  Atlassian documents 10 to 100 for its lists in general and says an individual
  list may differ; the pull request list answers 400 `Invalid pagelen` above 50. A
  `limit` that is not a number is the default, 30.

  **What you must do:** nothing, unless you ask for more than 50 at a time: follow
  `nextCursor` for the rest.

## [0.3.3] - 2026-12-24

### Security

- **Guzzle's minimum is now 7.19.1.** Older Guzzle releases have published
  advisories; the most serious (high,
  [GHSA-jxpx-53gf-mvvw](https://github.com/guzzle/guzzle/security/advisories/GHSA-jxpx-53gf-mvvw))
  lets a request's `Proxy` header set the outgoing HTTP proxy on CLI application
  servers. This package only named 7.15.1 as its minimum, so an app could stay on an
  affected version. Upgrade: `composer update particle-academy/fancy-git-bitbucket -W`. Nothing else changes.

## [0.3.2] - 2026-12-23

### Fixed

- **The LICENSE file carries the full MIT text.** It was shortened before. The licence itself is unchanged, so there is nothing to do.

## [0.3.1] - 2026-12-22

### Security

- **The token no longer appears in exception messages.** A token holding a
  newline (often one read from a file or environment variable) reached the
  PSR-7 header check, whose `InvalidArgumentException` quoted the whole
  `Authorization` header, token included, and escaped as a non-`GitException`.
  A token is now checked before anything is sent: a non-string, or one holding
  whitespace or a control character, is refused with `invalid_argument` and a
  message that does not include it. Separately, an error built from
  Bitbucket's response body, or from a network failure, carried whatever the
  server or proxy echoed; the token is now scrubbed (`[REDACTED]`) from those
  messages, before the 500-character cut so no prefix of it survives.
  `null` and `''` still send an anonymous request.

  **What you must do:** upgrade. If your logs may hold such messages, rotate
  the token. A token with a trailing newline is now an error rather than a
  leak: trim it.
- **An owner, repository name or ref can no longer change which API endpoint a
  request reaches.** `rawurlencode('..')` is still `..`, so an owner, name,
  `head` or `revision` of `.` or `..` moved the request to another path, with
  the token attached. Every operation now refuses, with `invalid_argument` and
  before anything is sent, an owner or name that is empty, `.`, `..`, or holds
  a slash, backslash, whitespace or control character, and a ref (`base`,
  `head`, `revision`) that is empty, holds whitespace or a control character,
  or has a `.` or `..` component. A workspace UUID (`{…}`) and a ref with a
  slash are still accepted.

  **What you must do:** upgrade. A real Bitbucket workspace, repository or ref
  never takes any of these shapes, so valid calls are unaffected; if you pass
  input from users, catch `invalid_argument` as you would a 404.

## [0.3.0] — 2026-11-19

### Changed

- Rebranded the display name to Fancy Dev Kit (README and package description). Package names, the npm scope, URLs and the `fancy-ui` MCP id are unchanged.
- **Docs:** `AGENTS.md` added: the guide to using this package (install, its entries on the Fancy MCP catalog server, API essentials, traps). `CONTRIBUTING.md` added for the contributor notes, with `CLAUDE.md` as a symlink to it. The README points to the MCP server and to `AGENTS.md`. No code changed; nothing to do.
- CI: re-pin org third-party allowlist to 2614224
- Tests moved to Pest (`^5.0`); `phpunit/phpunit` removed from require-dev (Pest brings it transitively). No runtime change.

### Fixed

- **`listReviews()`'s `nextCursor` is the page number.** It was the whole query
  string of Bitbucket's `next` URL (`state=OPEN&page=2&pagelen=2`), which, fed
  back as `cursor`, was sent as `page=state%3DOPEN...` and ended a walk early.
  It is now the `page` value, as the TypeScript twin returns it. If you stored
  cursors from earlier releases, start the walk again.
- **Bitbucket's failures are `GitException`s with the fancy-git code.** They
  were Guzzle exceptions with no code. Now 401/403 `auth`, 404 `not_found`,
  400/422 `invalid_argument`, 405 `unsupported`, 409 `conflict`, 429
  `rate_limited`, otherwise `unknown`, with the HTTP status as the exception
  code and Bitbucket's own message in the text; a transport failure is
  `unknown`. **If you caught `GuzzleHttp\Exception\ClientException` or
  `ServerException` from this adapter, catch `FancyGit\Error\GitException`
  instead.**
- **A GET that answers 5xx is retried, at most twice** (100 ms then 200 ms
  apart). A POST is never replayed. Found, with the two above, by the
  fancy-labs git-adapter test.

## [0.2.0] — 2026-08-07

### Changed

- **BREAKING — PHP 8.3 is no longer supported.** `require.php` moves from `^8.3` to `^8.4`.

  **What you must do:** on PHP 8.4 or newer, nothing. On 8.3, either upgrade PHP first or stay on the previous release — it keeps working and is unaffected by this.

- CI now tests PHP 8.4 only, instead of a matrix spanning versions this package no longer claims to support. A matrix that tests what the manifest forbids is worse than none — it reports green for a combination nobody can install.

### Why

These are the kit 0.5 platform floors. The suite was split across PHP 8.2 and 8.3 with the framework spanning 11–13, so no package could rely on anything newer than its weakest sibling. Every PHP package in the kit takes the same floors at once, so a consumer never has to resolve a mix.

Pre-1.0, so this lands in a MINOR. **No API changed, nothing was removed, nothing was renamed** — only what the package requires.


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
