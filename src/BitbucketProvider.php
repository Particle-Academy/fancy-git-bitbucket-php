<?php

declare(strict_types=1);

namespace FancyGit\Bitbucket;

use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use FancyGit\Provider\GitProvider;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Psr\Http\Message\ResponseInterface;

final class BitbucketProvider implements GitProvider
{
    /** How many times a GET that answered 5xx is sent again. Never a POST. */
    public const GET_RETRIES = 2;

    /** The wait before retry n is n times this. */
    public const RETRY_DELAY_MS = 100;

    /** @param string|callable():string|null $token */
    public function __construct(private readonly ClientInterface $client, private readonly mixed $token = null, private readonly string $baseUrl = 'https://api.bitbucket.org/2.0') {}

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
        $state = match ($query['state'] ?? null) { 'merged' => 'MERGED', 'closed' => 'DECLINED', default => 'OPEN' };
        $data = $this->request('GET', '/repositories/'.$this->key($ref).'/pullrequests', ['query' => ['state' => $state, 'page' => $query['cursor'] ?? 1, 'pagelen' => $query['limit'] ?? 30]]);
        return ['items' => array_map($this->mapReview(...), $data['values']), 'nextCursor' => self::nextPage($data['next'] ?? null), 'total' => $data['size'] ?? null];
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
        $data = $this->request('POST', '/repositories/'.$this->key($ref).'/pullrequests', ['json' => ['title' => $input['title'], 'description' => $input['body'] ?? null, 'source' => ['branch' => ['name' => $input['sourceBranch']]], 'destination' => ['branch' => ['name' => $input['targetBranch']]]]]);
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
        return ['id' => (string) $item['id'], 'number' => $item['id'], 'title' => $item['title'], 'state' => match ($item['state']) { 'MERGED' => 'merged', 'OPEN' => 'open', default => 'closed' }, 'webUrl' => $item['links']['html']['href'], 'sourceBranch' => $item['source']['branch']['name'], 'targetBranch' => $item['destination']['branch']['name'], 'author' => $item['author']['display_name'] ?? 'unknown'];
    }
    /**
     * One request. A GET that answers 5xx is retried, at most GET_RETRIES
     * times; a POST is never replayed, because Bitbucket may already hold what
     * it created. Every failure is a GitException carrying the fancy-git code.
     */
    private function request(string $method, string $path, array $options = []): array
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
                $response = $this->client->request($method, rtrim($this->baseUrl, '/').$path, $options);
            } catch (GuzzleException $e) {
                // Message only, scrubbed: the exception's request carries the
                // credential header, and its message may quote it.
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
