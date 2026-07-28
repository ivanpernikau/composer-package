<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Exception;

abstract class UserApiException extends \RuntimeException
{
    public function __construct(
        string $message,
        public readonly ?int $statusCode = null,
        public readonly ?string $uri = null,
        ?\Throwable $previous = null,
    ) {
        parent::__construct($message, previous: $previous);
    }
}
