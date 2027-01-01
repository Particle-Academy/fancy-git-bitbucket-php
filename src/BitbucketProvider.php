<?php

declare(strict_types=1);

namespace FancyGit\Bitbucket;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\Provider\GitProvider;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use GuzzleHttp\Exception\TooManyRedirectsException;
use GuzzleHttp\Psr7\Uri;
use GuzzleHttp\Psr7\UriComparator;
use GuzzleHttp\Psr7\UriResolver;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\UriInterface;

final class BitbucketProvider implements GitProvider
{
    /** How many times a GET that answered 5xx is sent again. Never a POST. */
    public const GET_RETRIES = 2;

    /** The wait before retry n is n times this. */
    public const RETRY_DELAY_MS = 100;

    private const DEFAULT_PAGE_LENGTH = 30;

    /** Bitbucket documents 10 as the least `pagelen` and 100 as the most, over all its lists. */
    private const MIN_PAGE_LENGTH = 10;

    /** The pull request list takes less than the general 100: it answers 400 "Invalid pagelen" above 50. */
    private const MAX_PAGE_LENGTH = 50;

    /** Every state of a pull request. Bitbucket lists only OPEN ones when it is given none. */
    private const ALL_STATES = ['OPEN', 'MERGED', 'DECLINED', 'SUPERSEDED'];

    private readonly string $baseUrl;

    /**
     * @param  ClientInterface  $client  sends the requests, each to an absolute
     *                                   URL under `$baseUrl`; a `base_uri` of
     *                                   its own is not used
     * @param  string|callable():string|null  $token
     * @param  string  $baseUrl  https only
     */
    public function __construct(private readonly ClientInterface $client, #[\SensitiveParameter] private readonly mixed $token = null, #[\SensitiveParameter] string $baseUrl = 'https://api.bitbucket.org/2.0')
    {
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);
    }

    /**
     * Validate a base URL and return its canonical form: https, a lower-case
     * host, an optional port and path, and no trailing slash.
     *
     * @throws GitException invalid_argument. The URL is deliberately NOT echoed,
     *                      because a rejected URL may be one carrying a password
     */
    public static function normalizeBaseUrl(#[\SensitiveParameter] string $url): string
    {
        // Control characters, whitespace and backslashes first: parsers disagree
        // about all three, and a URL two parsers read differently is how a
        // request reaches a host other than the one that was checked.
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            throw self::invalid('The Bitbucket base URL is empty or contains whitespace, control characters or a backslash.');
        }

        $separator = strpos($url, '://');
        if ($separator === false || $separator === 0) {
            throw self::invalid('The Bitbucket base URL must be an absolute https URL, such as https://api.bitbucket.org/2.0.');
        }
        if (strtolower(substr($url, 0, $separator)) !== 'https') {
            throw self::invalid('The Bitbucket base URL must use https. Over plain http the access token is readable by anything on the network path.');
        }
        if (strpbrk($url, '?#') !== false) {
            throw self::invalid('The Bitbucket base URL must not contain a query string or fragment.');
        }

        [$authority, $path] = explode('/', substr($url, $separator + 3), 2) + [1 => ''];
        if (str_contains($authority, '@')) {
            throw self::invalid('The Bitbucket base URL must not contain credentials. Pass the token as the token argument.');
        }

        $authority = strtolower($authority);
        if (preg_match('/^(\[[^\]]*\]|[^:]*)(?::([0-9]{1,5}))?\z/', $authority, $match) !== 1
            || (isset($match[2]) && ((int) $match[2] < 1 || (int) $match[2] > 65535))) {
            throw self::invalid('The Bitbucket base URL does not have a valid host name and port.');
        }
        $isHostname = preg_match('/^[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?)*\z/', $match[1]) === 1;
        $isIpv6 = str_starts_with($match[1], '[') && filter_var(substr($match[1], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (! $isHostname && ! $isIpv6) {
            throw self::invalid('The Bitbucket base URL does not have a valid host name and port.');
        }

        // Plain segments only: no percent-encoding, no empty or dot segments.
        $path = rtrim($path, '/');
        foreach ($path === '' ? [] : explode('/', $path) as $segment) {
            if (preg_match('/^[A-Za-z0-9._~-]+\z/', $segment) !== 1 || trim($segment, '.') === '') {
                throw self::invalid('The Bitbucket base URL path may only be made of plain segments, such as /2.0.');
            }
        }

        return 'https://'.$authority.($path === '' ? '' : '/'.$path);
    }

    public function kind(): string { return 'bitbucket'; }

    public function identify(array $remote): ?array
    {
        if (! preg_match('#^(?:https?://|ssh://git@|git@)([^/:]+)[:/]([^/]+)/([^/]+?)(?:\.git)?$#', $remote['fetchUrl'], $match) || $match[1] !== 'bitbucket.org') {
            return null;
        }
        return ['provider' => 'bitbucket', 'owner' => $match[2], 'name' => $match[3]];
    }

    public function repository(array $ref): array
    {
        $data = $this->request('GET', '/repositories/'.$this->key($ref));
        return ['provider' => 'bitbucket', 'owner' => $ref['owner'], 'name' => $ref['name'], 'id' => $data['uuid'], 'webUrl' => $data['links']['html']['href'], 'defaultBranch' => $data['mainbranch']['name'] ?? 'main', 'private' => $data['is_private'], 'description' => $data['description'] ?: null];
    }

    public function listReviews(array $ref, array $query = []): array
    {
        $states = match ($query['state'] ?? '') { '' => self::ALL_STATES, 'merged' => ['MERGED'], 'closed' => ['DECLINED'], default => ['OPEN'] };
        // A string, not an array: Bitbucket wants `state` repeated, and PHP's
        // query builder would name them `state[0]`, `state[1]`.
        $parameters = 'state='.implode('&state=', $states).'&'.http_build_query(['page' => $query['cursor'] ?? 1, 'pagelen' => self::pageLength($query['limit'] ?? null)], '', '&', PHP_QUERY_RFC3986);
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/pullrequests', ['query' => $parameters]);
        return ['items' => array_map($this->mapReview(...), $data['values']), 'nextCursor' => self::nextPage($data['next'] ?? null), 'total' => $data['size'] ?? null];
    }

    /**
     * The `pagelen` for a pull request list, held to what Bitbucket accepts.
     * A whole number written as a string counts as a number, because a limit often
     * comes from a query string; anything else that is not a number is the
     * default.
     */
    private static function pageLength(mixed $limit): int
    {
        if (is_string($limit) && preg_match('/^-?[0-9]+\z/', $limit) === 1) {
            $limit = (int) $limit;
        }
        if ((! is_int($limit) && ! is_float($limit)) || is_nan((float) $limit)) {
            return self::DEFAULT_PAGE_LENGTH;
        }

        return (int) max(self::MIN_PAGE_LENGTH, min(self::MAX_PAGE_LENGTH, $limit));
    }

    /** The page number in Bitbucket's `next` URL, which is the cursor; null on the last page. */
    private static function nextPage(mixed $next): ?string
    {
        if (! is_string($next) || $next === '') {
            return null;
        }
        parse_str((string) parse_url($next, PHP_URL_QUERY), $query);

        return is_string($query['page'] ?? null) && $query['page'] !== '' ? $query['page'] : null;
    }

    public function getReview(array $ref, int $number): array
    {
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/pullrequests/'.$number);
        return $this->mapReview($data) + ['body' => $data['description'] ?: null, 'createdAt' => $data['created_on'], 'updatedAt' => $data['updated_on']];
    }

    public function createReview(array $ref, array $input): array
    {
        $data = $this->request('POST', '/repositories/'.$this->key($ref).'/pullrequests', ['json' => ['title' => $input['title'], 'description' => $input['body'] ?? null, 'source' => ['branch' => ['name' => $input['sourceBranch']]], 'destination' => ['branch' => ['name' => $input['targetBranch']]]] + (($input['draft'] ?? null) === true ? ['draft' => true] : [])]);
        return $this->mapReview($data);
    }

    public function compare(array $ref, string $base, string $head): array
    {
        self::revision($base, 'base');
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/commits/'.self::revision($head, 'head'), ['query' => ['exclude' => $base]]);
        return ['aheadBy' => count($data['values']), 'behindBy' => 0, 'commits' => array_map(static fn (array $commit): array => ['id' => $commit['hash'], 'shortId' => substr($commit['hash'], 0, 7), 'parents' => array_column($commit['parents'], 'hash'), 'authorName' => $commit['author']['raw'] ?? 'unknown', 'authorEmail' => '', 'authoredAt' => $commit['date'], 'subject' => strtok($commit['message'], "\n")], $data['values'])];
    }

    public function checks(array $ref, string $revision): array
    {
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/commit/'.self::revision($revision, 'revision').'/statuses');
        return array_map(static fn (array $status): array => ['id' => $status['key'], 'name' => $status['name'] ?: $status['key'], 'state' => match ($status['state']) { 'SUCCESSFUL' => 'passed', 'INPROGRESS' => 'running', 'STOPPED' => 'cancelled', default => 'failed' }, 'webUrl' => $status['url'] ?? null, 'startedAt' => $status['created_on'] ?? null, 'completedAt' => $status['updated_on'] ?? null], $data['values']);
    }

    /**
     * The owner and name as two encoded path segments. rawurlencode('..') is
     * `..`, so an owner of `..` would move the request to another endpoint
     * carrying the same token: anything that is not one plain segment is
     * refused. A workspace UUID (`{…}`) is fine. The value is not echoed.
     */
    private function key(array $ref): string
    {
        foreach (['owner' => 'owner (workspace)', 'name' => 'repository name'] as $key => $label) {
            $value = $ref[$key] ?? null;
            if (! is_string($value) || $value === '' || $value === '.' || $value === '..' || preg_match('#[/\\\\\x00-\x20\x7F]#', $value) === 1) {
                throw new GitException(GitErrorCode::InvalidArgument, "Refusing this Bitbucket {$label}: it must be one non-empty path segment, not \".\" or \"..\", with no slash, backslash, whitespace or control character. Nothing was sent.");
            }
        }

        return rawurlencode($ref['owner']).'/'.rawurlencode($ref['name']);
    }

    /**
     * A revision or ref, encoded as one path segment. Refused when empty, when
     * it holds whitespace or a control character, or when it has a `.` or `..`
     * component: git allows none of those in a ref name, and the last would
     * change the API path. A ref with a slash (`feature/x`) is fine.
     */
    private static function revision(string $value, string $label): string
    {
        $parts = explode('/', $value);
        if ($value === '' || in_array('.', $parts, true) || in_array('..', $parts, true) || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            throw new GitException(GitErrorCode::InvalidArgument, "Refusing this {$label}: a ref must be non-empty, with no whitespace, control character or \".\" or \"..\" component. Nothing was sent.");
        }

        return rawurlencode($value);
    }
    private function mapReview(array $item): array
    {
        return ['id' => (string) $item['id'], 'number' => $item['id'], 'title' => $item['title'], 'state' => match ($item['state']) { 'MERGED' => 'merged', 'OPEN' => ($item['draft'] ?? null) === true ? 'draft' : 'open', default => 'closed' }, 'webUrl' => $item['links']['html']['href'], 'sourceBranch' => $item['source']['branch']['name'], 'targetBranch' => $item['destination']['branch']['name'], 'author' => $item['author']['display_name'] ?? 'unknown'];
    }
    /**
     * One request. A GET that answers 5xx is retried, at most GET_RETRIES
     * times; a POST is never replayed, because Bitbucket may already hold what
     * it created. Every failure is a GitException carrying the fancy-git code.
     */
    private function request(string $method, string $path, #[\SensitiveParameter] array $options = []): array
    {
        $token = is_callable($this->token) ? ($this->token)() : $this->token;
        // Null or '' is anonymous, as before. Anything else must be visible
        // ASCII: a stray newline would otherwise reach the PSR-7 header check,
        // whose exception message quotes the whole header, token included.
        // `\z`, not `$`: PCRE's `$` also matches before a trailing newline.
        if ($token !== null && $token !== '' && (! is_string($token) || preg_match('/^[\x21-\x7E]+\z/', $token) !== 1)) {
            throw new GitException(GitErrorCode::InvalidArgument, 'The Bitbucket token is not a string, or contains whitespace or control characters, which no Bitbucket token does. Nothing was sent.');
        }
        $secret = is_string($token) && strlen($token) >= 8 ? $token : null;
        $options['headers'] = ['Accept' => 'application/json', ...($token ? ['Authorization' => 'Bearer '.$token] : []), ...($options['headers'] ?? [])];
        $options['http_errors'] = false;
        $what = $method.' '.$path;

        for ($attempt = 0; ; $attempt++) {
            try {
                $options['allow_redirects'] = $this->redirectOptions();
                $response = $this->client->request($method, $this->baseUrl.$path, $options);
                if ($response->getStatusCode() >= 300 && $response->getStatusCode() < 400 && $response->hasHeader('Location')) {
                    self::assertSameOrigin(new Uri($this->baseUrl.$path), UriResolver::resolve(new Uri($this->baseUrl.$path), new Uri($response->getHeaderLine('Location'))));
                }
            } catch (TooManyRedirectsException) {
                throw new GitException(GitErrorCode::Unknown, 'The Bitbucket API answered with too many redirects. They were not followed beyond five hops. Check the base URL.');
            } catch (GuzzleException $e) {
                // Keep the useful connection reason, without the credential or
                // the client's exception chain and request object.
                $reason = self::scrub($e->getMessage(), $secret);
                unset($e);

                throw new GitException(GitErrorCode::Unknown, "Bitbucket request {$what} could not be completed: {$reason}");
            }
            $status = $response->getStatusCode();
            if ($method !== 'GET' || $status < 500 || $status > 599 || $attempt >= self::GET_RETRIES) {
                break;
            }
            usleep(self::RETRY_DELAY_MS * 1000 * ($attempt + 1));
        }

        if ($status >= 400) {
            throw new GitException(self::errorCode($status), "Bitbucket answered {$what} with {$status}: ".self::errorMessage($response, $secret), $status);
        }

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function redirectOptions(): array|false
    {
        $configured = $this->client->getConfig('allow_redirects');
        if ($configured === false) {
            return false;
        }
        $settings = is_array($configured) ? $configured : [];
        $callback = $settings['on_redirect'] ?? null;
        $settings['max'] = min(5, (int) ($settings['max'] ?? 5));
        $settings['on_redirect'] = static function (#[\SensitiveParameter] RequestInterface $request, #[\SensitiveParameter] ResponseInterface $response, #[\SensitiveParameter] UriInterface $target) use ($callback): void {
            self::assertSameOrigin($request->getUri(), $target);
            if ($callback !== null) {
                $callback($request, $response, $target);
            }
        };

        return $settings;
    }

    private static function assertSameOrigin(#[\SensitiveParameter] UriInterface $from, #[\SensitiveParameter] UriInterface $to): void
    {
        if (UriComparator::isCrossOrigin($from, $to)) {
            throw new GitException(GitErrorCode::Unknown, 'The Bitbucket API answered with a redirect to another address. It was not followed. Check the base URL.');
        }
    }

    private static function invalid(string $message): GitException
    {
        return new GitException(GitErrorCode::InvalidArgument, $message);
    }

    /** Remove this exact token from text, whatever its shape. A server can echo it back. */
    private static function scrub(string $text, #[\SensitiveParameter] ?string $secret): string
    {
        return $secret === null ? $text : str_replace($secret, '[REDACTED]', $text);
    }

    /** The fancy-git contract code for a Bitbucket HTTP status, the same table every adapter uses. */
    private static function errorCode(int $status): GitErrorCode
    {
        return match ($status) {
            401, 403 => GitErrorCode::Auth,
            404 => GitErrorCode::NotFound,
            405 => GitErrorCode::Unsupported,
            409 => GitErrorCode::Conflict,
            400, 422 => GitErrorCode::InvalidArgument,
            429 => GitErrorCode::RateLimited,
            default => GitErrorCode::Unknown,
        };
    }

    /**
     * Bitbucket's error body (`{"type":"error","error":{"message":...}}`),
     * bounded and single-line, with the token scrubbed BEFORE it is cut, so a
     * token straddling the cut cannot survive as a prefix.
     */
    private static function errorMessage(ResponseInterface $response, #[\SensitiveParameter] ?string $secret): string
    {
        $message = $response->getReasonPhrase() ?: 'no reason given';
        $content = json_decode((string) $response->getBody(), true);
        if (is_array($content) && is_string($content['error']['message'] ?? null)) {
            $message = $content['error']['message'];
        } elseif (is_array($content) && is_string($content['message'] ?? null)) {
            $message = $content['message'];
        }
        $line = (string) preg_replace('/[\x00-\x1F\x7F]+/', ' ', self::scrub($message, $secret));

        return strlen($line) > 500 ? substr($line, 0, 500).'...' : $line;
    }
}
