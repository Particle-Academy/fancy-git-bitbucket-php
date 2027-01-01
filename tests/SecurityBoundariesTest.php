<?php

declare(strict_types=1);

namespace FancyGit\Bitbucket\Tests;

use FancyGit\Bitbucket\BitbucketProvider;
use FancyGit\Error\GitException;
use GuzzleHttp\Client;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Throwable;

final class SecurityBoundariesTest extends TestCase
{
    private const TOKEN = 'ExampleOpaqueToken-47';

    private const REF = ['provider' => 'bitbucket', 'owner' => 'team', 'name' => 'app'];

    private const API = 'https://api.bitbucket.org/2.0';

    private static function repositoryResponse(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], json_encode([
            'uuid' => '{42}', 'links' => ['html' => ['href' => 'https://example.com/team/app']],
            'mainbranch' => ['name' => 'main'], 'is_private' => true, 'description' => '', 'values' => [],
            'id' => 1, 'title' => 'Example', 'state' => 'OPEN',
            'source' => ['branch' => ['name' => 'feature/example']],
            'destination' => ['branch' => ['name' => 'main']],
            'created_on' => '2027-01-01T00:00:00Z', 'updated_on' => '2027-01-01T00:00:00Z',
        ], JSON_THROW_ON_ERROR));
    }

    private function caught(callable $call): Throwable
    {
        try {
            $call();
        } catch (Throwable $error) {
            return $error;
        }
        self::fail('Expected the boundary to refuse this operation');
    }

    private function client(array &$history, array $queue = [], array $config = []): Client
    {
        $history = [];
        $stack = HandlerStack::create(new MockHandler($queue ?: [self::repositoryResponse()]));
        $stack->push(Middleware::history($history));

        return new Client(['handler' => $stack, ...$config]);
    }

    public static function invalidBases(): array
    {
        return array_map(static fn (string $value): array => [$value], [
            'http://example.com/2.0', 'HTTP://example.com/2.0', 'ftp://example.com/2.0',
            '//example.com/2.0', 'example.com/2.0', '', 'https://user:password@example.com/2.0',
            'https://example.com/2.0?token=example', 'https://example.com/2.0#part',
            'https://example.com/../other', 'https://example.com/%2e%2e/other',
            'https://example.com\\other', ' https://example.com/2.0', "https://example.com/2.0\n",
        ]);
    }

    #[DataProvider('invalidBases')]
    public function test_invalid_base_is_refused_before_requesting(string $base): void
    {
        $history = [];
        $client = $this->client($history);
        $error = $this->caught(static fn () => (new BitbucketProvider($client, self::TOKEN, $base))->repository(self::REF));
        self::assertSame([], $history);
        self::assertStringNotContainsString($base ?: 'password', $error->getMessage());
    }

    public static function invalidSegments(): array
    {
        return array_map(static fn (string $value): array => [$value], ['', '.', '..', 'a/b', 'a\\b', 'a b', "a\nb"]);
    }

    #[DataProvider('invalidSegments')]
    public function test_owner_and_name_are_checked_before_requesting(string $value): void
    {
        foreach (['owner', 'name'] as $field) {
            $history = [];
            $provider = new BitbucketProvider($this->client($history));
            $this->caught(static fn () => $provider->repository([...self::REF, $field => $value]));
            self::assertSame([], $history);
        }
    }

    public static function invalidRevisions(): array
    {
        return array_map(static fn (string $value): array => [$value], ['', '.', '..', 'feature/../main', 'a b', "a\nb"]);
    }

    #[DataProvider('invalidRevisions')]
    public function test_revision_operands_are_checked_before_requesting(string $value): void
    {
        $history = [];
        $provider = new BitbucketProvider($this->client($history));
        $this->caught(static fn () => $provider->checks(self::REF, $value));
        $this->caught(static fn () => $provider->compare(self::REF, $value, 'main'));
        $this->caught(static fn () => $provider->compare(self::REF, 'main', $value));
        self::assertSame([], $history);
    }

    public function test_negative_review_number_is_refused_before_requesting(): void
    {
        $history = [];
        $provider = new BitbucketProvider($this->client($history));
        $this->caught(static fn () => $provider->getReview(self::REF, -1));
        self::assertSame([], $history);
    }

    public static function malformedTokens(): array
    {
        return [[self::TOKEN."\n"], [self::TOKEN.' value'], ["example-\0-token"], ['é-example-token']];
    }

    #[DataProvider('malformedTokens')]
    public function test_token_validation_precedes_even_an_injected_client(string $token): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('request');
        $error = $this->caught(static fn () => (new BitbucketProvider($client, $token))->repository(self::REF));
        self::assertStringNotContainsString($token, $error->getMessage());
    }

    public function test_request_errors_do_not_keep_the_token_or_credential_request(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $request = new Request('GET', self::API, ['Authorization' => 'Bearer '.self::TOKEN]);
        $client->expects(self::once())->method('request')->willThrowException(new ConnectException('DNS lookup failed '.self::TOKEN, $request));
        $error = $this->caught(static fn () => (new BitbucketProvider($client, self::TOKEN))->repository(self::REF));
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
        self::assertNull($error->getPrevious());
        self::assertFalse(method_exists($error, 'getRequest'));
        self::assertStringContainsString('DNS lookup failed', $error->getMessage());
        self::assertStringContainsString('GET /repositories/team/app', $error->getMessage());
    }

    public function test_an_app_token_supplier_keeps_its_exception_type_and_instance(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $client->expects(self::never())->method('request');
        $failure = new \DomainException('Example application credential lookup failed');
        $supplier = static fn () => throw $failure;
        self::assertSame($failure, $this->caught(static fn () => (new BitbucketProvider($client, $supplier))->repository(self::REF)));
    }

    public function test_an_app_redirect_callback_keeps_its_exception_type_and_instance(): void
    {
        $history = [];
        $failure = new \DomainException('Example application redirect callback failed');
        $client = $this->client($history, [new Response(302, ['Location' => '/2.0/renamed'])], [
            'allow_redirects' => ['on_redirect' => static fn () => throw $failure],
        ]);
        self::assertSame($failure, $this->caught(static fn () => (new BitbucketProvider($client, self::TOKEN))->repository(self::REF)));
        self::assertCount(1, $history);
    }

    public function test_an_app_client_keeps_its_non_guzzle_exception(): void
    {
        $client = $this->createMock(ClientInterface::class);
        $failure = new \DomainException('Example application client failed');
        $client->expects(self::once())->method('request')->willThrowException($failure);
        self::assertSame($failure, $this->caught(static fn () => (new BitbucketProvider($client, self::TOKEN))->repository(self::REF)));
    }

    public function test_ordinary_https_output_and_authorization_are_unchanged(): void
    {
        $history = [];
        $provider = new BitbucketProvider($this->client($history), self::TOKEN);
        self::assertSame([
            'provider' => 'bitbucket', 'owner' => 'team', 'name' => 'app', 'id' => '{42}',
            'webUrl' => 'https://example.com/team/app', 'defaultBranch' => 'main', 'private' => true, 'description' => null,
        ], $provider->repository(self::REF));
        self::assertSame(self::API.'/repositories/team/app', (string) $history[0]['request']->getUri());
        self::assertSame('Bearer '.self::TOKEN, $history[0]['request']->getHeaderLine('Authorization'));
    }

    public function test_guzzle_already_encodes_structured_query_values(): void
    {
        $history = [];
        $provider = new BitbucketProvider($this->client($history));
        $provider->listReviews(self::REF, ['cursor' => '1&state=DECLINED']);
        parse_str($history[0]['request']->getUri()->getQuery(), $query);
        self::assertSame('OPEN', $query['state']);
        self::assertSame('1&state=DECLINED', $query['page']);
    }

    public function test_branch_slashes_remain_one_encoded_operand(): void
    {
        $history = [];
        $provider = new BitbucketProvider($this->client($history));
        self::assertSame([], $provider->checks(self::REF, 'feature/example'));
        self::assertSame(self::API.'/repositories/team/app/commit/feature%2Fexample/statuses', (string) $history[0]['request']->getUri());
    }

    public static function foreignRedirects(): array
    {
        $rows = [];
        foreach (['GET', 'POST'] as $method) {
            foreach (['https://other.example.com/next', 'http://api.bitbucket.org/next', 'https://api.bitbucket.org:8443/next'] as $target) {
                $rows[] = [$method, $target];
            }
        }

        return $rows;
    }

    private function operation(BitbucketProvider $provider, string $method): array
    {
        return $method === 'GET' ? $provider->repository(self::REF) : $provider->createReview(self::REF, [
            'title' => 'Example', 'body' => 'Example private note', 'sourceBranch' => 'feature/example', 'targetBranch' => 'main',
        ]);
    }

    #[DataProvider('foreignRedirects')]
    public function test_injected_guzzle_cannot_redirect_to_another_origin(string $method, string $target): void
    {
        $history = [];
        $client = $this->client($history, [new Response(307, ['Location' => $target]), self::repositoryResponse()], [
            'allow_redirects' => ['max' => 20, 'strict' => true, 'protocols' => ['http', 'https']],
        ]);
        $provider = new BitbucketProvider($client, self::TOKEN);
        $error = $this->caught(fn () => $this->operation($provider, $method));
        self::assertInstanceOf(GitException::class, $error);
        self::assertCount(1, $history);
        self::assertStringContainsString('redirect', $error->getMessage());
        self::assertStringContainsString('base URL', $error->getMessage());
        self::assertStringNotContainsString($target, $error->getMessage());
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
        self::assertStringNotContainsString('Example private note', $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    public static function sameOriginWrites(): array
    {
        $rows = [];
        foreach ([301, 302, 303, 307, 308] as $status) {
            foreach ([false, true] as $strict) {
                $rows[] = [$status, $strict, ($status === 303 || ($status <= 302 && ! $strict)) ? 'GET' : 'POST'];
            }
        }

        return $rows;
    }

    #[DataProvider('sameOriginWrites')]
    public function test_same_origin_writes_keep_guzzle_semantics_and_the_app_callback(int $status, bool $strict, string $nextMethod): void
    {
        $history = [];
        $callbacks = 0;
        $client = $this->client($history, [new Response($status, ['Location' => '/2.0/renamed']), self::repositoryResponse()], [
            'allow_redirects' => ['strict' => $strict, 'on_redirect' => static function () use (&$callbacks): void {
                $callbacks++;
            }],
        ]);
        $provider = new BitbucketProvider($client, self::TOKEN);
        $result = $this->operation($provider, 'POST');
        self::assertSame(1, $result['number']);
        self::assertCount(2, $history);
        self::assertSame($nextMethod, $history[1]['request']->getMethod());
        self::assertSame(self::API.'/renamed', (string) $history[1]['request']->getUri());
        self::assertSame(1, $callbacks);
        if ($nextMethod === 'POST') {
            self::assertSame((string) $history[0]['request']->getBody(), (string) $history[1]['request']->getBody());
        } else {
            self::assertSame('', (string) $history[1]['request']->getBody());
        }
    }

    public function test_custom_redirect_limits_cannot_exceed_five_hops(): void
    {
        $history = [];
        $queue = array_fill(0, 7, new Response(302, ['Location' => '/2.0/renamed']));
        $queue[] = self::repositoryResponse();
        $client = $this->client($history, $queue, ['allow_redirects' => ['max' => 20]]);
        $provider = new BitbucketProvider($client, self::TOKEN);
        $error = $this->caught(static fn () => $provider->repository(self::REF));
        self::assertCount(6, $history);
        self::assertInstanceOf(GitException::class, $error);
        self::assertStringNotContainsString(self::TOKEN, $error->getMessage());
        self::assertNull($error->getPrevious());
    }

    public function test_an_app_that_disabled_redirects_keeps_its_same_origin_response(): void
    {
        $history = [];
        $response = self::repositoryResponse()->withStatus(302)->withHeader('Location', '/2.0/renamed');
        $client = $this->client($history, [$response], ['allow_redirects' => false]);
        self::assertSame('{42}', (new BitbucketProvider($client, self::TOKEN))->repository(self::REF)['id']);
        self::assertCount(1, $history);
    }

    public function test_a_foreign_redirect_is_refused_even_when_following_is_disabled(): void
    {
        $history = [];
        $response = self::repositoryResponse()->withStatus(302)->withHeader('Location', 'https://other.example.com/next');
        $client = $this->client($history, [$response], ['allow_redirects' => false]);
        $provider = new BitbucketProvider($client, self::TOKEN);
        $this->caught(static fn () => $provider->repository(self::REF));
        self::assertCount(1, $history);
    }
}
