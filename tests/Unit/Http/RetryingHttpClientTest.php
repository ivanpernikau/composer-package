<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Unit\Http;

use Ivanpernikau\DummyJsonUsers\Http\RetryingHttpClient;
use Ivanpernikau\DummyJsonUsers\Tests\Double\FakeNetworkException;
use Ivanpernikau\DummyJsonUsers\Tests\Double\FakeRequestException;
use Ivanpernikau\DummyJsonUsers\Tests\Double\QueuedClient;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class RetryingHttpClientTest extends TestCase
{
    /** @var list<int> */
    private array $delays = [];

    private function client(QueuedClient $inner, int $maxAttempts = 3): RetryingHttpClient
    {
        return new RetryingHttpClient(
            $inner,
            maxAttempts: $maxAttempts,
            baseDelayMicroseconds: 1000,
            sleep: function (int $microseconds): void {
                $this->delays[] = $microseconds;
            },
            jitter: static fn (int $capped): int => $capped,
        );
    }

    private function get(): RequestInterface
    {
        return new Request('GET', 'https://dummyjson.com/users/1');
    }

    public function testRetriesNetworkFailureThenSucceeds(): void
    {
        $request = $this->get();
        $inner = new QueuedClient(
            new FakeNetworkException($request),
            new FakeNetworkException($request),
            new Response(200),
        );

        $response = $this->client($inner)->sendRequest($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(3, $inner->calls);
        self::assertSame([1000, 2000], $this->delays);
    }

    public function testGivesUpAfterMaxAttemptsAndRethrows(): void
    {
        $request = $this->get();
        $inner = new QueuedClient(
            new FakeNetworkException($request),
            new FakeNetworkException($request),
        );

        $client = $this->client($inner, maxAttempts: 2);

        $this->expectException(NetworkExceptionInterface::class);

        try {
            $client->sendRequest($request);
        } finally {
            self::assertSame(2, $inner->calls);
        }
    }

    public function testDoesNotRetryRequestExceptionBecauseItCanNeverSucceed(): void
    {
        $request = $this->get();
        $inner = new QueuedClient(new FakeRequestException($request));

        $client = $this->client($inner);

        $this->expectException(RequestExceptionInterface::class);

        try {
            $client->sendRequest($request);
        } finally {
            self::assertSame(1, $inner->calls);
            self::assertSame([], $this->delays);
        }
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function retryableStatusProvider(): iterable
    {
        yield 'request timeout' => [408];
        yield 'too many requests' => [429];
        yield 'internal server error' => [500];
        yield 'bad gateway' => [502];
        yield 'service unavailable' => [503];
        yield 'gateway timeout' => [504];
    }

    #[DataProvider('retryableStatusProvider')]
    public function testRetriesRetryableStatusCodes(int $status): void
    {
        $inner = new QueuedClient(new Response($status), new Response(200));

        $response = $this->client($inner)->sendRequest($this->get());

        self::assertSame(200, $response->getStatusCode());
        self::assertSame(2, $inner->calls);
    }

    /**
     * @return iterable<string, array{int}>
     */
    public static function nonRetryableStatusProvider(): iterable
    {
        yield 'moved permanently' => [301];
        yield 'bad request' => [400];
        yield 'unauthorized' => [401];
        yield 'not found' => [404];
        yield 'unprocessable' => [422];
        yield 'not implemented' => [501];
    }

    #[DataProvider('nonRetryableStatusProvider')]
    public function testDoesNotRetryNonRetryableStatusCodes(int $status): void
    {
        $inner = new QueuedClient(new Response($status));

        $response = $this->client($inner)->sendRequest($this->get());

        self::assertSame($status, $response->getStatusCode());
        self::assertSame(1, $inner->calls);
    }

    public function testReturnsTheLastResponseWhenRetriesAreExhausted(): void
    {
        $inner = new QueuedClient(new Response(503), new Response(503), new Response(503));

        $response = $this->client($inner)->sendRequest($this->get());

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(3, $inner->calls);
        self::assertSame([1000, 2000], $this->delays);
    }

    public function testResendsTheRequestBodyOnEveryAttempt(): void
    {
        $payload = '{"name":"Ada"}';
        $request = new Request('PUT', 'https://dummyjson.com/users/1', [], $payload);
        $inner = new QueuedClient(new Response(503), new Response(503), new Response(200));

        $this->client($inner)->sendRequest($request);

        self::assertSame([$payload, $payload, $payload], $inner->sentBodies);
    }

    public function testDoesNotRetryNonIdempotentRequests(): void
    {
        $request = new Request('POST', 'https://dummyjson.com/users/add', [], '{"firstName":"Ada"}');
        $inner = new QueuedClient(new Response(503));

        $response = $this->client($inner)->sendRequest($request);

        self::assertSame(503, $response->getStatusCode());
        self::assertSame(1, $inner->calls);
        self::assertSame([], $this->delays);
    }

    public function testCapsTheBackoffDelay(): void
    {
        $inner = new QueuedClient(
            new Response(503),
            new Response(503),
            new Response(503),
            new Response(200),
        );

        $client = new RetryingHttpClient(
            $inner,
            maxAttempts: 4,
            baseDelayMicroseconds: 1_000_000,
            maxDelayMicroseconds: 1_500_000,
            sleep: function (int $microseconds): void {
                $this->delays[] = $microseconds;
            },
            jitter: static fn (int $capped): int => $capped,
        );

        $client->sendRequest($this->get());

        self::assertSame([1_000_000, 1_500_000, 1_500_000], $this->delays);
    }

    public function testAppliesFullJitterByDefault(): void
    {
        $inner = new QueuedClient(new Response(503), new Response(200));

        $client = new RetryingHttpClient(
            $inner,
            maxAttempts: 2,
            baseDelayMicroseconds: 1000,
            sleep: function (int $microseconds): void {
                $this->delays[] = $microseconds;
            },
        );

        $client->sendRequest($this->get());

        self::assertCount(1, $this->delays);
        self::assertGreaterThanOrEqual(500, $this->delays[0]);
        self::assertLessThanOrEqual(1000, $this->delays[0]);
    }

    public function testHonoursANumericRetryAfterHeaderOverTheComputedBackoff(): void
    {
        $inner = new QueuedClient(new Response(503, ['Retry-After' => '2']), new Response(200));

        $this->client($inner)->sendRequest($this->get());

        self::assertSame([2_000_000], $this->delays);
    }

    public function testHonoursAnHttpDateRetryAfterHeader(): void
    {
        $inRoughlyTwoSeconds = gmdate('D, d M Y H:i:s \G\M\T', time() + 2);
        $inner = new QueuedClient(new Response(503, ['Retry-After' => $inRoughlyTwoSeconds]), new Response(200));

        $this->client($inner)->sendRequest($this->get());

        self::assertCount(1, $this->delays);
        self::assertGreaterThanOrEqual(1_000_000, $this->delays[0]);
        self::assertLessThanOrEqual(3_000_000, $this->delays[0]);
    }

    public function testFallsBackToBackoffWhenRetryAfterIsNotParseable(): void
    {
        $inner = new QueuedClient(new Response(503, ['Retry-After' => 'not-a-date']), new Response(200));

        $this->client($inner)->sendRequest($this->get());

        self::assertSame([1000], $this->delays);
    }

    public function testDoesNotHonourRetryAfterOnNetworkFailures(): void
    {
        $request = $this->get();
        $inner = new QueuedClient(new FakeNetworkException($request), new Response(200));

        $this->client($inner)->sendRequest($request);

        self::assertSame([1000], $this->delays);
    }

    public function testRejectsMaxAttemptsBelowOne(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        new RetryingHttpClient(new QueuedClient(), maxAttempts: 0);
    }
}
