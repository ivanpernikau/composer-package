<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Tests\Unit\Model;

use Ivanpernikau\DummyJsonUsers\Exception\UnexpectedUserApiResponseException;
use Ivanpernikau\DummyJsonUsers\Model\User;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class UserTest extends TestCase
{
    public function testFromArrayCollectsOnlyTheFieldsWeCareAbout(): void
    {
        $user = User::fromArray([
            'id' => 1,
            'firstName' => 'Emily',
            'lastName' => 'Johnson',
            'email' => 'emily.johnson@x.dummyjson.com',
            'age' => 28,
            'gender' => 'female',
        ]);

        self::assertSame(1, $user->id);
        self::assertSame('Emily', $user->firstName);
        self::assertSame('Johnson', $user->lastName);
        self::assertSame('emily.johnson@x.dummyjson.com', $user->email);
    }

    public function testFromArrayAllowsAMissingIdForAUserThatDoesNotExistYet(): void
    {
        $user = User::fromArray([
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
            'email' => 'ada@example.com',
        ]);

        self::assertNull($user->id);
    }

    public function testToArrayAndJsonSerializeMatch(): void
    {
        $user = new User(id: 1, firstName: 'Emily', lastName: 'Johnson', email: 'emily@example.com');

        $expected = [
            'id' => 1,
            'firstName' => 'Emily',
            'lastName' => 'Johnson',
            'email' => 'emily@example.com',
        ];

        self::assertSame($expected, $user->toArray());
        self::assertSame($expected, $user->jsonSerialize());
        self::assertJsonStringEqualsJsonString(
            json_encode($expected, JSON_THROW_ON_ERROR),
            json_encode($user, JSON_THROW_ON_ERROR),
        );
    }

    public function testANotYetCreatedUserHasNoId(): void
    {
        $user = new User(id: null, firstName: 'Ada', lastName: 'Lovelace', email: 'ada@example.com');

        self::assertNull($user->id);
        self::assertNull($user->toArray()['id']);
    }

    /**
     * @return iterable<string, array{array<string, mixed>}>
     */
    public static function invalidFieldProvider(): iterable
    {
        yield 'missing firstName' => [['lastName' => 'Lovelace', 'email' => 'ada@example.com']];
        yield 'firstName is an array' => [['firstName' => ['Ada'], 'lastName' => 'Lovelace', 'email' => 'ada@example.com']];
        yield 'lastName is null' => [['firstName' => 'Ada', 'lastName' => null, 'email' => 'ada@example.com']];
        yield 'email is an integer' => [['firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 42]];
        yield 'id is an array' => [['id' => ['1'], 'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com']];
        yield 'id is not numeric' => [['id' => 'not-a-number', 'firstName' => 'Ada', 'lastName' => 'Lovelace', 'email' => 'ada@example.com']];
    }

    /**
     * @param array<string, mixed> $data
     */
    #[DataProvider('invalidFieldProvider')]
    public function testFromArrayRejectsMissingOrWrongTypedFields(array $data): void
    {
        $this->expectException(UnexpectedUserApiResponseException::class);

        User::fromArray($data);
    }

    public function testFromArrayAcceptsANumericStringId(): void
    {
        $user = User::fromArray([
            'id' => '17',
            'firstName' => 'Ada',
            'lastName' => 'Lovelace',
            'email' => 'ada@example.com',
        ]);

        self::assertSame(17, $user->id);
    }

    public function testSurvivesAJsonRoundTrip(): void
    {
        $user = new User(id: 7, firstName: 'Ada', lastName: 'Lovelace', email: 'ada@example.com');

        $decoded = json_decode(json_encode($user, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        self::assertEquals($user, User::fromArray($decoded));
    }
}
