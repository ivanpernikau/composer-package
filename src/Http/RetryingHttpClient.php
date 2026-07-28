<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Http;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Client\NetworkExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final readonly class RetryingHttpClient implements ClientInterface
{
    private const array IDEMPOTENT_METHODS = ['GET', 'HEAD', 'OPTIONS', 'TRACE', 'PUT', 'DELETE'];

    private const array RETRYABLE_STATUS_CODES = [408, 429, 500, 502, 503, 504];

    private \Closure $sleep;

    private \Closure $jitter;

    /**
     * @param \Closure(int): void $sleep receives the delay in microseconds
     * @param \Closure(int): int $jitter receives the capped delay and returns the delay actually used
     */
    public function __construct(
        private ClientInterface $inner,
        private int $maxAttempts = 3,
        private int $baseDelayMicroseconds = 100_000,
        private int $maxDelayMicroseconds = 2_000_000,
        ?\Closure $sleep = null,
        ?\Closure $jitter = null,
    ) {
        if ($maxAttempts < 1) {
            throw new \InvalidArgumentException('maxAttempts must be at least 1.');
        }

        $this->sleep = $sleep ?? usleep(...);
        $this->jitter = $jitter ?? static fn (int $capped): int => random_int(intdiv($capped, 2), max($capped, 1));
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $attempt = 1;

        while (true) {
            try {
                $response = $this->inner->sendRequest($request);
            } catch (NetworkExceptionInterface $exception) {
                if (!$this->canRetry($request, $attempt)) {
                    throw $exception;
                }

                $this->rewind($request);
                $this->wait($attempt, null);
                $attempt++;

                continue;
            }

            if (!in_array($response->getStatusCode(), self::RETRYABLE_STATUS_CODES, true)) {
                return $response;
            }

            if (!$this->canRetry($request, $attempt)) {
                return $response;
            }

            $this->rewind($request);
            $this->wait($attempt, $response);
            $attempt++;
        }
    }

    private function canRetry(RequestInterface $request, int $attempt): bool
    {
        if ($attempt >= $this->maxAttempts) {
            return false;
        }

        if (!in_array($request->getMethod(), self::IDEMPOTENT_METHODS, true)) {
            return false;
        }

        $body = $request->getBody();

        return $body->getSize() === 0 || $body->isSeekable();
    }

    private function rewind(RequestInterface $request): void
    {
        $body = $request->getBody();

        if ($body->getSize() !== 0) {
            $body->rewind();
        }
    }

    private function wait(int $attempt, ?ResponseInterface $response): void
    {
        $delay = $this->retryAfterMicroseconds($response) ?? $this->backoffMicroseconds($attempt);

        ($this->sleep)($delay);
    }

    private function backoffMicroseconds(int $attempt): int
    {
        $capped = min($this->baseDelayMicroseconds * 2 ** min($attempt - 1, 16), $this->maxDelayMicroseconds);

        return ($this->jitter)($capped);
    }

    private function retryAfterMicroseconds(?ResponseInterface $response): ?int
    {
        if ($response === null || !$response->hasHeader('Retry-After')) {
            return null;
        }

        $value = $response->getHeaderLine('Retry-After');

        if (ctype_digit($value)) {
            return ((int) $value) * 1_000_000;
        }

        $timestamp = strtotime($value);

        if ($timestamp === false) {
            return null;
        }

        return max($timestamp - time(), 0) * 1_000_000;
    }
}
