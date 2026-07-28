<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Double;

use Psr\Http\Client\RequestExceptionInterface;
use Psr\Http\Message\RequestInterface;

final class FakeRequestException extends \RuntimeException implements RequestExceptionInterface
{
    public function __construct(private readonly RequestInterface $request)
    {
        parent::__construct('The request cannot be sent.');
    }

    public function getRequest(): RequestInterface
    {
        return $this->request;
    }
}
