<?php

declare(strict_types=1);

namespace Database\Seeders\Demo;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\LocalAdminBootstrapSeeder;
use Database\Seeders\RbacFoundationSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;

final class DemoOrganizationSeeder
{
    public function run(DemoContext $ctx): void
    {
        (new RbacFoundationSeeder())->run();
        (new LocalAdminBootstrapSeeder())->run();

        $now = $ctx->asOfUtc->toDateTimeString();
        $admin = User::query()->where('email', 'admin@swann.com')->firstOrFail();
        $ctx->entities['admin'] = $admin;

        // 1. 12 Enterprise Departments
        $departments = [
            'executive' => 'Executive Management',
            'content' => 'Content Management',
            'editorial' => 'Editorial and Islamic Content Review',
            'media' => 'Media Processing',
            'acquisition' => 'Content Acquisition and Licensing',
            'finance' => 'Finance and Accounting',
            'support' => 'Customer Support',
            'marketing' => 'Marketing',
            'advertising' => 'Advertising',
            'streaming' => 'Streaming and Infrastructure',
            'security' => 'Security and Compliance',
            'commercial' => 'Partner and Commercial Management',
        ];
        $deptIds = [];
        foreach ($departments as $slug => $name) {
            $existing = DB::table('admin_departments')->where('slug', $slug)->value('id');
            $id = $existing ?: $ctx->deterministicUuid("dept:{$slug}");
            DB::table('admin_departments')->updateOrInsert(
                ['slug' => $slug],
                [
                    'id' => $id,
                    'name' => $name,
                    'description' => "{$name} department.",
                    'is_active' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]
            );
            $deptIds[$slug] = $id;
            if (! $existing) {
                $ctx->track('admin_departments', $id, 'org');
            }
        }
        $ctx->entities['departments'] = $deptIds;

        // 2. Named Representative Staff Accounts (preserving maker-checker separation)
        $availableRoles = Role::query()->where('guard_name', 'web')->pluck('id', 'name')->all();
        $fallbackRole = array_key_exists('content_manager', $availableRoles) ? 'content_manager' : array_key_first($availableRoles);

        $namedStaff = [
            'content_manager' => ['demo.content.manager@example.test', 'Tariq', 'Mahmud', 'content', 'content_manager'],
            'content_reviewer' => ['demo.content.reviewer@example.test', 'Salma', 'Akter', 'editorial', 'content_manager'],
            'finance_maker' => ['demo.finance.maker@example.test', 'Kamrul', 'Hasan', 'finance', 'finance_manager'],
            'finance_checker' => ['demo.finance.checker@example.test', 'Nadia', 'Karim', 'finance', 'finance_manager'],
            'support_agent' => ['demo.support.agent@example.test', 'Farhan', 'Sadiq', 'support', 'support_agent'],
            'security_lead' => ['demo.security.lead@example.test', 'Zahir', 'Uddin', 'security', 'security_admin'],
            'marketing_lead' => ['demo.marketing.lead@example.test', 'Mim', 'Chowdhury', 'marketing', 'marketing_manager'],
            'ops_lead' => ['demo.ops.lead@example.test', 'Arif', 'Hossain', 'streaming', 'operations_manager'],
            'commercial_lead' => ['demo.commercial.lead@example.test', 'Sadia', 'Rahman', 'commercial', 'finance_manager'],
            'media_operator' => ['demo.media.operator@example.test', 'Imran', 'Kabir', 'media', 'content_manager'],
        ];

        $staffUsers = [];
        foreach ($namedStaff as $key => [$email, $first, $last, $deptSlug, $desiredRole]) {
            $roleName = array_key_exists($desiredRole, $availableRoles) ? $desiredRole : $fallbackRole;
            $user = $this->upsertStaffUser($ctx, $email, $first, $last, $roleName, $deptIds[$deptSlug]);
            $staffUsers[$key] = $user;
        }

        // Additional synthetic staff up to profile target
        $targetStaff = $ctx->profileConfig()['staff'];
        $deptSlugs = array_keys($deptIds);
        for ($i = count($namedStaff) + 1; $i <= $targetStaff; $i++) {
            $email = sprintf('demo.staff.%03d@example.test', $i);
            $deptSlug = $deptSlugs[$i % count($deptSlugs)];
            $user = $this->upsertStaffUser(
                $ctx,
                $email,
                $ctx->faker->firstName(),
                $ctx->faker->lastName(),
                $fallbackRole,
                $deptIds[$deptSlug]
            );
            $staffUsers["staff_{$i}"] = $user;
        }
        $ctx->entities['staff'] = $staffUsers;

        // 3. Temporary Permissions (Active, Expired, Revoked) & Delegations
        $tempGrants = [
            ['active', $staffUsers['support_agent']->getKey(), 'support.tickets.manage', 'support', $ctx->asOfUtc->copy()->addDays(7), null],
            ['expired', $staffUsers['media_operator']->getKey(), 'media.manage', 'media', $ctx->asOfUtc->copy()->subDays(5), null],
            ['revoked', $staffUsers['marketing_lead']->getKey(), 'analytics.export', 'marketing', $ctx->asOfUtc->copy()->addDays(3), $ctx->asOfUtc->copy()->subDay()],
        ];
        foreach ($tempGrants as [$status, $granteeId, $perm, $deptScope, $expiresAt, $revokedAt]) {
            $id = $ctx->deterministicUuid("temp-perm:{$status}:{$granteeId}:{$perm}");
            DB::table('admin_temporary_permissions')->updateOrInsert(
                ['id' => $id],
                [
                    'grantee_id' => $granteeId,
                    'permission' => $perm,
                    'department_scope' => $deptScope,
                    'expires_at' => $expiresAt->toDateTimeString(),
                    'reason' => "Demo {$status} temporary permission fixture.",
                    'status' => $status,
                    'requested_by' => $admin->getKey(),
                    'approved_by' => $staffUsers['security_lead']->getKey(),
                    'approved_at' => $ctx->asOfUtc->copy()->subDays(10)->toDateTimeString(),
                    'revoked_at' => $revokedAt?->toDateTimeString(),
                    'created_at' => $ctx->asOfUtc->copy()->subDays(10)->toDateTimeString(),
                    'updated_at' => $now,
                ]
            );
            $ctx->track('admin_temporary_permissions', $id, 'governance');
        }

        // Approval delegation
        $delId = $ctx->deterministicUuid('delegation:finance');
        DB::table('admin_approval_delegations')->updateOrInsert(
            ['id' => $delId],
            [
                'delegator_id' => $staffUsers['finance_checker']->getKey(),
                'delegate_id' => $staffUsers['commercial_lead']->getKey(),
                'domain' => 'finance',
                'starts_at' => $ctx->asOfUtc->copy()->subDays(2)->toDateTimeString(),
                'expires_at' => $ctx->asOfUtc->copy()->addDays(5)->toDateTimeString(),
                'reason' => 'Scheduled leave delegation.',
                'status' => 'active',
                'created_at' => $ctx->asOfUtc->copy()->subDays(2)->toDateTimeString(),
                'updated_at' => $now,
            ]
        );
        $ctx->track('admin_approval_delegations', $delId, 'governance');

        // Access review campaign & items
        $campId = $ctx->deterministicUuid('access-review:q4');
        DB::table('admin_access_review_campaigns')->updateOrInsert(
            ['id' => $campId],
            [
                'name' => 'Q4 Staff Access Review (Demo)',
                'due_at' => $ctx->asOfUtc->copy()->addDays(14)->toDateTimeString(),
                'status' => 'in_progress',
                'created_by' => $staffUsers['security_lead']->getKey(),
                'created_at' => $ctx->asOfUtc->copy()->subDays(7)->toDateTimeString(),
                'updated_at' => $now,
            ]
        );
        $ctx->track('admin_access_review_campaigns', $campId, 'governance');

        foreach (['content_manager', 'finance_maker', 'support_agent'] as $idx => $sKey) {
            $itemId = $ctx->deterministicUuid("access-review-item:{$sKey}");
            DB::table('admin_access_review_campaign_items')->updateOrInsert(
                ['id' => $itemId],
                [
                    'campaign_id' => $campId,
                    'subject_staff_id' => $staffUsers[$sKey]->getKey(),
                    'reviewer_staff_id' => $staffUsers['security_lead']->getKey(),
                    'status' => $idx === 0 ? 'completed' : 'pending',
                    'completed_at' => $idx === 0 ? $ctx->asOfUtc->copy()->subDays(2)->toDateTimeString() : null,
                    'created_at' => $ctx->asOfUtc->copy()->subDays(7)->toDateTimeString(),
                    'updated_at' => $now,
                ]
            );
            $ctx->track('admin_access_review_campaign_items', $itemId, 'governance');
        }
    }

    private function upsertStaffUser(DemoContext $ctx, string $email, string $first, string $last, ?string $roleName, string $deptId): User
    {
        $user = User::withTrashed()->where('email', $email)->first();
        if (! $user) {
            $user = User::query()->create([
                'username' => 'local-demo:'.$email,
                'first_name' => $first,
                'last_name' => $last,
                'email' => $email,
                'password' => Hash::make($ctx->password),
                'user_type' => 'admin',
                'status' => 1,
                'is_banned' => 0,
                'email_verified_at' => $ctx->asOfUtc->copy()->subDays(90),
            ]);
            $ctx->track('users', $user->getKey(), 'staff');
        }

        if ($roleName) {
            $role = Role::query()->where('name', $roleName)->where('guard_name', 'web')->first();
            if ($role) {
                $user->roles()->syncWithoutDetaching([$role->getKey()]);
            }
        }

        DB::table('admin_department_staff')->updateOrInsert(
            ['department_id' => $deptId, 'user_id' => $user->getKey()],
            ['created_at' => $ctx->asOfUtc->toDateTimeString()]
        );

        return $user;
    }
}
