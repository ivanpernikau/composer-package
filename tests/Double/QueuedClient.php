<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Double;

use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class QueuedClient implements ClientInterface
{
    /** @var list<ResponseInterface|\Throwable> */
    private array $queue;

    /** @var list<string> */
    public array $sentBodies = [];

    public int $calls = 0;

    public function __construct(ResponseInterface|\Throwable ...$queue)
    {
        $this->queue = array_values($queue);
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->calls++;
        $this->sentBodies[] = $request->getBody()->getContents();

        $next = array_shift($this->queue);

        if ($next === null) {
            throw new \LogicException('QueuedClient received more requests than it has queued results.');
        }

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next;
    }
}
