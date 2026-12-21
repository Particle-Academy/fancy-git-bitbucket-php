<?php

declare(strict_types=1);

use FancyGit\Bitbucket\BitbucketProvider;
use FancyGit\Error\GitErrorCode;
use FancyGit\Error\GitException;
use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;

/*
| What a hostile server, remote or caller gets out of the adapter. The cases
| are the ones the Python twin (fancy-git-bitbucket-py, tests/test_hostile.py)
| already holds; each was found missing here while porting.
*/

const BBS_REF = ['provider' => 'bitbucket', 'owner' => 'team', 'name' => 'app'];

/** A token of no recognisable shape, so fancy-git's generic redaction cannot stand in for the adapter's own scrub. */
const BBS_TOKEN = 'Zq7Lm2Vx9Pw4-opaque';

/** @return array{0: BitbucketProvider, 1: ArrayObject} */
function bbsProvider(array $queue, mixed $token = BBS_TOKEN): array
{
    $history = new ArrayObject;
    $stack = HandlerStack::create(new MockHandler($queue));
    $stack->push(Middleware::history($history));

    return [new BitbucketProvider(new Client(['handler' => $stack]), $token), $history];
}

function bbsJson(array $body, int $status = 200): Response
{
    return new Response($status, ['Content-Type' => 'application/json'], json_encode($body, JSON_THROW_ON_ERROR));
}

function bbsCaught(callable $call): GitException
{
    try {
        $call();
    } catch (GitException $e) {
        return $e;
    }
    throw new RuntimeException('Expected a GitException, and none was thrown.');
}

/** Every message in the chain. Not the trace: its frames include the test's own dataset arguments. */
function bbsEveryText(Throwable $e): string
{
    $text = '';
    for ($t = $e; $t !== null; $t = $t->getPrevious()) {
        $text .= $t->getMessage()."\n";
    }

    return $text;
}

// ---- the token never appears in a message

test('a malformed token is refused before anything is sent, without echoing it', function (mixed $token) {
    [$provider, $history] = bbsProvider([bbsJson(BBS_REF)], $token);

    $e = bbsCaught(fn () => $provider->repository(BBS_REF));

    expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and(count($history))->toBe(0)
        ->and(bbsEveryText($e))->not->toContain('Zq7Lm2Vx9');
})->with([
    'trailing newline' => [BBS_TOKEN."\n"],
    'header injection' => [BBS_TOKEN."\r\nX-Evil: 1"],
    'inner space' => ['Zq7Lm2Vx9 Pw4-opaque'],
    'a NUL' => ["Zq7Lm2Vx9\0Pw4-opaque"],
    'from a callable' => [fn () => BBS_TOKEN."\n"],
]);

test('a token is still sent as a bearer token, and null stays anonymous', function () {
    [$provider, $history] = bbsProvider([bbsJson(['values' => []]), bbsJson(['values' => []])]);
    $provider->checks(BBS_REF, 'main');
    [$anonymous, $anonymousHistory] = bbsProvider([bbsJson(['values' => []])], null);
    $anonymous->checks(BBS_REF, 'main');

    expect($history[0]['request']->getHeaderLine('Authorization'))->toBe('Bearer '.BBS_TOKEN)
        ->and($anonymousHistory[0]['request']->hasHeader('Authorization'))->toBeFalse();
});

test('an error body that echoes the token is scrubbed', function (array $body, int $status) {
    [$provider] = bbsProvider([bbsJson($body, $status)]);

    $e = bbsCaught(fn () => $provider->repository(BBS_REF));

    expect($e->getMessage())->not->toContain(BBS_TOKEN)
        ->and($e->getMessage())->toContain('[REDACTED]');
})->with([
    'error.message' => [['type' => 'error', 'error' => ['message' => 'bad credentials '.BBS_TOKEN]], 401],
    'message' => [['message' => 'twice '.BBS_TOKEN.BBS_TOKEN], 400],
]);

test('no prefix of the token survives the 500-character cut', function () {
    [$provider] = bbsProvider([bbsJson(['message' => str_repeat('x', 495).BBS_TOKEN], 401)]);

    expect(bbsCaught(fn () => $provider->repository(BBS_REF))->getMessage())->not->toContain('Zq7Lm');
});

test('a network failure that names the token is scrubbed', function () {
    [$provider] = bbsProvider([new ConnectException('proxy refused '.BBS_TOKEN, new Request('GET', 'https://api.bitbucket.org/2.0/x'))]);

    $e = bbsCaught(fn () => $provider->repository(BBS_REF));

    expect($e->getPrevious())->toBeNull()
        ->and(bbsEveryText($e))->not->toContain(BBS_TOKEN);
});

// ---- owner, name and refs cannot move the request

test('an owner or name that is not one plain segment is refused before anything is sent', function (string $field, string $value) {
    [$provider, $history] = bbsProvider([bbsJson([])]);

    $e = bbsCaught(fn () => $provider->repository([...BBS_REF, $field => $value]));

    expect($e->errorCode)->toBe(GitErrorCode::InvalidArgument)
        ->and(count($history))->toBe(0);
})->with([
    'owner .' => ['owner', '.'],
    'owner ..' => ['owner', '..'],
    'name .' => ['name', '.'],
    'name ..' => ['name', '..'],
    'empty owner' => ['owner', ''],
    'owner with a slash' => ['owner', 'team/../x'],
    'name with a newline' => ['name', "app\n"],
]);

test('a dot-segment owner is refused by every operation', function () {
    [$provider, $history] = bbsProvider(array_fill(0, 10, bbsJson(['values' => []])));
    $ref = [...BBS_REF, 'owner' => '..'];

    foreach ([
        fn () => $provider->listReviews($ref),
        fn () => $provider->getReview($ref, 1),
        fn () => $provider->createReview($ref, ['title' => 'T', 'sourceBranch' => 'f', 'targetBranch' => 'main']),
        fn () => $provider->compare($ref, 'main', 'f'),
        fn () => $provider->checks($ref, 'main'),
    ] as $call) {
        expect(bbsCaught($call)->errorCode)->toBe(GitErrorCode::InvalidArgument);
    }
    expect(count($history))->toBe(0);
});

test('a dot-segment revision or ref is refused', function (string $value) {
    [$provider, $history] = bbsProvider(array_fill(0, 6, bbsJson(['values' => []])));

    foreach ([
        fn () => $provider->checks(BBS_REF, $value),
        fn () => $provider->compare(BBS_REF, $value, 'main'),
        fn () => $provider->compare(BBS_REF, 'main', $value),
    ] as $call) {
        expect(bbsCaught($call)->errorCode)->toBe(GitErrorCode::InvalidArgument);
    }
    expect(count($history))->toBe(0);
})->with(['.', '..', '', '../../user', "main\r\n"]);

test('a workspace UUID and a ref with a slash are still sent, encoded', function () {
    [$provider, $history] = bbsProvider([bbsJson(['values' => []])]);

    $provider->checks([...BBS_REF, 'owner' => '{a1b2}'], 'feature/x');

    expect((string) $history[0]['request']->getUri())->toBe('https://api.bitbucket.org/2.0/repositories/%7Ba1b2%7D/app/commit/feature%2Fx/statuses');
});
