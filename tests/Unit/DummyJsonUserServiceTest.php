<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Unit;

use Http\Discovery\Exception as DiscoveryException;
use Http\Discovery\Psr18ClientDiscovery;
use Http\Mock\Client as MockClient;
use Ivanpernikau\DummyJsonUsers\DummyJsonUserService;
use Ivanpernikau\DummyJsonUsers\Exception\InvalidUserPayloadException;
use Ivanpernikau\DummyJsonUsers\Exception\UnexpectedUserApiResponseException;
use Ivanpernikau\DummyJsonUsers\Exception\UserApiException;
use Ivanpernikau\DummyJsonUsers\Exception\UserApiUnavailableException;
use Ivanpernikau\DummyJsonUsers\Exception\UserNotFoundException;
use Ivanpernikau\DummyJsonUsers\Http\RetryingHttpClient;
use Ivanpernikau\DummyJsonUsers\Tests\Double\FakeNetworkException;
use Ivanpernikau\DummyJsonUsers\Tests\Double\QueuedClient;
use Nyholm\Psr7\Factory\Psr17Factory;
use Nyholm\Psr7\Request;
use Nyholm\Psr7\Response;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;

final class DummyJsonUserServiceTest extends TestCase
{
    private MockClient $httpClient;
    private Psr17Factory $factory;
    private DummyJsonUserService $service;

    protected function setUp(): void
    {
        $this->httpClient = new MockClient();
        $this->factory = new Psr17Factory();
        $this->service = $this->serviceUsing($this->httpClient);
    }

    private function serviceUsing(ClientInterface $client): DummyJsonUserService
    {
        return new DummyJsonUserService($client, $this->factory, $this->factory);
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function jsonResponse(int $status, array $payload): Response
    {
        return new Response($status, [], json_encode($payload, JSON_THROW_ON_ERROR));
    }

    private function lastRequest(): RequestInterface
    {
        $request = $this->httpClient->getLastRequest();
        self::assertInstanceOf(RequestInterface::class, $request);

        return $request;
    }

    public function testGetUserMapsResponseToDto(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(200, [
            'id' => 1,
            'firstName' => 'Emily',
            'lastName' => 'Johnson',
            'email' => 'emily.johnson@x.dummyjson.com',
            'age' => 28,
        ]));

        $user = $this->service->getUser(1);

        self::assertSame(1, $user->id);
        self::assertSame('Emily', $user->firstName);
        self::assertSame('Johnson', $user->lastName);
        self::assertSame('emily.johnson@x.dummyjson.com', $user->email);

        $request = $this->lastRequest();
        self::assertSame('GET', $request->getMethod());
        self::assertSame('https://dummyjson.com/users/1', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Accept'));
        self::assertCount(1, $this->httpClient->getRequests());
    }

    public function testGetUserThrowsUserNotFoundOn404(): void
    {
        $this->httpClient->addResponse(new Response(404));

        try {
            $this->service->getUser(999);
            self::fail('Expected a UserNotFoundException.');
        } catch (UserNotFoundException $exception) {
            self::assertSame('User with ID 999 does not exist.', $exception->getMessage());
            self::assertSame(404, $exception->statusCode);
            self::assertSame('https://dummyjson.com/users/999', $exception->uri);
        }
    }

    public function testGetUserThrowsOnMalformedJson(): void
    {
        $this->httpClient->addResponse(new Response(200, [], 'not json'));

        try {
            $this->service->getUser(1);
            self::fail('Expected an UnexpectedUserApiResponseException.');
        } catch (UnexpectedUserApiResponseException $exception) {
            self::assertInstanceOf(\JsonException::class, $exception->getPrevious());
        }
    }

    public function testGetUserThrowsOnJsonThatIsNotAnObject(): void
    {
        $this->httpClient->addResponse(new Response(200, [], 'null'));

        $this->expectException(UnexpectedUserApiResponseException::class);

        $this->service->getUser(1);
    }

    public function testGetUserThrowsUnavailableOnConnectionFailureAndKeepsTheCause(): void
    {
        $cause = new FakeNetworkException(new Request('GET', 'https://dummyjson.com/users/1'));
        $this->httpClient->addException($cause);

        try {
            $this->service->getUser(1);
            self::fail('Expected a UserApiUnavailableException.');
        } catch (UserApiUnavailableException $exception) {
            self::assertSame($cause, $exception->getPrevious());
        }
    }

    /**
     * @return iterable<string, array{int, class-string<UserApiException>}>
     */
    public static function statusMappingProvider(): iterable
    {
        yield 'server error' => [500, UserApiUnavailableException::class];
        yield 'bad request' => [400, UnexpectedUserApiResponseException::class];
        yield 'unauthorized' => [401, UnexpectedUserApiResponseException::class];
        yield 'redirect' => [301, UnexpectedUserApiResponseException::class];
    }

    /**
     * @param class-string<UserApiException> $expected
     */
    #[DataProvider('statusMappingProvider')]
    public function testGetUserMapsUnsuccessfulStatusCodesToDomainExceptions(int $status, string $expected): void
    {
        $this->httpClient->addResponse(new Response($status));

        try {
            $this->service->getUser(1);
            self::fail('Expected a ' . $expected . '.');
        } catch (UserApiException $exception) {
            self::assertInstanceOf($expected, $exception);
            self::assertSame($status, $exception->statusCode);
            self::assertSame('https://dummyjson.com/users/1', $exception->uri);
        }
    }

    public function testListUsersMapsResponseToDto(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(200, [
            'users' => [
                ['id' => 1, 'firstName' => 'Emily', 'lastName' => 'Johnson', 'email' => 'emily@example.com'],
                ['id' => 2, 'firstName' => 'Michael', 'lastName' => 'Smith', 'email' => 'michael@example.com'],
            ],
            'total' => 208,
            'skip' => 10,
            'limit' => 3,
        ]));

        $list = $this->service->listUsers(limit: 3, offset: 10);

        self::assertCount(2, $list);
        self::assertSame(208, $list->total);
        self::assertSame(10, $list->offset);
        self::assertSame(3, $list->limit);
        self::assertSame('Michael', $list->users()[1]->firstName);

        $request = $this->lastRequest();
        self::assertSame('https://dummyjson.com/users?limit=3&skip=10', (string) $request->getUri());
    }

    /**
     * @return iterable<string, array{int, int, int, int}>
     */
    public static function paginationDefaultsProvider(): iterable
    {
        yield 'zero limit falls back to the default' => [0, 0, 30, 0];
        yield 'negative limit falls back to the default' => [-5, 0, 30, 0];
        yield 'negative offset falls back to zero' => [10, -1, 10, 0];
    }

    #[DataProvider('paginationDefaultsProvider')]
    public function testListUsersFallsBackToSaneDefaultsForInvalidInput(
        int $limit,
        int $offset,
        int $expectedLimit,
        int $expectedOffset,
    ): void {
        $this->httpClient->addResponse($this->jsonResponse(200, [
            'users' => [],
            'total' => 0,
            'skip' => $expectedOffset,
            'limit' => $expectedLimit,
        ]));

        $this->service->listUsers($limit, $offset);

        $request = $this->lastRequest();
        self::assertSame(
            "https://dummyjson.com/users?limit={$expectedLimit}&skip={$expectedOffset}",
            (string) $request->getUri(),
        );
    }

    public function testListUsersRejectsAUsersFieldThatIsNotAList(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(200, [
            'users' => 'not-a-list',
            'total' => 0,
            'skip' => 0,
            'limit' => 30,
        ]));

        $this->expectException(UnexpectedUserApiResponseException::class);

        $this->service->listUsers();
    }

    public function testListUsersRejectsAUserEntryThatIsNotAnObject(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(200, [
            'users' => ['not-an-object'],
            'total' => 1,
            'skip' => 0,
            'limit' => 30,
        ]));

        $this->expectException(UnexpectedUserApiResponseException::class);

        $this->service->listUsers();
    }

    public function testListUsersAcceptsNumericStringMetadata(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(200, [
            'users' => [],
            'total' => '208',
            'skip' => '10',
            'limit' => '3',
        ]));

        $list = $this->service->listUsers(limit: 3, offset: 10);

        self::assertSame(208, $list->total);
        self::assertSame(10, $list->offset);
        self::assertSame(3, $list->limit);
    }

    public function testListUsersFallsBackToRequestedValuesWhenMetadataIsMissing(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(200, ['users' => []]));

        $list = $this->service->listUsers(limit: 5, offset: 10);

        self::assertSame(0, $list->total);
        self::assertSame(10, $list->offset);
        self::assertSame(5, $list->limit);
    }

    public function testCreateUserReturnsTheNewId(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(201, [
            'id' => 209,
            'firstName' => 'Alice',
            'lastName' => 'Doe',
            'email' => 'alice@example.com',
        ]));

        $id = $this->service->createUser('Alice', 'Doe', 'alice@example.com');

        self::assertSame(209, $id);

        $request = $this->lastRequest();
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://dummyjson.com/users/add', (string) $request->getUri());
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));
        self::assertSame(
            ['firstName' => 'Alice', 'lastName' => 'Doe', 'email' => 'alice@example.com'],
            json_decode((string) $request->getBody(), true, flags: JSON_THROW_ON_ERROR),
        );
    }

    public function testCreateUserSurfacesTheApiReasonWhenThePayloadIsRejected(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(400, ['message' => 'email already taken']));

        $this->expectException(InvalidUserPayloadException::class);
        $this->expectExceptionMessage('email already taken');

        $this->service->createUser('Alice', 'Doe', 'alice@example.com');
    }

    public function testCreateUserDoesNotBlameThePayloadForAnAuthFailure(): void
    {
        $this->httpClient->addResponse(new Response(401));

        $this->expectException(UnexpectedUserApiResponseException::class);

        $this->service->createUser('Alice', 'Doe', 'alice@example.com');
    }

    public function testCreateUserThrowsWhenTheResponseHasNoId(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(201, ['firstName' => 'Alice']));

        $this->expectException(UnexpectedUserApiResponseException::class);

        $this->service->createUser('Alice', 'Doe', 'alice@example.com');
    }

    public function testCreateUserThrowsWhenTheReturnedIdIsNotNumeric(): void
    {
        $this->httpClient->addResponse($this->jsonResponse(201, ['id' => ['not-a-number']]));

        $this->expectException(UnexpectedUserApiResponseException::class);

        $this->service->createUser('Alice', 'Doe', 'alice@example.com');
    }

    public function testNormalisesATrailingSlashInTheBaseUri(): void
    {
        $service = new DummyJsonUserService($this->httpClient, $this->factory, $this->factory, 'https://example.test/');
        $this->httpClient->addResponse($this->jsonResponse(200, [
            'id' => 1,
            'firstName' => 'Emily',
            'lastName' => 'Johnson',
            'email' => 'emily@example.com',
        ]));

        $service->getUser(1);

        $request = $this->lastRequest();
        self::assertSame('https://example.test/users/1', (string) $request->getUri());
    }

    public function testRetriesTransientFailuresAndEventuallyReportsTheApiUnavailable(): void
    {
        $inner = new QueuedClient(new Response(503), new Response(503), new Response(503));
        $service = $this->serviceUsing(new RetryingHttpClient(
            $inner,
            maxAttempts: 3,
            sleep: static fn (int $microseconds): null => null,
        ));

        $this->expectException(UserApiUnavailableException::class);

        try {
            $service->getUser(1);
        } finally {
            self::assertSame(3, $inner->calls);
        }
    }

    public function testRecoversFromATransientFailureWithoutTheCallerNoticing(): void
    {
        $inner = new QueuedClient(
            new Response(503),
            $this->jsonResponse(200, [
                'id' => 1,
                'firstName' => 'Emily',
                'lastName' => 'Johnson',
                'email' => 'emily@example.com',
            ]),
        );
        $service = $this->serviceUsing(new RetryingHttpClient(
            $inner,
            maxAttempts: 3,
            sleep: static fn (int $microseconds): null => null,
        ));

        $user = $service->getUser(1);

        self::assertSame('Emily', $user->firstName);
        self::assertSame(2, $inner->calls);
    }

    public function testCreateDefaultDiscoversAnInstalledClientWithoutTouchingTheNetwork(): void
    {
        $service = DummyJsonUserService::createDefault();

        self::assertNotSame($this->service, $service);
    }

    public function testCreateDefaultNeverReadsEnvironmentVariablesItself(): void
    {
        $service = DummyJsonUserService::createDefault(baseUri: 'https://staging.example.test/');

        $baseUri = new \ReflectionProperty(DummyJsonUserService::class, 'baseUri');

        self::assertSame('https://staging.example.test', $baseUri->getValue($service));
    }

    public function testCreateDefaultTranslatesADiscoveryFailureIntoADomainException(): void
    {
        $strategies = Psr18ClientDiscovery::getStrategies();
        Psr18ClientDiscovery::setStrategies([]);

        try {
            DummyJsonUserService::createDefault();
            self::fail('Expected a UserApiUnavailableException.');
        } catch (UserApiUnavailableException $exception) {
            self::assertInstanceOf(DiscoveryException::class, $exception->getPrevious());
        } finally {
            Psr18ClientDiscovery::setStrategies([...$strategies]);
        }
    }

    public function testEveryFailureModeIsCatchableAsASingleType(): void
    {
        $this->httpClient->addResponse(new Response(404));

        $this->expectException(UserApiException::class);

        $this->service->getUser(999);
    }
}
