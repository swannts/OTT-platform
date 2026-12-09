<?php

namespace App\Services\Rbac;

use App\Contracts\Repositories\AdminInvitationRepositoryInterface;
use App\Contracts\Services\AdminInvitationServiceInterface;
use App\Mail\AdminStaffInvitationMail;
use App\Models\AdminInvitation;
use App\Models\Role;
use App\Models\User;
use App\Policies\AdminRolePolicy;
use App\Support\Operations\OperationsEventLogger;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

class AdminInvitationService implements AdminInvitationServiceInterface
{
    public function __construct(
        private readonly AdminInvitationRepositoryInterface $repository,
        private readonly AdminRolePolicy $rolePolicy,
        private readonly AdminAuditLogger $audit,
        private readonly OperationsEventLogger $operationsLogger,
    ) {
    }

    public function store(User $actor, array $data): array
    {
        $email = mb_strtolower($data['email']);
        abort_if($this->repository->emailExists($email), 409, 'This email already has an account.');

        $roles = $this->repository->getActiveAdminRolesByName($data['role_names']);
        abort_if($roles->count() !== count($data['role_names']), 422, 'One or more selected roles are unavailable.');
        foreach ($roles as $role) {
            abort_unless($this->rolePolicy->assign($actor, $role), 403);
        }

        if ($roles->contains(static fn (Role $role): bool => $role->name === 'super-admin')) {
            abort_unless(isset($data['current_password']) && Hash::check($data['current_password'], $actor->password), 403, 'Re-enter your password to invite a Super Admin.');
        }

        $token = Str::random(64);
        $invitation = DB::transaction(function () use ($email, $roles, $token, $actor): AdminInvitation {
            $this->repository->revokePendingInvitationsForEmail($email);

            $invitation = $this->repository->createInvitation([
                'email' => $email,
                'token_hash' => hash('sha256', $token),
                'role_names' => $roles->pluck('name')->values()->all(),
                'invited_by' => $actor->getKey(),
                'expires_at' => now()->addHours(48),
            ]);
            $this->audit->record($actor, 'staff.invitation.created', AdminInvitation::class, $invitation->getKey(), null, [
                'email' => $this->maskedEmail($email),
                'role_names' => $invitation->role_names,
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ]);

            return $invitation;
        });

        $adminUiUrl = rtrim((string) config('services.admin_ui.url'), '/');
        if ($adminUiUrl === '') {
            $invitation->forceFill(['revoked_at' => now()])->save();
            abort(503, 'Staff invitation delivery is not configured.');
        }

        $invitationUrl = $adminUiUrl.'/admin/invitations/accept?token='.urlencode($token);
        try {
            Mail::to($email)->send(new AdminStaffInvitationMail($invitationUrl));
        } catch (\Throwable $exception) {
            $invitation->forceFill(['revoked_at' => now()])->save();
            $this->audit->record($actor, 'staff.invitation.delivery_failed', AdminInvitation::class, $invitation->getKey(), null, ['email' => $this->maskedEmail($email)], 'failure');
            Log::warning('Administrative invitation delivery failed.', ['exception' => $exception::class]);
            $this->operationsLogger->record('admin.invitation.delivery_failed');

            return ['delivery_failed' => true];
        }

        return [
            'delivery_failed' => false,
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ];
    }

    public function accept(array $data): array
    {
        $invitation = $this->repository->findActiveInvitationByTokenHash(hash('sha256', $data['token']));
        abort_unless($invitation, 422, 'This invitation is invalid or expired.');

        $user = DB::transaction(function () use ($data, $invitation): User {
            $lockedInvitation = $this->repository->findInvitationForUpdate($invitation->getKey());
            abort_unless($lockedInvitation && ! $lockedInvitation->accepted_at && ! $lockedInvitation->revoked_at && $lockedInvitation->expires_at->isFuture(), 422, 'This invitation is invalid or expired.');
            abort_if($this->repository->emailExists($lockedInvitation->email), 409, 'This email already has an account.');

            $roles = $this->repository->getActiveAdminRolesByName($lockedInvitation->role_names, true);
            abort_if($roles->count() !== count($lockedInvitation->role_names), 422, 'A role in this invitation is no longer available. Request a new invitation.');

            $user = $this->repository->createStaffUser([
                'first_name' => $data['first_name'],
                'last_name' => $data['last_name'] ?? null,
                'username' => $lockedInvitation->email,
                'email' => $lockedInvitation->email,
                'password' => Hash::make($data['password']),
                'user_type' => 'admin',
                'status' => 1,
                'is_banned' => 0,
            ]);
            $user->syncRoles($roles);
            $lockedInvitation->forceFill(['accepted_at' => now()])->save();
            $this->audit->record($user, 'staff.invitation.accepted', User::class, $user->getKey(), null, ['role_names' => $roles->pluck('name')->all()]);

            return $user;
        });

        return ['user_id' => $user->getKey()];
    }

    private function maskedEmail(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', $email, 2), 2, '');

        return ($local === '' ? '' : mb_substr($local, 0, 1).'***').'@'.$domain;
    }
}
