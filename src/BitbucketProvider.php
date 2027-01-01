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
    private readonly string $baseUrl;

    /** @param string|callable():string|null $token */
    public function __construct(private readonly ClientInterface $client, #[\SensitiveParameter] private readonly mixed $token = null, #[\SensitiveParameter] string $baseUrl = 'https://api.bitbucket.org/2.0')
    {
        $this->baseUrl = self::normalizeBaseUrl($baseUrl);
    }

    private static function normalizeBaseUrl(#[\SensitiveParameter] string $url): string
    {
        if ($url === '' || preg_match('/[\x00-\x20\x7F\\\\]/', $url) === 1) {
            throw new \InvalidArgumentException('The Bitbucket base URL is empty or contains whitespace, controls or a backslash.');
        }
        $separator = strpos($url, '://');
        if ($separator === false || strtolower(substr($url, 0, $separator)) !== 'https') {
            throw new \InvalidArgumentException('The Bitbucket base URL must use HTTPS. Nothing was sent.');
        }
        if (strpbrk($url, '?#') !== false) {
            throw new \InvalidArgumentException('The Bitbucket base URL must not contain a query or fragment.');
        }
        [$authority, $path] = explode('/', substr($url, $separator + 3), 2) + [1 => ''];
        if (str_contains($authority, '@')) {
            throw new \InvalidArgumentException('The Bitbucket base URL must not contain credentials.');
        }
        $authority = strtolower($authority);
        if (preg_match('/^(\[[^\]]*\]|[^:]*)(?::([0-9]{1,5}))?\z/', $authority, $match) !== 1
            || (isset($match[2]) && ((int) $match[2] < 1 || (int) $match[2] > 65535))) {
            throw new \InvalidArgumentException('The Bitbucket base URL must have a valid host and port.');
        }
        $hostname = preg_match('/^[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?(?:\.[a-z0-9_](?:[a-z0-9_-]*[a-z0-9_])?)*\z/', $match[1]) === 1;
        $ipv6 = str_starts_with($match[1], '[') && filter_var(substr($match[1], 1, -1), FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false;
        if (! $hostname && ! $ipv6) {
            throw new \InvalidArgumentException('The Bitbucket base URL must have a valid host and port.');
        }
        $path = rtrim($path, '/');
        foreach ($path === '' ? [] : explode('/', $path) as $segment) {
            if (preg_match('/^[A-Za-z0-9._~-]+\z/', $segment) !== 1 || trim($segment, '.') === '') {
                throw new \InvalidArgumentException('The Bitbucket base URL path must contain only plain segments.');
            }
        }

        return 'https://'.$authority.($path === '' ? '' : '/'.$path);
    }

    public function kind(): string
    {
        return 'bitbucket';
    }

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
        $state = match ($query['state'] ?? null) {
            'merged' => 'MERGED', 'closed' => 'DECLINED', default => 'OPEN'
        };
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/pullrequests', ['query' => ['state' => $state, 'page' => $query['cursor'] ?? 1, 'pagelen' => $query['limit'] ?? 30]]);

        return ['items' => array_map($this->mapReview(...), $data['values']), 'nextCursor' => isset($data['next']) ? (string) (parse_url($data['next'], PHP_URL_QUERY) ?? '') : null, 'total' => $data['size'] ?? null];
    }

    public function getReview(array $ref, int $number): array
    {
        if ($number < 0) {
            throw new \InvalidArgumentException('Refusing a negative review number. Nothing was sent.');
        }
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/pullrequests/'.$number);

        return $this->mapReview($data) + ['body' => $data['description'] ?: null, 'createdAt' => $data['created_on'], 'updatedAt' => $data['updated_on']];
    }

    public function createReview(array $ref, array $input): array
    {
        $data = $this->request('POST', '/repositories/'.$this->key($ref).'/pullrequests', ['json' => ['title' => $input['title'], 'description' => $input['body'] ?? null, 'source' => ['branch' => ['name' => $input['sourceBranch']]], 'destination' => ['branch' => ['name' => $input['targetBranch']]]]]);

        return $this->mapReview($data);
    }

    public function compare(array $ref, string $base, string $head): array
    {
        self::revision($base);
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/commits/'.self::revision($head), ['query' => ['exclude' => $base]]);

        return ['aheadBy' => count($data['values']), 'behindBy' => 0, 'commits' => array_map(static fn (array $commit): array => ['id' => $commit['hash'], 'shortId' => substr($commit['hash'], 0, 7), 'parents' => array_column($commit['parents'], 'hash'), 'authorName' => $commit['author']['raw'] ?? 'unknown', 'authorEmail' => '', 'authoredAt' => $commit['date'], 'subject' => strtok($commit['message'], "\n")], $data['values'])];
    }

    public function checks(array $ref, string $revision): array
    {
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/commit/'.self::revision($revision).'/statuses');

        return array_map(static fn (array $status): array => ['id' => $status['key'], 'name' => $status['name'] ?: $status['key'], 'state' => match ($status['state']) {
            'SUCCESSFUL' => 'passed', 'INPROGRESS' => 'running', 'STOPPED' => 'cancelled', default => 'failed'
        }, 'webUrl' => $status['url'] ?? null, 'startedAt' => $status['created_on'] ?? null, 'completedAt' => $status['updated_on'] ?? null], $data['values']);
    }

    private function key(array $ref): string
    {
        foreach ([$ref['owner'], $ref['name']] as $value) {
            if (! is_string($value) || $value === '' || $value === '.' || $value === '..' || preg_match('~[/\\\\\x00-\x20\x7F]~', $value) === 1) {
                throw new \InvalidArgumentException('Refusing an owner or name that is not one non-empty path segment. Nothing was sent.');
            }
        }

        return rawurlencode($ref['owner']).'/'.rawurlencode($ref['name']);
    }

    private static function revision(string $value): string
    {
        $parts = explode('/', $value);
        if ($value === '' || in_array('.', $parts, true) || in_array('..', $parts, true) || preg_match('/[\x00-\x20\x7F]/', $value) === 1) {
            throw new \InvalidArgumentException('Refusing a revision with empty text, whitespace, controls or dot components. Nothing was sent.');
        }

        return rawurlencode($value);
    }

    private function mapReview(array $item): array
    {
        return ['id' => (string) $item['id'], 'number' => $item['id'], 'title' => $item['title'], 'state' => match ($item['state']) {
            'MERGED' => 'merged', 'OPEN' => 'open', default => 'closed'
        }, 'webUrl' => $item['links']['html']['href'], 'sourceBranch' => $item['source']['branch']['name'], 'targetBranch' => $item['destination']['branch']['name'], 'author' => $item['author']['display_name'] ?? 'unknown'];
    }

    private function request(string $method, string $path, #[\SensitiveParameter] array $options = []): array
    {
        $token = is_callable($this->token) ? ($this->token)() : $this->token;
        if ($token !== null && $token !== '' && (! is_string($token) || preg_match('/^[\x21-\x7E]+\z/', $token) !== 1)) {
            throw new \InvalidArgumentException('The Bitbucket token must contain only visible ASCII without whitespace. Nothing was sent.');
        }
        $secret = is_string($token) && strlen($token) >= 8 ? $token : null;
        $what = $method.' '.$path;
        $options['headers'] = ['Accept' => 'application/json', ...($token ? ['Authorization' => 'Bearer '.$token] : []), ...($options['headers'] ?? [])];
        $options['http_errors'] = false;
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
        if ($response->getStatusCode() >= 400) {
            throw new GitException(GitErrorCode::Unknown, 'Bitbucket API request failed ('.$response->getStatusCode().').', $response->getStatusCode());
        }

        return json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
    }

    private static function scrub(string $text, #[\SensitiveParameter] ?string $secret): string
    {
        return $secret === null ? $text : str_replace($secret, '[REDACTED]', $text);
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
}
