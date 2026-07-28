<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Contract;

use Ivanpernikau\DummyJsonUsers\Exception\InvalidUserPayloadException;
use Ivanpernikau\DummyJsonUsers\Exception\UnexpectedUserApiResponseException;
use Ivanpernikau\DummyJsonUsers\Exception\UserApiUnavailableException;
use Ivanpernikau\DummyJsonUsers\Exception\UserNotFoundException;
use Ivanpernikau\DummyJsonUsers\Model\User;
use Ivanpernikau\DummyJsonUsers\Model\UserList;

interface UserServiceInterface
{
    /**
     * @throws UserNotFoundException
     * @throws UserApiUnavailableException
     * @throws UnexpectedUserApiResponseException
     */
    public function getUser(int $id): User;

    /**
     * @throws UserApiUnavailableException
     * @throws UnexpectedUserApiResponseException
     */
    public function listUsers(int $limit = 30, int $offset = 0): UserList;

    /**
     * @throws InvalidUserPayloadException
     * @throws UserApiUnavailableException
     * @throws UnexpectedUserApiResponseException
     */
    public function createUser(string $firstName, string $lastName, string $email): int;
}
