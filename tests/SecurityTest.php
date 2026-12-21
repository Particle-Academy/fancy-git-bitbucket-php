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

function bbsEveryText(Throwable $e): string
{
    $text = '';
    for ($t = $e; $t !== null; $t = $t->getPrevious()) {
        $text .= $t->getMessage()."\n".$t->getTraceAsString()."\n";
    }

    return $text;
}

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
