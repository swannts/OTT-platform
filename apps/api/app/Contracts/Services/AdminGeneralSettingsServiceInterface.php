<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminGeneralSettingsServiceInterface
{
    public function show(): array;

    public function update(User $actor, array $changes, string $reason): array;
}
