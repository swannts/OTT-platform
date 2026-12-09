<?php

namespace App\Contracts\Repositories;

use App\Models\User;

interface AdminAuthRepositoryInterface
{
    public function findByEmailForUpdate(string $email): ?User;

    public function dashboardStats(): array;
}
