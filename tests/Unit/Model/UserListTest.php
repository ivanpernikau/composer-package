<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Unit\Model;

use Ivanpernikau\DummyJsonUsers\Model\User;
use Ivanpernikau\DummyJsonUsers\Model\UserList;
use PHPUnit\Framework\TestCase;

final class UserListTest extends TestCase
{
    public function testIteratesOverUsersAndCounts(): void
    {
        $users = [
            new User(1, 'Emily', 'Johnson', 'emily@example.com'),
            new User(2, 'Michael', 'Smith', 'michael@example.com'),
        ];

        $list = new UserList($users, total: 208, offset: 0, limit: 2);

        self::assertCount(2, $list);
        self::assertSame($users, iterator_to_array($list));
        self::assertSame($users, $list->users());
    }

    public function testToArrayAndJsonSerialize(): void
    {
        $users = [new User(1, 'Emily', 'Johnson', 'emily@example.com')];
        $list = new UserList($users, total: 208, offset: 5, limit: 30);

        $expected = [
            'users' => [$users[0]->toArray()],
            'total' => 208,
            'offset' => 5,
            'limit' => 30,
        ];

        self::assertSame($expected, $list->toArray());
        self::assertSame($expected, $list->jsonSerialize());
        self::assertJsonStringEqualsJsonString(
            json_encode($expected, JSON_THROW_ON_ERROR),
            json_encode($list, JSON_THROW_ON_ERROR),
        );
    }
}
