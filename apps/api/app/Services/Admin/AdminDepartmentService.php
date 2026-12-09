<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminDepartmentService
{
    public function index(User $actor, array $filters): array
    {
        $this->authorizeView($actor);
        $query = $this->departmentQuery();
        if (isset($filters['search'])) {
            $term = '%'.addcslashes($filters['search'], '%_\\').'%';
            $query->where(fn ($departments) => $departments->where('departments.name', 'like', $term)->orWhere('departments.slug', 'like', $term));
        }
        if (isset($filters['active'])) $query->where('departments.is_active', $filters['active']);
        $page = $query->orderBy('departments.name')->paginate($filters['per_page'] ?? 25);

        return [
            'data' => collect($page->items())->map(fn (object $department): array => $this->payload($department))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }

    public function show(User $actor, string $id): array
    {
        abort_unless(ExplicitPermission::allowsForDepartment($actor, Permissions::ADMIN_DEPARTMENTS_VIEW, $id), 403);
        $department = $this->departmentQuery()->where('departments.id', $id)->first();
        abort_unless($department !== null, 404);
        return $this->payload($department, true);
    }

    public function staffOptions(User $actor, ?string $search): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_DEPARTMENTS_MANAGE), 403);
        $query = User::query()->where('users.status', 1)->where('users.is_banned', 0)
            ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true));
        if ($search !== null && trim($search) !== '') {
            $term = '%'.addcslashes(trim($search), '%_\\').'%';
            $query->where(fn ($users) => $users->where('users.email', 'like', $term)
                ->orWhere('users.first_name', 'like', $term)->orWhere('users.last_name', 'like', $term));
        }

        return ['data' => $query->orderBy('users.first_name')->limit(50)->get(['users.id', 'users.first_name', 'users.last_name', 'users.email'])
            ->map(fn (User $user): array => ['id' => (int) $user->getKey(), 'name' => $this->staffName($user), 'email' => $user->email])->all()];
    }

    public function create(User $actor, array $data, AdminAuditLogger $audit): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_DEPARTMENTS_MANAGE), 403);
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $data, $audit, $id): void {
            $values = $this->validatedValues($data, $id);
            DB::table('admin_departments')->insert($values + ['id' => $id, 'created_at' => now('UTC'), 'updated_at' => now('UTC')]);
            $this->syncStaff($id, $data['staff_ids'] ?? []);
            $audit->record($actor, 'admin.department.created', 'admin_department', $id, null, $this->auditValues($values, $data['staff_ids'] ?? [], $data['reason']));
        }, 3);

        return $this->show($actor, $id);
    }

    public function update(User $actor, string $id, array $data, AdminAuditLogger $audit): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_DEPARTMENTS_MANAGE), 403);
        DB::transaction(function () use ($actor, $id, $data, $audit): void {
            $department = DB::table('admin_departments')->where('id', $id)->lockForUpdate()->first();
            abort_unless($department !== null, 404);
            $before = ['name' => $department->name, 'slug' => $department->slug, 'description' => $department->description, 'parent_id' => $department->parent_id, 'is_active' => (bool) $department->is_active,
                'staff_ids' => DB::table('admin_department_staff')->where('department_id', $id)->orderBy('user_id')->pluck('user_id')->map(fn ($value): int => (int) $value)->all()];
            $values = $this->validatedValues($data, $id, $department);
            if (! $values['is_active']) {
                abort_if(DB::table('admin_departments')->where('parent_id', $id)->where('is_active', true)->exists(), 409, 'Deactivate active child departments before this department.');
            }
            DB::table('admin_departments')->where('id', $id)->update($values + ['updated_at' => now('UTC')]);
            if (array_key_exists('staff_ids', $data)) $this->syncStaff($id, $data['staff_ids'] ?? [], $id);
            $after = array_merge($values, ['staff_ids' => $data['staff_ids'] ?? $before['staff_ids'], 'reason' => $data['reason']]);
            $audit->record($actor, 'admin.department.updated', 'admin_department', $id, $before, $after);
        }, 3);

        return $this->show($actor, $id);
    }

    private function departmentQuery()
    {
        return DB::table('admin_departments as departments')
            ->leftJoin('admin_departments as parents', 'parents.id', '=', 'departments.parent_id')
            ->select(['departments.*', 'parents.name as parent_name'])
            ->selectSub(DB::table('admin_department_staff')->selectRaw('count(*)')->whereColumn('department_id', 'departments.id'), 'staff_count');
    }

    private function payload(object $department, bool $withStaff = false): array
    {
        $payload = [
            'id' => (string) $department->id, 'name' => $department->name, 'slug' => $department->slug,
            'description' => $department->description, 'parent_id' => $department->parent_id,
            'parent_name' => $department->parent_name, 'is_active' => (bool) $department->is_active,
            'staff_count' => (int) $department->staff_count,
            'created_at' => $department->created_at, 'updated_at' => $department->updated_at,
        ];
        if ($withStaff) {
            $payload['staff'] = DB::table('admin_department_staff as membership')->join('users', 'users.id', '=', 'membership.user_id')
                ->where('membership.department_id', $department->id)->orderBy('users.first_name')
                ->get(['users.id', 'users.first_name', 'users.last_name', 'users.email'])
                ->map(fn (object $user): array => ['id' => (int) $user->id, 'name' => $this->staffName($user), 'email' => $user->email])->all();
        }
        return $payload;
    }

    private function validatedValues(array $data, string $id, ?object $current = null): array
    {
        $name = trim($data['name'] ?? $current?->name ?? '');
        $slug = Str::slug(trim($data['slug'] ?? $name));
        abort_if($slug === '', 422, 'Department slug must contain letters or numbers.');
        $duplicate = DB::table('admin_departments')->where('slug', $slug)->where('id', '!=', $id)->exists();
        abort_if($duplicate, 422, 'That department slug is already in use.');

        $parentId = array_key_exists('parent_id', $data) ? $data['parent_id'] : ($current?->parent_id);
        $isActive = array_key_exists('is_active', $data) ? (bool) $data['is_active'] : (bool) ($current?->is_active ?? true);
        $parentChanged = $current === null || $parentId !== $current->parent_id;
        $activating = $isActive && ! (bool) ($current?->is_active ?? false);
        if ($parentId !== null && ($parentChanged || $activating)) $this->assertParent($id, (string) $parentId);

        return [
            'name' => $name, 'slug' => $slug,
            'description' => array_key_exists('description', $data) ? (isset($data['description']) ? trim($data['description']) : null) : ($current?->description),
            'parent_id' => $parentId,
            'is_active' => $isActive,
        ];
    }

    private function assertParent(string $departmentId, string $parentId): void
    {
        $rows = DB::table('admin_departments')->lockForUpdate()->get(['id', 'parent_id', 'is_active'])->keyBy('id');
        $parent = $rows->get($parentId);
        abort_unless($parent !== null && (bool) $parent->is_active, 422, 'Choose an active parent department.');
        $visited = [];
        $cursor = $parentId;
        while ($cursor !== null) {
            abort_if($cursor === $departmentId, 422, 'A department cannot be its own parent or descendant.');
            abort_if(isset($visited[$cursor]), 409, 'Existing department hierarchy contains a cycle and needs reconciliation.');
            $visited[$cursor] = true;
            $cursor = $rows->get($cursor)?->parent_id;
        }
    }

    private function syncStaff(string $departmentId, array $staffIds, ?string $existingDepartmentId = null): void
    {
        $ids = array_values(array_unique(array_map('intval', $staffIds)));
        $existingIds = $existingDepartmentId === null
            ? []
            : DB::table('admin_department_staff')->where('department_id', $existingDepartmentId)->whereIn('user_id', $ids)->pluck('user_id')->map(fn ($value): int => (int) $value)->all();
        $newIds = array_values(array_diff($ids, $existingIds));
        if ($newIds !== []) {
            $count = User::query()->whereIn('users.id', $newIds)->where('users.status', 1)->where('users.is_banned', 0)
                ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true))
                ->lockForUpdate()->count();
            abort_unless($count === count($newIds), 422, 'New department members must be active administrative staff.');
        }
        DB::table('admin_department_staff')->where('department_id', $departmentId)->delete();
        if ($ids !== []) {
            $now = now('UTC');
            DB::table('admin_department_staff')->insert(array_map(fn (int $userId): array => ['department_id' => $departmentId, 'user_id' => $userId, 'created_at' => $now], $ids));
        }
    }

    private function auditValues(array $values, array $staffIds, string $reason): array
    {
        return array_merge($values, ['staff_ids' => array_values(array_unique(array_map('intval', $staffIds))), 'reason' => $reason]);
    }

    private function staffName(object $user): string
    {
        return trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: (string) ($user->email ?? 'Administrative user');
    }

    private function authorizeView(User $actor): void
    {
        abort_unless(
            ExplicitPermission::allows($actor, Permissions::ADMIN_DEPARTMENTS_VIEW)
                || ExplicitPermission::allows($actor, Permissions::ADMIN_DEPARTMENTS_MANAGE),
            403,
        );
    }
}
