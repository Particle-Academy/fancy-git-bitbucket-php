# Fancy Git — Bitbucket Cloud adapter for PHP

[![Fancified](art/fancified.svg)](https://particle.academy)

Bitbucket Cloud implementation of the Fancy Git provider contract. Bitbucket
Data Center is intentionally a separate future adapter.

API redirects stay on the configured origin (scheme, host and effective port),
with at most five hops. Same-origin write redirects keep Guzzle's strict mode
and callback. A custom `ClientInterface` that ignores Guzzle request options
must enforce its own redirect boundary. See [AGENTS.md](./AGENTS.md).

<!-- fancy-agents-note:start -->
> **For agents.** This package is listed on the Fancy MCP catalog server at
> `https://ui.particle.academy/mcp` (streamable HTTP, no API key; MCP id `fancy-ui`),
> with install commands and docs, alongside the rest of the kit. How an agent
> installs and uses this package is in [AGENTS.md](https://github.com/Particle-Academy/fancy-git-bitbucket-php/blob/main/AGENTS.md).
<!-- fancy-agents-note:end -->
