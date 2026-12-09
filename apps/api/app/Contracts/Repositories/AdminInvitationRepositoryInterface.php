<?php

namespace App\Contracts\Repositories;

use App\Models\AdminInvitation;
use App\Models\User;
use Illuminate\Support\Collection;

interface AdminInvitationRepositoryInterface
{
    public function emailExists(string $email): bool;

    public function getActiveAdminRolesByName(array $names, bool $lockForUpdate = false): Collection;

    public function revokePendingInvitationsForEmail(string $email): void;

    public function createInvitation(array $attributes): AdminInvitation;

    public function findActiveInvitationByTokenHash(string $tokenHash): ?AdminInvitation;

    public function findInvitationForUpdate(int $id): ?AdminInvitation;

    public function createStaffUser(array $attributes): User;
}
