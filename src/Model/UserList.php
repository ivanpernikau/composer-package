<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Model;

/**
 * @implements \IteratorAggregate<int, User>
 */
final readonly class UserList implements \IteratorAggregate, \Countable, \JsonSerializable
{
    /**
     * @param list<User> $users
     */
    public function __construct(
        private array $users,
        public int $total,
        public int $offset,
        public int $limit,
    ) {
    }

    /**
     * @return list<User>
     */
    public function users(): array
    {
        return $this->users;
    }

    public function count(): int
    {
        return count($this->users);
    }

    /**
     * @return \ArrayIterator<int, User>
     */
    public function getIterator(): \ArrayIterator
    {
        return new \ArrayIterator($this->users);
    }

    /**
     * @return array{users: list<array{id: int|null, firstName: string, lastName: string, email: string}>, total: int, offset: int, limit: int}
     */
    public function toArray(): array
    {
        return [
            'users' => array_map(static fn (User $user): array => $user->toArray(), $this->users),
            'total' => $this->total,
            'offset' => $this->offset,
            'limit' => $this->limit,
        ];
    }

    /**
     * @return array{users: list<array{id: int|null, firstName: string, lastName: string, email: string}>, total: int, offset: int, limit: int}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
