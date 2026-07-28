# dummyjson-users

![PHP](https://img.shields.io/badge/php-8.4-777bb4)
![PHPStan](https://img.shields.io/badge/PHPStan-level%209-brightgreen)
![Coverage](https://img.shields.io/badge/coverage-100%25-brightgreen)
![Tests](https://img.shields.io/badge/tests-75%20unit%20%2B%204%20integration-brightgreen)

Framework-agnostic PHP client for reading and creating users through the
[dummyjson.com](https://dummyjson.com/docs/users) API.

## Requirements

PHP 8.4 and any [PSR-18](https://www.php-fig.org/psr/psr-18/) HTTP client with a
[PSR-17](https://www.php-fig.org/psr/psr-17/) factory implementation.

## Quick start

Docker and Make are the only prerequisites. `make` builds the image, installs
dependencies, runs PHPStan and runs the tests with coverage.

```
make                   build, analyse, test
make test              unit suite
make test-offline      unit suite with networking disabled
make test-integration  integration suite against the live API
make test-all          both suites
make coverage          coverage report in build/coverage/index.html
make stan              PHPStan at level 9
make shell             shell inside the container
make clean             drop vendor, caches and build artefacts
make help              list targets
```

With a local PHP 8.4 the `composer` scripts below do the same without Docker.

## Installation

```
composer require ivanpernikau/dummyjson-users
```

The package depends on PSR interfaces only and finds a concrete client at
runtime through [`php-http/discovery`](https://github.com/php-http/discovery),
so an app that already has Guzzle or Symfony HttpClient works unchanged. If none
is installed:

```
composer require guzzlehttp/guzzle
composer config allow-plugins.php-http/discovery true
```

## Usage

```php
use Ivanpernikau\DummyJsonUsers\DummyJsonUserService;

$users = DummyJsonUserService::createDefault();

$user = $users->getUser(1);
echo $user->firstName, ' ', $user->lastName;

$page = $users->listUsers(limit: 10, offset: 0);
foreach ($page as $user) {
    echo $user->email, PHP_EOL;
}
echo count($page), ' of ', $page->total;

$newUserId = $users->createUser('Ada', 'Lovelace', 'ada@example.com');
```

dummyjson.com simulates writes: `createUser()` returns a real allocated ID, but
the user is not persisted and cannot be read back.

By default `createDefault()` talks to `https://dummyjson.com`. It never reads
environment variables itself; pass a different URI, for example from your own
config or `getenv()`, if you need to point it at a staging mirror or a local
fixture server:

```php
$users = DummyJsonUserService::createDefault(baseUri: getenv('DUMMYJSON_BASE_URI') ?: null);
```

### DTOs

`User` and `UserList` implement `JsonSerializable` and convert to plain arrays.
`UserList` is also `Countable` and `IteratorAggregate`.

```php
$user->toArray();    // ['id' => 1, 'firstName' => ..., 'lastName' => ..., 'email' => ...]
json_encode($user);  // same shape
$page->toArray();    // ['users' => [...], 'total' => 208, 'offset' => 0, 'limit' => 10]
```

Only the four required fields are collected. `id` is nullable: it is always set
on a `User` returned by the service, and only null for a `User` you build
yourself to represent one that has not been created yet.

### Wiring into an application

Type-hint `UserServiceInterface` rather than the concrete class.

```php
use Ivanpernikau\DummyJsonUsers\Contract\UserServiceInterface;
use Ivanpernikau\DummyJsonUsers\DummyJsonUserService;

$container->singleton(
    UserServiceInterface::class,
    static fn (): UserServiceInterface => DummyJsonUserService::createDefault(),
);
```

`createDefault()` discovers a client and wraps it in `RetryingHttpClient`. For
full control, build the service directly:

```php
$service = new DummyJsonUserService(
    httpClient: new RetryingHttpClient($myPsr18Client, maxAttempts: 5),
    requestFactory: $myRequestFactory,
    streamFactory: $myStreamFactory,
);
```

## Retries

`RetryingHttpClient` is a PSR-18 decorator, so retrying composes with any client
and stays optional. It retries transport failures reported as
`NetworkExceptionInterface` and responses with status 408, 429, 500, 502, 503 or
504, backing off exponentially from 100 ms up to 2 s.

`RequestExceptionInterface` is not retried. PSR-18 defines it as a request that
cannot be sent, so a second attempt would fail identically.

Only idempotent methods are retried. `createUser()` issues a `POST` and is
therefore sent once: a 5xx arriving after the write landed would create a
duplicate user, and the API has no idempotency key. When a retried request has a
body, the body is rewound first, so no attempt sends an empty payload.

Backoff uses full jitter by default (a random delay between half and all of the
computed value), so concurrent clients retrying at the same time don't all wake
up together. A `Retry-After` header on the response, numeric or an HTTP date, is
honoured over the computed backoff, since the server's own estimate is more
accurate than a guess.

## Errors

Every failure leaves the package as a subclass of `UserApiException`, which
carries the HTTP status code and the request URI whenever they are known, so a
caller doesn't have to parse the message text to react programmatically.

```php
try {
    $user = $users->getUser(9999);
} catch (UserNotFoundException $e) {
    // map to your own 404
} catch (UserApiException $e) {
    $logger->error($e->getMessage(), [
        'status' => $e->statusCode,
        'uri' => $e->uri,
        'previous' => $e->getPrevious(),
    ]);
}
```

| Exception | Raised when |
|---|---|
| `UserNotFoundException` | `getUser()` receives a 404 |
| `InvalidUserPayloadException` | the API answered 400 or 422 when creating a user |
| `UserApiUnavailableException` | the transport failed, no PSR-18 client could be found, or the API returned 5xx |
| `UnexpectedUserApiResponseException` | the body was not JSON, a field was missing or the wrong type, or the status code does not fit any case above |

Exceptions from the transport and from third-party packages are translated at
the boundary and attached as `$previous`, so a Guzzle `ClientException`, a
`JsonException`, or a discovery failure never reaches calling code in its
original form. Nothing is swallowed: only the caller knows whether a missing
user should become a 404, a queued retry, or a log line.

An out-of-range `limit` or a negative `offset` is not treated as an error. It
falls back to the default (`limit: 30`, `offset: 0`) instead of raising an
exception, since a bad page number is routine and does not warrant one.

## Testing

```
composer test              # unit suite, no network
composer test:integration  # live dummyjson.com API
composer test:all          # both
composer test:coverage     # unit suite with coverage report
composer stan              # PHPStan at level 9
```

The unit suite injects a mock PSR-18 client and asserts against canned PSR-7
responses, so it does not depend on dummyjson.com being up or on its sample
data. `phpunit` with no arguments runs that suite, so a bare
`vendor/bin/phpunit` stays offline-safe.

The integration suite is the only code that touches the network. It is grouped
under `integration`, excluded from the default suite, and skips itself when the
API is unreachable.

### Coverage

The unit suite alone covers all of `src/`:

```
Classes: 100.00% (5/5)
Methods: 100.00% (28/28)
Lines:   100.00% (204/204)
```

`make coverage` writes an HTML report to `build/coverage/index.html` and a clover
file to `build/clover.xml`. The bundled `Dockerfile` includes
[pcov](https://github.com/krakjoe/pcov), and CI uploads the HTML report as a
build artefact.

### Static analysis

PHPStan runs at level 9 over `src/` and `tests/` with no errors and no
baseline. GitHub Actions runs it, the unit suite and the offline check on every
push. The integration job runs separately and is allowed to fail, since a
third-party API being down is not a defect in this package.
