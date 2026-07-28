<?php

declare(strict_types=1);

namespace Ivanpernikau\DummyJsonUsers\Model;

use Ivanpernikau\DummyJsonUsers\Exception\UnexpectedUserApiResponseException;

final readonly class User implements \JsonSerializable
{
    public function __construct(
        public ?int $id,
        public string $firstName,
        public string $lastName,
        public string $email,
    ) {
    }

    /**
     * Expects "id" (optional), "firstName", "lastName" and "email" keys.
     *
     * @param array<array-key, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $firstName = $data['firstName'] ?? null;
        $lastName = $data['lastName'] ?? null;
        $email = $data['email'] ?? null;

        if (!is_string($firstName) || !is_string($lastName) || !is_string($email)) {
            throw new UnexpectedUserApiResponseException(
                'dummyjson.com returned a user with a missing or invalid field.',
            );
        }

        $rawId = $data['id'] ?? null;

        $id = match (true) {
            $rawId === null => null,
            is_int($rawId) => $rawId,
            is_string($rawId) && ctype_digit($rawId) => (int) $rawId,
            default => throw new UnexpectedUserApiResponseException(
                'dummyjson.com returned a user with an invalid id.',
            ),
        };

        return new self(id: $id, firstName: $firstName, lastName: $lastName, email: $email);
    }

    /**
     * @return array{id: int|null, firstName: string, lastName: string, email: string}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'firstName' => $this->firstName,
            'lastName' => $this->lastName,
            'email' => $this->email,
        ];
    }

    /**
     * @return array{id: int|null, firstName: string, lastName: string, email: string}
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
