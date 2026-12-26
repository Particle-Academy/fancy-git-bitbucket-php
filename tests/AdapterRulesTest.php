<?php

declare(strict_types=1);

use FancyGit\Bitbucket\BitbucketProvider;
use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;

/*
| The rules every fancy-git adapter shares, in PHP, Node and Python: the token
| only ever goes out over https, no state means every state, and a page size is
| always one the host takes.
*/

const RULE_REF = ['provider' => 'bitbucket', 'owner' => 'team', 'name' => 'app'];

/** @return array{0: BitbucketProvider, 1: ArrayObject} */
function ruleProvider(string $baseUrl = 'https://api.bitbucket.org/2.0'): array
{
    $history = new ArrayObject;
    $body = json_encode(['uuid' => '{42}', 'links' => ['html' => ['href' => 'x']], 'is_private' => true, 'description' => '', 'values' => []], JSON_THROW_ON_ERROR);
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], $body)]));
    $stack->push(Middleware::history($history));

    return [new BitbucketProvider(new Client(['handler' => $stack]), 'fake-token-0001', $baseUrl), $history];
}

/** The raw query string `listReviews($query)` sends. */
function ruleQuery(array $query): string
{
    [$provider, $history] = ruleProvider();
    $provider->listReviews(RULE_REF, $query);

    return $history[0]['request']->getUri()->getQuery();
}

test('a base url the token must not go to is refused before anything is sent', function (string $url, string $why) {
    $history = [];
    try {
        [$provider, $history] = ruleProvider($url);
        $provider->repository(RULE_REF);
        $e = null;
    } catch (GitException $e) {
    }

    expect($e)->toBeInstanceOf(GitException::class)
        ->and($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and($e->getMessage())->toContain($why)
        ->and($e->getMessage())->not->toContain('hunter')
        ->and($e->getMessage())->not->toContain('bb.example')
        ->and(count($history))->toBe(0);
})->with([
    'plain http' => ['http://bb.example.test/2.0', 'must use https'],
    'upper-case HTTP' => ['HTTP://bb.example.test/2.0', 'must use https'],
    'another scheme' => ['ftp://bb.example.test/2.0', 'must use https'],
    'http with credentials' => ['http://hunter:hunter2@bb.example.test', 'must use https'],
    'credentials' => ['https://hunter:hunter2@bb.example.test/2.0', 'must not contain credentials'],
    'a user' => ['https://hunter2@bb.example.test/2.0', 'must not contain credentials'],
    'empty' => ['', 'is empty'],
    'relative' => ['bb.example.test/2.0', 'absolute https URL'],
    'scheme-relative' => ['//bb.example.test/2.0', 'absolute https URL'],
    'no host' => ['https:///2.0', 'valid host name'],
    'a space' => ['https://bb.example.test /2.0', 'whitespace'],
    'a leading space' => [' https://bb.example.test/2.0', 'whitespace'],
    'a trailing newline' => ["https://bb.example.test/2.0\n", 'whitespace'],
    'a control character' => ["https://bb.example.test/\x00", 'control characters'],
    'a backslash' => ['https://bb.example.test\\@evil.example', 'backslash'],
    'a query' => ['https://bb.example.test?x=1', 'query string'],
    'a fragment' => ['https://bb.example.test#x', 'fragment'],
    'a dot segment' => ['https://bb.example.test/../x', 'plain segments'],
    'a bad port' => ['https://bb.example.test:99999', 'port'],
]);

test('a base url is reduced to one canonical form', function () {
    expect(BitbucketProvider::normalizeBaseUrl('HTTPS://API.Bitbucket.org/2.0//'))->toBe('https://api.bitbucket.org/2.0')
        ->and(BitbucketProvider::normalizeBaseUrl('https://bb.example.test:8443'))->toBe('https://bb.example.test:8443');
});

test('no state lists reviews in every state', function (array $query) {
    // Bitbucket wants the parameter repeated, with no brackets.
    expect(ruleQuery($query))->toBe('state=OPEN&state=MERGED&state=DECLINED&state=SUPERSEDED&page=1&pagelen=30');
})->with(['left out' => [[]], 'null' => [['state' => null]]]);

test('a state that is given lists only that one', function (string $state, string $sent) {
    expect(ruleQuery(['state' => $state]))->toBe("state={$sent}&page=1&pagelen=30");
})->with([['open', 'OPEN'], ['draft', 'OPEN'], ['merged', 'MERGED'], ['closed', 'DECLINED']]);

test('a limit is held to what Bitbucket accepts', function (mixed $limit, int $pagelen) {
    expect(ruleQuery(['state' => 'open', 'limit' => $limit]))->toBe("state=OPEN&page=1&pagelen={$pagelen}");
})->with([
    'above the most' => [51, 50],
    'far above' => [5000, 50],
    'below the least' => [1, 10],
    'zero' => [0, 10],
    'negative' => [-5, 10],
    'infinite' => [INF, 50],
    'not a number' => [NAN, 30],
    'text' => ['abc', 30],
    'text after a number' => ['30&state=MERGED', 30],
    'a boolean' => [true, 30],
    'an array' => [[5], 30],
]);

test('a limit within the range is sent as it is', function (mixed $limit, int $pagelen) {
    expect(ruleQuery(['state' => 'open', 'limit' => $limit]))->toBe("state=OPEN&page=1&pagelen={$pagelen}");
})->with([[null, 30], [10, 10], [50, 50], ['20', 20], [20.9, 20]]);

test('a cursor cannot add a parameter', function () {
    expect(ruleQuery(['state' => 'open', 'cursor' => '2&state=MERGED']))->toBe('state=OPEN&page=2%26state%3DMERGED&pagelen=30');
});

const RULE_PR = ['id' => 1, 'title' => 'T', 'state' => 'OPEN', 'links' => ['html' => ['href' => 'x']], 'source' => ['branch' => ['name' => 'f']], 'destination' => ['branch' => ['name' => 'main']], 'description' => '', 'created_on' => 'x', 'updated_on' => 'x'];

/** @return array{0: BitbucketProvider, 1: ArrayObject} */
function ruleAnswering(array $body): array
{
    $history = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler([new Response(200, [], json_encode($body, JSON_THROW_ON_ERROR))]));
    $stack->push(Middleware::history($history));

    return [new BitbucketProvider(new Client(['handler' => $stack])), $history];
}

test('a draft is opened as a draft', function () {
    [$provider, $history] = ruleAnswering(['draft' => true] + RULE_PR);
    $review = $provider->createReview(RULE_REF, ['title' => 'T', 'sourceBranch' => 'f', 'targetBranch' => 'main', 'draft' => true]);

    expect($review['state'])->toBe('draft')
        ->and(json_decode((string) $history[0]['request']->getBody(), true)['draft'])->toBeTrue();
});

test('any other draft value sends no draft field', function (array $draft) {
    [$provider, $history] = ruleAnswering(RULE_PR);
    $review = $provider->createReview(RULE_REF, ['title' => 'T', 'sourceBranch' => 'f', 'targetBranch' => 'main'] + $draft);

    expect($review['state'])->toBe('open')
        ->and(json_decode((string) $history[0]['request']->getBody(), true))->not->toHaveKey('draft');
})->with(['absent' => [[]], 'false' => [['draft' => false]], 'null' => [['draft' => null]], 'text' => [['draft' => 'false']]]);

test('only an open pull request reads as a draft', function (string $state, mixed $draft, string $expected) {
    $pull = ['state' => $state, 'draft' => $draft] + RULE_PR;

    expect(ruleAnswering($pull)[0]->getReview(RULE_REF, 1)['state'])->toBe($expected)
        ->and(ruleAnswering(['values' => [$pull]])[0]->listReviews(RULE_REF)['items'][0]['state'])->toBe($expected);
})->with([
    ['OPEN', true, 'draft'], ['OPEN', false, 'open'], ['OPEN', null, 'open'], ['OPEN', 'true', 'open'],
    ['MERGED', true, 'merged'], ['DECLINED', true, 'closed'], ['SUPERSEDED', true, 'closed'],
]);
