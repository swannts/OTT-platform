<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminAuthServiceInterface
{
    public function login(array $credentials): ?array;

    public function me(User $user): array;

    public function logout(User $user): void;

    public function dashboard(): array;
}
