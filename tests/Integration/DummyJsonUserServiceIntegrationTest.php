<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Integration;

use Ivanpernikau\DummyJsonUsers\DummyJsonUserService;
use Ivanpernikau\DummyJsonUsers\Exception\UserApiUnavailableException;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

#[Group('integration')]
final class DummyJsonUserServiceIntegrationTest extends TestCase
{
    private DummyJsonUserService $service;

    protected function setUp(): void
    {
        $this->service = DummyJsonUserService::createDefault();

        try {
            $this->service->getUser(1);
        } catch (UserApiUnavailableException $exception) {
            self::markTestSkipped('dummyjson.com is unreachable: ' . $exception->getMessage());
        }
    }

    public function testGetUserReturnsTheRequestedUser(): void
    {
        $user = $this->service->getUser(1);

        self::assertSame(1, $user->id);
        self::assertNotSame('', $user->firstName);
        self::assertStringContainsString('@', $user->email);
    }

    public function testListUsersHonoursThePageSize(): void
    {
        $list = $this->service->listUsers(limit: 5, offset: 0);

        self::assertSame(5, $list->limit);
        self::assertSame(0, $list->offset);
        self::assertCount(5, $list);
        self::assertGreaterThanOrEqual($list->count(), $list->total);
    }

    public function testListUsersMovesToADifferentPage(): void
    {
        $first = $this->service->listUsers(limit: 2, offset: 0);
        $second = $this->service->listUsers(limit: 2, offset: 2);

        self::assertNotEquals($first->users()[0]->id, $second->users()[0]->id);
    }

    public function testCreateUserReturnsANewId(): void
    {
        $id = $this->service->createUser('Integration', 'Test', 'integration.test@example.com');

        self::assertGreaterThan(0, $id);
    }
}
