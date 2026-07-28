<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers;

use Http\Discovery\Exception as DiscoveryException;
use Http\Discovery\Psr17FactoryDiscovery;
use Http\Discovery\Psr18ClientDiscovery;
use Ivanpernikau\DummyJsonUsers\Contract\UserServiceInterface;
use Ivanpernikau\DummyJsonUsers\Exception\InvalidUserPayloadException;
use Ivanpernikau\DummyJsonUsers\Exception\UnexpectedUserApiResponseException;
use Ivanpernikau\DummyJsonUsers\Exception\UserApiUnavailableException;
use Ivanpernikau\DummyJsonUsers\Exception\UserNotFoundException;
use Ivanpernikau\DummyJsonUsers\Http\RetryingHttpClient;
use Ivanpernikau\DummyJsonUsers\Model\User;
use Ivanpernikau\DummyJsonUsers\Model\UserList;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestFactoryInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\StreamFactoryInterface;

final readonly class DummyJsonUserService implements UserServiceInterface
{
    private const string DEFAULT_BASE_URI = 'https://dummyjson.com';

    private const int DEFAULT_LIMIT = 30;

    private string $baseUri;

    public function __construct(
        private ClientInterface $httpClient,
        private RequestFactoryInterface $requestFactory,
        private StreamFactoryInterface $streamFactory,
        string $baseUri = self::DEFAULT_BASE_URI,
    ) {
        $this->baseUri = rtrim($baseUri, '/');
    }

    public static function createDefault(?string $baseUri = null): self
    {
        try {
            return new self(
                httpClient: new RetryingHttpClient(Psr18ClientDiscovery::find()),
                requestFactory: Psr17FactoryDiscovery::findRequestFactory(),
                streamFactory: Psr17FactoryDiscovery::findStreamFactory(),
                baseUri: $baseUri ?? self::DEFAULT_BASE_URI,
            );
        } catch (DiscoveryException $exception) {
            throw new UserApiUnavailableException(
                'No PSR-18 HTTP client is installed. Install one, for example guzzlehttp/guzzle.',
                previous: $exception,
            );
        }
    }

    public function getUser(int $id): User
    {
        $request = $this->get('/users/' . $id);
        $response = $this->send($request);

        if ($response->getStatusCode() === 404) {
            throw new UserNotFoundException(
                'User with ID ' . $id . ' does not exist.',
                statusCode: 404,
                uri: (string) $request->getUri(),
            );
        }

        $this->assertSuccessful($request, $response);

        return User::fromArray($this->decodeBody($request, $response));
    }

    public function listUsers(int $limit = self::DEFAULT_LIMIT, int $offset = 0): UserList
    {
        if ($limit < 1) {
            $limit = self::DEFAULT_LIMIT;
        }

        if ($offset < 0) {
            $offset = 0;
        }

        $query = http_build_query(['limit' => $limit, 'skip' => $offset]);
        $request = $this->get('/users?' . $query);
        $response = $this->send($request);
        $this->assertSuccessful($request, $response);

        $body = $this->decodeBody($request, $response);
        $rawUsers = $body['users'] ?? [];

        if (!is_array($rawUsers)) {
            throw new UnexpectedUserApiResponseException(
                'dummyjson.com returned a "users" field that was not a list.',
                statusCode: $response->getStatusCode(),
                uri: (string) $request->getUri(),
            );
        }

        $users = [];

        foreach ($rawUsers as $rawUser) {
            if (!is_array($rawUser)) {
                throw new UnexpectedUserApiResponseException(
                    'dummyjson.com returned a user that was not an object.',
                    statusCode: $response->getStatusCode(),
                    uri: (string) $request->getUri(),
                );
            }

            $users[] = User::fromArray($rawUser);
        }

        return new UserList(
            users: $users,
            total: $this->intOrDefault($body['total'] ?? null, 0),
            offset: $this->intOrDefault($body['skip'] ?? null, $offset),
            limit: $this->intOrDefault($body['limit'] ?? null, $limit),
        );
    }

    public function createUser(string $firstName, string $lastName, string $email): int
    {
        $payload = json_encode(
            ['firstName' => $firstName, 'lastName' => $lastName, 'email' => $email],
            JSON_THROW_ON_ERROR,
        );

        $request = $this->requestFactory
            ->createRequest('POST', $this->baseUri . '/users/add')
            ->withHeader('Accept', 'application/json')
            ->withHeader('Content-Type', 'application/json')
            ->withBody($this->streamFactory->createStream($payload));

        $response = $this->send($request);

        if ($response->getStatusCode() === 400 || $response->getStatusCode() === 422) {
            throw new InvalidUserPayloadException(
                'dummyjson.com rejected the new user: ' . (string) $response->getBody(),
                statusCode: $response->getStatusCode(),
                uri: (string) $request->getUri(),
            );
        }

        $this->assertSuccessful($request, $response);

        $body = $this->decodeBody($request, $response);
        $id = $body['id'] ?? null;

        if (!is_int($id) && !(is_string($id) && ctype_digit($id))) {
            throw new UnexpectedUserApiResponseException(
                'dummyjson.com did not return a valid user id.',
                statusCode: $response->getStatusCode(),
                uri: (string) $request->getUri(),
            );
        }

        return (int) $id;
    }

    private function get(string $path): RequestInterface
    {
        return $this->requestFactory
            ->createRequest('GET', $this->baseUri . $path)
            ->withHeader('Accept', 'application/json');
    }

    private function send(RequestInterface $request): ResponseInterface
    {
        try {
            return $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $exception) {
            throw new UserApiUnavailableException(
                'Could not reach dummyjson.com.',
                uri: (string) $request->getUri(),
                previous: $exception,
            );
        }
    }

    private function assertSuccessful(RequestInterface $request, ResponseInterface $response): void
    {
        $status = $response->getStatusCode();

        if ($status >= 200 && $status < 300) {
            return;
        }

        $uri = (string) $request->getUri();

        if ($status >= 500) {
            throw new UserApiUnavailableException(
                'dummyjson.com responded with status ' . $status . '.',
                statusCode: $status,
                uri: $uri,
            );
        }

        throw new UnexpectedUserApiResponseException(
            'dummyjson.com responded with status ' . $status . '.',
            statusCode: $status,
            uri: $uri,
        );
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodeBody(RequestInterface $request, ResponseInterface $response): array
    {
        try {
            $decoded = json_decode((string) $response->getBody(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $exception) {
            throw new UnexpectedUserApiResponseException(
                'dummyjson.com returned a response that was not valid JSON.',
                statusCode: $response->getStatusCode(),
                uri: (string) $request->getUri(),
                previous: $exception,
            );
        }

        if (!is_array($decoded)) {
            throw new UnexpectedUserApiResponseException(
                'dummyjson.com returned a response that was not valid JSON.',
                statusCode: $response->getStatusCode(),
                uri: (string) $request->getUri(),
            );
        }

        return $decoded;
    }

    private function intOrDefault(mixed $value, int $default): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return $default;
    }
}
