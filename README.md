# Fancy Git — Bitbucket Cloud adapter for PHP

Bitbucket Cloud implementation of the Fancy Git provider contract. Bitbucket
Data Center is intentionally a separate future adapter.

Construct `BitbucketProvider($client, $token, $baseUrl)` with an existing Guzzle
client. The default base is `https://api.bitbucket.org/2.0`; only HTTPS bases
without credentials, query or fragment are accepted. An HTTP-configured app must
switch to HTTPS and replace the token previously used over HTTP.

Redirects remain on the same scheme, host and effective port, with at most five
hops. Existing same-origin write redirects, strict mode and redirect callbacks
are preserved. A client that has disabled redirects still does not follow them.
An app's own `ClientInterface` implementation that ignores Guzzle request options
must enforce its own redirect boundary. Operands and token values are checked
before requesting; request exceptions do not retain a credential-bearing request.
