<?php

declare(strict_types=1);

namespace MiniWms\Dto;

use MiniWms\Enum\Role;

final readonly class User
{
    public function __construct(
        public int $id,
        public string $email,
        public string $name,
        public Role $role,
        public string $passwordHash,
        public bool $isActive,
    ) {
    }

    public function isAdmin(): bool
    {
        return $this->role === Role::Admin;
    }
}
