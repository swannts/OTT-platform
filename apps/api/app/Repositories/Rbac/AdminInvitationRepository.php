<?php

namespace App\Repositories\Rbac;

use App\Contracts\Repositories\AdminInvitationRepositoryInterface;
use App\Models\AdminInvitation;
use App\Models\Role;
use App\Models\User;
use Illuminate\Support\Collection;

class AdminInvitationRepository implements AdminInvitationRepositoryInterface
{
    public function emailExists(string $email): bool
    {
        return User::query()->whereRaw('LOWER(email) = ?', [$email])->exists();
    }

    public function getActiveAdminRolesByName(array $names, bool $lockForUpdate = false): Collection
    {
        $query = Role::query()
            ->where('guard_name', 'web')
            ->where('is_admin_role', true)
            ->where('is_active', true)
            ->whereIn('name', $names);

        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->get();
    }

    public function revokePendingInvitationsForEmail(string $email): void
    {
        AdminInvitation::query()
            ->where('email', $email)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->update(['revoked_at' => now()]);
    }

    public function createInvitation(array $attributes): AdminInvitation
    {
        return AdminInvitation::query()->create($attributes);
    }

    public function findActiveInvitationByTokenHash(string $tokenHash): ?AdminInvitation
    {
        return AdminInvitation::query()
            ->where('token_hash', $tokenHash)
            ->whereNull('accepted_at')
            ->whereNull('revoked_at')
            ->where('expires_at', '>', now())
            ->first();
    }

    public function findInvitationForUpdate(int $id): ?AdminInvitation
    {
        return AdminInvitation::query()->whereKey($id)->lockForUpdate()->first();
    }

    public function createStaffUser(array $attributes): User
    {
        return User::query()->create($attributes);
    }
}
