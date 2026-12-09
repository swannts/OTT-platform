<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminInvitationServiceInterface
{
    public function store(User $actor, array $data): array;

    public function accept(array $data): array;
}
