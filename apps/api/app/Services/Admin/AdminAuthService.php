<?php

namespace App\Services\Admin;

use App\Contracts\Repositories\AdminAuthRepositoryInterface;
use App\Contracts\Services\AdminAuthServiceInterface;
use App\Models\User;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

class AdminAuthService implements AdminAuthServiceInterface
{
    public function __construct(
        private readonly AdminAuthRepositoryInterface $repository,
    ) {
    }

    public function login(array $credentials): ?array
    {
        $authenticated = DB::transaction(function () use ($credentials): ?array {
            $user = $this->repository->findByEmailForUpdate($credentials['email']);

            if (! $user || ! Hash::check($credentials['password'], $user->password) || ! ExplicitPermission::allows($user, Permissions::ADMIN_ACCESS) || (int) $user->status !== 1 || (int) $user->is_banned === 1) {
                return null;
            }

            $token = $user->createToken('ott-admin-ui', ['admin'], now()->addHours(8));

            return ['user' => $user, 'token' => $token->plainTextToken];
        });

        if (! $authenticated) {
            return null;
        }

        return [
            'token' => $authenticated['token'],
            'user' => $this->userPayload($authenticated['user']),
        ];
    }

    public function me(User $user): array
    {
        return $this->userPayload($user);
    }

    public function logout(User $user): void
    {
        $user->currentAccessToken()?->delete();
    }

    public function dashboard(): array
    {
        return $this->repository->dashboardStats();
    }

    private function userPayload(User $user): array
    {
        $roles = $user->roles()->where('roles.is_active', true)->where('roles.is_admin_role', true)->get();
        $permissions = $user->getDirectPermissions()->pluck('name')
            ->merge($roles->load('permissions')->flatMap(fn ($role) => $role->permissions->pluck('name')))
            ->unique()->sort()->values();

        return [
            'id' => $user->id,
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->email,
            'email' => $user->email,
            'role' => $roles->first()?->name,
            'roles' => $roles->pluck('name')->values(),
            'permissions' => $permissions,
        ];
    }
}
