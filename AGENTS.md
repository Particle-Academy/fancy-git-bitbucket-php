# Using the PHP Bitbucket adapter

Install this package and supply a Guzzle client to
`new BitbucketProvider($client, $token)`. The existing fancy-git provider contract
offers repository, review, comparison and check operations; see README.md.

The base address is HTTPS only. An HTTP setup must switch to HTTPS and replace
the old token before upgrading. Pass refs as data; invalid path operands and
malformed token values are refused before requesting. Refused redirect messages
omit credentials, addresses and private request bodies. Guzzle connection errors
keep their diagnostic reason with the token scrubbed and no client exception
chain. Exceptions from an app's token supplier or callback pass through unchanged.

The adapter sets a per-request origin guard and a five-hop maximum through
Guzzle options. Same-origin redirects, including writes, retain the client's
existing strict setting and callback. An app that disabled redirects keeps that
behavior. Other `ClientInterface` implementations remain supported, but a
custom client that ignores Guzzle request options must do its own redirect
check: the adapter cannot prevent a redirect that client already followed
inside one call before returning a final response.
