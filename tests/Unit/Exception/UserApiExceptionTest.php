<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Unit\Exception;

use Ivanpernikau\DummyJsonUsers\Exception\InvalidUserPayloadException;
use Ivanpernikau\DummyJsonUsers\Exception\UnexpectedUserApiResponseException;
use Ivanpernikau\DummyJsonUsers\Exception\UserApiException;
use Ivanpernikau\DummyJsonUsers\Exception\UserApiUnavailableException;
use Ivanpernikau\DummyJsonUsers\Exception\UserNotFoundException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserApiExceptionTest extends TestCase
{
    /**
     * @return iterable<string, array{\Throwable}>
     */
    public static function everyFailureProvider(): iterable
    {
        yield 'not found' => [new UserNotFoundException('User with ID 1 does not exist.')];
        yield 'invalid payload' => [new InvalidUserPayloadException('bad request')];
        yield 'unavailable' => [new UserApiUnavailableException('could not reach the api')];
        yield 'unexpected response' => [new UnexpectedUserApiResponseException('bad response')];
    }

    #[DataProvider('everyFailureProvider')]
    public function testEveryFailureIsCatchableUnderTheSharedBase(\Throwable $exception): void
    {
        self::assertInstanceOf(UserApiException::class, $exception);
        self::assertNotSame('', $exception->getMessage());
    }

    public function testThePreviousExceptionIsPreserved(): void
    {
        $cause = new \RuntimeException('connection refused');

        $exception = new UserApiUnavailableException('could not reach the api', previous: $cause);

        self::assertSame($cause, $exception->getPrevious());
    }

    public function testStatusCodeAndUriAreExposedForProgrammaticHandling(): void
    {
        $exception = new UnexpectedUserApiResponseException(
            'dummyjson.com responded with status 503.',
            statusCode: 503,
            uri: 'https://dummyjson.com/users/1',
        );

        self::assertSame(503, $exception->statusCode);
        self::assertSame('https://dummyjson.com/users/1', $exception->uri);
    }

    public function testStatusCodeAndUriAreNullWhenNotGiven(): void
    {
        $exception = new UserApiUnavailableException('could not reach the api');

        self::assertNull($exception->statusCode);
        self::assertNull($exception->uri);
    }
}
