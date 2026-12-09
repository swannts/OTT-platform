<?php

namespace App\Services\Admin;

use App\Contracts\Services\AdminTaskServiceInterface;
use App\Models\User;
use App\Notifications\AdminTaskActivityNotification;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminTaskService implements AdminTaskServiceInterface
{
    public function index(User $actor, array $filters): array
    {
        abort_unless($this->canViewTasks($actor), 403);
        $scope = $filters['scope'] ?? 'assigned';
        $canAssign = ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN);
        abort_if($scope === 'all' && ! $canAssign, 403);

        $query = DB::table('admin_tasks as tasks')
            ->leftJoin('users as assignees', 'assignees.id', '=', 'tasks.assigned_to')
            ->leftJoin('admin_departments as departments', 'departments.id', '=', 'tasks.department_id')
            ->select([
                'tasks.id', 'tasks.title', 'tasks.description', 'tasks.status', 'tasks.priority',
                'tasks.due_at', 'tasks.completed_at', 'tasks.created_by', 'tasks.assigned_to',
                'tasks.department_id', 'departments.name as department_name',
                'tasks.reminder_at', 'tasks.reminder_sent_at', 'tasks.created_at', 'tasks.updated_at', 'assignees.first_name as assignee_first_name',
                'assignees.last_name as assignee_last_name',
            ]);

        if ($scope === 'assigned') $query->where('tasks.assigned_to', $actor->getKey());
        elseif ($scope === 'created') $query->where('tasks.created_by', $actor->getKey());
        elseif ($scope === 'department') {
            if (! $canAssign) {
                $query->whereIn('tasks.department_id', DB::table('admin_department_staff as membership')
                    ->join('admin_departments as member_departments', 'member_departments.id', '=', 'membership.department_id')
                    ->where('membership.user_id', $actor->getKey())->where('member_departments.is_active', true)
                    ->select('membership.department_id'));
            }
            $query->whereNotNull('tasks.department_id');
        }
        elseif (! $canAssign) $query->where(fn ($q) => $q->where('tasks.assigned_to', $actor->getKey())->orWhere('tasks.created_by', $actor->getKey()));

        if (isset($filters['status'])) $query->where('tasks.status', $filters['status']);
        if (isset($filters['priority'])) $query->where('tasks.priority', $filters['priority']);
        if (($filters['deadline'] ?? null) === 'overdue') {
            $query->whereIn('tasks.status', ['open', 'in_progress'])
                ->whereNotNull('tasks.due_at')->where('tasks.due_at', '<', now('UTC'));
        } elseif (($filters['deadline'] ?? null) === 'upcoming') {
            $query->whereIn('tasks.status', ['open', 'in_progress'])
                ->whereNotNull('tasks.due_at')->where('tasks.due_at', '>=', now('UTC'));
        }
        if (isset($filters['search'])) {
            $term = addcslashes($filters['search'], '%_\\').'%';
            $query->where('tasks.title', 'like', $term);
        }

        $tasks = $query->orderByRaw("CASE tasks.status WHEN 'open' THEN 0 WHEN 'in_progress' THEN 1 ELSE 2 END")
            ->orderByRaw("CASE tasks.priority WHEN 'urgent' THEN 0 WHEN 'high' THEN 1 WHEN 'normal' THEN 2 ELSE 3 END")
            ->orderByRaw('tasks.due_at IS NULL')
            ->orderBy('tasks.due_at')
            ->orderByDesc('tasks.created_at')
            ->paginate($filters['per_page'] ?? 25);

        return [
            'data' => collect($tasks->items())->map(fn (object $task): array => $this->taskPayload($task))->values(),
            'meta' => ['current_page' => $tasks->currentPage(), 'last_page' => $tasks->lastPage(), 'per_page' => $tasks->perPage(), 'total' => $tasks->total()],
        ];
    }

    /** @return list<array{id:string,name:string,slug:string}> */
    public function departments(User $actor): array
    {
        abort_unless($this->canViewTasks($actor), 403);
        $query = DB::table('admin_departments')->where('is_active', true);
        if (! ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN)) {
            $query->whereIn('id', DB::table('admin_department_staff')->select('department_id')->where('user_id', $actor->getKey()));
        }

        return $query->orderBy('name')->get(['id', 'name', 'slug'])
            ->map(fn (object $department): array => ['id' => (string) $department->id, 'name' => $department->name, 'slug' => $department->slug])->all();
    }

    public function recurringIndex(User $actor): array
    {
        abort_unless($this->canViewTasks($actor), 403);
        $query = DB::table('admin_recurring_tasks as schedules')
            ->leftJoin('users as assignees', 'assignees.id', '=', 'schedules.assigned_to')
            ->select([
                'schedules.id', 'schedules.title', 'schedules.cadence', 'schedules.priority',
                'schedules.assigned_to', 'schedules.next_run_at', 'schedules.last_spawned_for',
                'schedules.is_active', 'schedules.created_by', 'schedules.created_at',
                'assignees.first_name as assignee_first_name', 'assignees.last_name as assignee_last_name',
                'assignees.email as assignee_email',
            ]);
        if (! ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN)) {
            $query->where(fn ($q) => $q->where('schedules.created_by', $actor->getKey())
                ->orWhere('schedules.assigned_to', $actor->getKey()));
        }

        return $query->orderBy('schedules.is_active', 'desc')->orderBy('schedules.next_run_at')->limit(100)
            ->get()->map(fn (object $row): array => [
                'id' => (string) $row->id,
                'title' => $row->title,
                'cadence' => $row->cadence,
                'priority' => $row->priority,
                'assigned_to' => $row->assigned_to === null ? null : (int) $row->assigned_to,
                'assignee' => $row->assigned_to === null ? null : $this->userName($row->assignee_first_name, $row->assignee_last_name, $row->assignee_email),
                'next_run_at' => $row->next_run_at,
                'last_spawned_for' => $row->last_spawned_for,
                'is_active' => (bool) $row->is_active,
                'created_by' => (int) $row->created_by,
                'created_at' => $row->created_at,
            ])->all();
    }

    public function createRecurring(User $actor, array $data, AdminAuditLogger $audit): array
    {
        abort_unless($this->canViewTasks($actor), 403);
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_CREATE), 403);
        $assigneeId = isset($data['assigned_to']) ? (int) $data['assigned_to'] : (int) $actor->getKey();
        if ($assigneeId !== (int) $actor->getKey()) abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN), 403);
        $this->assertActiveStaff($assigneeId);

        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $assigneeId, $data, $audit, $id): void {
            if ($assigneeId !== (int) $actor->getKey()) {
                User::query()->whereKey($assigneeId)->lockForUpdate()->first();
                $this->assertActiveStaff($assigneeId);
            }
            $now = now('UTC');
            $values = [
                'title' => trim($data['title']),
                'cadence' => $data['cadence'],
                'priority' => $data['priority'],
                'assigned_to' => $assigneeId,
                'next_run_at' => Carbon::parse($data['next_run_at'])->utc()->toDateTimeString(),
                'is_active' => true,
                'created_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            DB::table('admin_recurring_tasks')->insert(['id' => $id] + $values);
            $audit->record($actor, 'admin.recurring_task.created', 'admin_recurring_task', $id, null, $values);
        }, 3);

        return collect($this->recurringIndex($actor))->firstWhere('id', $id) ?? [];
    }

    public function setRecurringActive(User $actor, string $scheduleId, bool $active, AdminAuditLogger $audit): array
    {
        abort_unless($this->canViewTasks($actor), 403);
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN)
            || ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_CREATE), 403);

        DB::transaction(function () use ($actor, $scheduleId, $active, $audit): void {
            $schedule = DB::table('admin_recurring_tasks')->where('id', $scheduleId)->lockForUpdate()->first();
            abort_unless($schedule !== null, 404);
            $canManageAll = ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN);
            abort_unless($canManageAll || ((int) $schedule->created_by === (int) $actor->getKey()
                && ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_CREATE)), 403);
            if ((bool) $schedule->is_active === $active) return;

            DB::table('admin_recurring_tasks')->where('id', $scheduleId)->update([
                'is_active' => $active,
                'updated_at' => now('UTC'),
            ]);
            $audit->record($actor, $active ? 'admin.recurring_task.resumed' : 'admin.recurring_task.paused', 'admin_recurring_task', $scheduleId,
                ['is_active' => (bool) $schedule->is_active], ['is_active' => $active]);
        }, 3);

        return collect($this->recurringIndex($actor))->firstWhere('id', $scheduleId) ?? [];
    }

    public function assignees(User $actor, ?string $search): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN), 403);
        $query = User::query()->where('status', 1)->where('is_banned', 0)
            ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true));
        if ($search !== null && trim($search) !== '') {
            $term = '%'.addcslashes(trim($search), '%_\\').'%';
            $query->where(fn ($users) => $users->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)->orWhere('email', 'like', $term));
        }

        return $query->orderBy('first_name')->limit(50)->get(['id', 'first_name', 'last_name', 'email'])
            ->map(fn (User $user): array => ['id' => $user->id, 'name' => $this->userName($user->first_name, $user->last_name, $user->email)])->all();
    }

    public function show(User $actor, string $taskId): array
    {
        $task = $this->visibleTaskQuery($actor)->where('tasks.id', $taskId)->first();
        abort_unless($task !== null, 404);

        $payload = $this->taskPayload($task);
        $payload['comments'] = DB::table('admin_task_comments as comments')
            ->join('users', 'users.id', '=', 'comments.author_id')
            ->where('comments.task_id', $taskId)->orderByDesc('comments.created_at')
            ->limit(200)->get(['comments.id', 'comments.body', 'comments.created_at', 'users.first_name', 'users.last_name', 'users.email'])
            ->reverse()->values()
            ->map(fn (object $comment): array => [
                'id' => $comment->id,
                'body' => $comment->body,
                'author' => $this->userName($comment->first_name, $comment->last_name, $comment->email),
                'created_at' => $comment->created_at,
            ])->all();
        $payload['events'] = DB::table('admin_task_events as events')
            ->join('users', 'users.id', '=', 'events.actor_id')
            ->where('events.task_id', $taskId)->orderByDesc('events.created_at')->limit(200)
            ->get(['events.id', 'events.event_type', 'events.before_values', 'events.after_values', 'events.created_at', 'users.first_name', 'users.last_name', 'users.email'])
            ->map(fn (object $event): array => [
                'id' => $event->id,
                'event' => $event->event_type,
                'before' => $event->before_values ? json_decode($event->before_values, true) : null,
                'after' => $event->after_values ? json_decode($event->after_values, true) : null,
                'actor' => $this->userName($event->first_name, $event->last_name, $event->email),
                'created_at' => $event->created_at,
            ])->all();
        $payload['escalations'] = DB::table('admin_task_escalations as escalations')
            ->join('users', 'users.id', '=', 'escalations.recipient_id')
            ->join('users as assignees', 'assignees.id', '=', 'escalations.assigned_to')
            ->where('escalations.task_id', $taskId)->orderByDesc('escalations.created_at')
            ->limit(100)->get([
                'escalations.id', 'escalations.assigned_to', 'escalations.due_at', 'escalations.created_at',
                'users.first_name', 'users.last_name', 'users.email',
                'assignees.first_name as assignee_first_name', 'assignees.last_name as assignee_last_name', 'assignees.email as assignee_email',
            ])->map(fn (object $escalation): array => [
                'id' => $escalation->id,
                'assigned_to' => (int) $escalation->assigned_to,
                'assignee' => $this->userName($escalation->assignee_first_name, $escalation->assignee_last_name, $escalation->assignee_email),
                'recipient' => $this->userName($escalation->first_name, $escalation->last_name, $escalation->email),
                'due_at' => $escalation->due_at,
                'created_at' => $escalation->created_at,
            ])->all();

        return $payload;
    }

    public function create(User $actor, array $data, AdminAuditLogger $audit): array
    {
        abort_unless($this->canViewTasks($actor), 403);
        abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_CREATE), 403);
        $assigneeId = isset($data['assigned_to']) ? (int) $data['assigned_to'] : (int) $actor->getKey();
        if ($assigneeId !== (int) $actor->getKey()) abort_unless(ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN), 403);
        $this->assertActiveStaff($assigneeId);
        $departmentId = isset($data['department_id']) ? (string) $data['department_id'] : null;
        if ($departmentId !== null) $this->assertTaskDepartmentAccess($actor, $departmentId);
        $this->validateReminderAt($data['reminder_at'] ?? null);

        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $data, $assigneeId, $departmentId, $id, $audit): void {
            if ($departmentId !== null) $this->assertTaskDepartmentAccess($actor, $departmentId, true);
            $now = now('UTC');
            DB::table('admin_tasks')->insert([
                'id' => $id,
                'title' => trim($data['title']),
                'description' => isset($data['description']) ? trim($data['description']) : null,
                'status' => 'open',
                'priority' => $data['priority'] ?? 'normal',
                'due_at' => $data['due_at'] ?? null,
                'reminder_at' => $data['reminder_at'] ?? null,
                'reminder_sent_at' => null,
                'created_by' => $actor->getKey(),
                'assigned_to' => $assigneeId,
                'department_id' => $departmentId,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $createdValues = ['status' => 'open', 'assigned_to' => $assigneeId, 'department_id' => $departmentId, 'reminder_at' => $data['reminder_at'] ?? null];
            $this->event($id, $actor, 'created', null, $createdValues);
            $audit->record($actor, 'admin.task.created', 'admin_task', $id, null, $createdValues);
            if ($assigneeId !== (int) $actor->getKey()) {
                $this->notifyParticipant($assigneeId, $actor, $id, 'A task was assigned to you', 'An administrator assigned a task to you.');
            }
        }, 3);

        return $this->show($actor, $id);
    }

    /** Creates a source-linked task inside the caller's already claimed automation transaction. */
    public function createFromAutomation(User $actor, User $assignee, string $title, string $description, array $source, AdminAuditLogger $audit): string
    {
        $this->assertActiveStaff((int) $assignee->getKey());
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $values = ['status' => 'open', 'priority' => 'high', 'assigned_to' => (int) $assignee->getKey(), 'automation_source' => $source];

        DB::table('admin_tasks')->insert([
            'id' => $id,
            'title' => mb_substr($title, 0, 160),
            'description' => $description,
            'status' => 'open',
            'priority' => 'high',
            'created_by' => $actor->getKey(),
            'assigned_to' => $assignee->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->event($id, $actor, 'created', null, $values);
        $audit->record($actor, 'admin.task.automation_created', 'admin_task', $id, null, $values);
        $notificationTitle = isset($source['incident_id']) ? 'Operations incident follow-up task' : 'Support follow-up task';
        $assignee->notify(new AdminTaskActivityNotification($id, $notificationTitle, $title));

        return $id;
    }

    public function update(User $actor, string $taskId, array $data, AdminAuditLogger $audit): array
    {
        DB::transaction(function () use ($actor, $taskId, $data, $audit): void {
            $task = DB::table('admin_tasks')->where('id', $taskId)->lockForUpdate()->first();
            abort_unless($task !== null && $this->canAccess($actor, $task), 404);
            $isAssigner = ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN);
            $isCreator = (int) $task->created_by === (int) $actor->getKey();
            $isAssignee = (int) $task->assigned_to === (int) $actor->getKey();
            $isDepartmentMember = $task->department_id !== null && $this->isDepartmentMember($actor, (string) $task->department_id);
            $changes = [];

            foreach (['title', 'description', 'priority', 'due_at', 'reminder_at'] as $field) {
                if (! array_key_exists($field, $data)) continue;
                abort_unless($isAssigner || $isCreator, 403);
                $changes[$field] = $field === 'title' ? trim((string) $data[$field]) : ($field === 'description' && is_string($data[$field]) ? trim($data[$field]) : $data[$field]);
            }
            if (array_key_exists('department_id', $data)) {
                abort_unless($isAssigner || $isCreator, 403);
                $departmentId = $data['department_id'] === null ? null : (string) $data['department_id'];
                if ($departmentId !== null) $this->assertTaskDepartmentAccess($actor, $departmentId, true);
                $changes['department_id'] = $departmentId;
            }
            if (array_key_exists('reminder_at', $changes) && $changes['reminder_at'] !== $task->reminder_at) {
                if ($changes['reminder_at'] !== null && $changes['reminder_at'] !== '') {
                    $this->validateReminderAt($changes['reminder_at']);
                    $changes['reminder_sent_at'] = null;
                }
            }
            if (array_key_exists('assigned_to', $data)) {
                abort_unless($isAssigner, 403);
                $assigneeId = $data['assigned_to'] === null ? null : (int) $data['assigned_to'];
                if ($assigneeId !== null) $this->assertActiveStaff($assigneeId);
                $changes['assigned_to'] = $assigneeId;
            }
            if (isset($data['status']) && $data['status'] !== $task->status) {
                abort_unless($isAssigner || $isCreator || $isAssignee || $isDepartmentMember, 403);
                abort_if(in_array($task->status, ['completed', 'cancelled'], true) && $data['status'] !== 'open' && ! $isAssigner, 403, 'Only a task administrator can change a closed task.');
                $changes['status'] = $data['status'];
                $changes['completed_at'] = $data['status'] === 'completed' ? now('UTC') : null;
                if (in_array($data['status'], ['completed', 'cancelled'], true)) {
                    $changes['reminder_at'] = null;
                }
            }

            if ($changes === []) return;
            $before = ['status' => $task->status, 'priority' => $task->priority, 'due_at' => $task->due_at, 'reminder_at' => $task->reminder_at, 'assigned_to' => $task->assigned_to, 'department_id' => $task->department_id];
            $after = array_intersect_key($changes, array_flip(['status', 'priority', 'due_at', 'reminder_at', 'assigned_to', 'department_id']));
            $changedFields = array_keys($changes);
            $changes['updated_at'] = now('UTC');
            DB::table('admin_tasks')->where('id', $taskId)->update($changes);
            $this->event($taskId, $actor, 'updated', $before, $after ?: ['fields' => $changedFields]);
            $audit->record($actor, 'admin.task.updated', 'admin_task', $taskId, $before, $after ?: ['fields' => $changedFields]);

            if (array_key_exists('assigned_to', $changes) && $changes['assigned_to'] !== null && (int) $changes['assigned_to'] !== (int) $actor->getKey()) {
                $this->notifyParticipant((int) $changes['assigned_to'], $actor, $taskId, 'A task was assigned to you', 'An administrator assigned a task to you.');
            }
            if (isset($changes['status'])) {
                $updatedTask = (object) array_merge((array) $task, $changes);
                $this->notifyOtherParticipants($updatedTask, $actor, $taskId, 'Task status changed', 'A task participant updated a task status.');
            }
        }, 3);

        return $this->show($actor, $taskId);
    }

    /** Applies one bounded, all-or-nothing action to tasks the actor may already update. */
    public function bulkUpdate(User $actor, array $data, AdminAuditLogger $audit): array
    {
        abort_unless($this->canViewTasks($actor), 403);
        $isAssignment = array_key_exists('assigned_to', $data);
        $canAssign = ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN);
        abort_if($isAssignment && ! $canAssign, 403);

        $taskIds = array_values(array_unique($data['task_ids']));
        abort_if(count($taskIds) !== count($data['task_ids']), 422, 'Select each task only once.');
        $assigneeId = $isAssignment && $data['assigned_to'] !== null ? (int) $data['assigned_to'] : null;

        $updatedCount = 0;
        DB::transaction(function () use ($actor, $audit, $canAssign, $data, $isAssignment, $taskIds, $assigneeId, &$updatedCount): void {
            $updatedCount = 0;
            sort($taskIds, SORT_STRING);
            if ($isAssignment && $assigneeId !== null) {
                User::query()->whereKey($assigneeId)->lockForUpdate()->first();
                $this->assertActiveStaff($assigneeId);
            }
            $tasks = [];
            foreach ($taskIds as $taskId) {
                $task = DB::table('admin_tasks')->where('id', $taskId)->lockForUpdate()->first();
                abort_unless($task !== null && $this->canAccess($actor, $task), 404, 'One or more selected tasks are unavailable.');
                if (! $isAssignment) {
                    $isParticipant = (int) $task->created_by === (int) $actor->getKey()
                        || (int) $task->assigned_to === (int) $actor->getKey()
                        || ($task->department_id !== null && $this->isDepartmentMember($actor, (string) $task->department_id));
                    abort_unless($canAssign || $isParticipant, 403);
                    if (in_array($task->status, ['completed', 'cancelled'], true)
                        && $data['status'] !== 'open' && ! $canAssign) {
                        abort(403, 'Only a task administrator can change a closed task.');
                    }
                }
                $tasks[] = $task;
            }

            foreach ($tasks as $task) {
                $before = [
                    'status' => $task->status,
                    'assigned_to' => $task->assigned_to === null ? null : (int) $task->assigned_to,
                ];
                $after = $isAssignment
                    ? ['assigned_to' => $assigneeId]
                    : ['status' => $data['status']];
                if ($before === $after) continue;

                $changes = $isAssignment
                    ? ['assigned_to' => $assigneeId]
                    : [
                        'status' => $data['status'],
                        'completed_at' => $data['status'] === 'completed' ? now('UTC') : null,
                        'reminder_at' => in_array($data['status'], ['completed', 'cancelled'], true) ? null : $task->reminder_at,
                    ];
                $changes['updated_at'] = now('UTC');
                DB::table('admin_tasks')->where('id', $task->id)->update($changes);
                $updatedCount++;
                $eventAfter = $after + ['bulk' => true];
                $this->event((string) $task->id, $actor, 'bulk_updated', $before, $eventAfter);
                $audit->record($actor, 'admin.task.bulk_updated', 'admin_task', (string) $task->id, $before, $eventAfter);

                $updatedTask = (object) array_merge((array) $task, $changes);
                if ($isAssignment) {
                    if ($task->assigned_to !== null
                        && (int) $task->assigned_to !== $assigneeId
                        && (int) $task->assigned_to !== (int) $task->created_by) {
                        $this->notifyParticipant((int) $task->assigned_to, $actor, (string) $task->id, 'Task assignment changed', 'An administrator changed task assignment.');
                    }
                    $this->notifyOtherParticipants($updatedTask, $actor, (string) $task->id, 'Task assignment changed', 'An administrator changed task assignment.');
                } else {
                    $this->notifyOtherParticipants($updatedTask, $actor, (string) $task->id, 'Task status changed', 'An administrator updated task status.');
                }
            }
        }, 3);

        return ['updated' => $updatedCount, 'selected' => count($taskIds), 'task_ids' => $taskIds];
    }

    public function comment(User $actor, string $taskId, string $body, AdminAuditLogger $audit): array
    {
        DB::transaction(function () use ($actor, $taskId, $body, $audit): void {
            $task = DB::table('admin_tasks')->where('id', $taskId)->lockForUpdate()->first();
            abort_unless($task !== null && $this->canAccess($actor, $task), 404);
            $commentId = (string) Str::uuid7();
            DB::table('admin_task_comments')->insert([
                'id' => $commentId, 'task_id' => $taskId, 'author_id' => $actor->getKey(),
                'body' => trim($body), 'created_at' => now('UTC'),
            ]);
            $this->event($taskId, $actor, 'commented', null, ['comment_id' => $commentId]);
            $audit->record($actor, 'admin.task.commented', 'admin_task', $taskId, null, ['comment_id' => $commentId]);
            $this->notifyOtherParticipants($task, $actor, $taskId, 'New task comment', 'A task participant added an internal comment.');
        }, 3);

        return $this->show($actor, $taskId);
    }

    private function visibleTaskQuery(User $actor)
    {
        abort_unless($this->canViewTasks($actor), 403);
        $query = DB::table('admin_tasks as tasks')->leftJoin('users as assignees', 'assignees.id', '=', 'tasks.assigned_to')
            ->leftJoin('admin_departments as departments', 'departments.id', '=', 'tasks.department_id')
            ->select([
                'tasks.id', 'tasks.title', 'tasks.description', 'tasks.status', 'tasks.priority', 'tasks.due_at',
                'tasks.completed_at', 'tasks.created_by', 'tasks.assigned_to', 'tasks.department_id', 'departments.name as department_name',
                'tasks.reminder_at', 'tasks.reminder_sent_at', 'tasks.created_at', 'tasks.updated_at',
                'assignees.first_name as assignee_first_name', 'assignees.last_name as assignee_last_name',
            ]);
        if (! ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN)) {
            $query->where(fn ($q) => $q->where('tasks.created_by', $actor->getKey())
                ->orWhere('tasks.assigned_to', $actor->getKey())
                ->orWhereIn('tasks.department_id', DB::table('admin_department_staff as membership')
                    ->join('admin_departments as member_departments', 'member_departments.id', '=', 'membership.department_id')
                    ->where('membership.user_id', $actor->getKey())->where('member_departments.is_active', true)
                    ->select('membership.department_id')));
        }
        return $query;
    }

    private function canAccess(User $actor, object $task): bool
    {
        return $this->canViewTasks($actor)
            && (ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN)
                || (int) $task->created_by === (int) $actor->getKey()
                || (int) $task->assigned_to === (int) $actor->getKey()
                || ($task->department_id !== null && $this->isDepartmentMember($actor, (string) $task->department_id)));
    }

    private function isDepartmentMember(User $actor, string $departmentId, bool $lock = false): bool
    {
        $membership = DB::table('admin_department_staff as membership')
            ->join('admin_departments as departments', 'departments.id', '=', 'membership.department_id')
            ->where('membership.department_id', $departmentId)
            ->where('membership.user_id', $actor->getKey())
            ->where('departments.is_active', true);
        if ($lock) return $membership->lockForUpdate()->first(['membership.department_id']) !== null;

        return $membership->exists();
    }

    private function assertTaskDepartmentAccess(User $actor, string $departmentId, bool $lock = false): void
    {
        $departmentQuery = DB::table('admin_departments')->where('id', $departmentId)->where('is_active', true);
        $department = $lock ? $departmentQuery->lockForUpdate()->first(['id']) : $departmentQuery->first(['id']);
        abort_unless($department !== null, 422, 'Choose an active department.');
        if (ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN)) return;

        abort_unless($this->isDepartmentMember($actor, $departmentId, $lock), 403, 'You can only create or move tasks into your own department.');
    }

    private function assertActiveStaff(int $userId): void
    {
        $isStaff = User::query()->whereKey($userId)->where('status', 1)->where('is_banned', 0)
            ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true))
            ->exists();
        abort_unless($isStaff, 422, 'Tasks can only be assigned to active administrative staff.');
    }

    private function canViewTasks(User $actor): bool
    {
        return ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_VIEW)
            || ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_CREATE)
            || ExplicitPermission::allows($actor, Permissions::ADMIN_TASKS_ASSIGN);
    }

    private function validateReminderAt(mixed $value): void
    {
        if ($value === null || $value === '') return;
        abort_unless(is_string($value) || $value instanceof \DateTimeInterface, 422, 'Reminder time must be a valid date.');
        abort_if(\Carbon\CarbonImmutable::parse($value)->lessThanOrEqualTo(now('UTC')), 422, 'Reminder time must be in the future.');
    }

    private function taskPayload(object $task): array
    {
        return [
            'id' => (string) $task->id,
            'title' => $task->title,
            'description' => $task->description,
            'status' => $task->status,
            'priority' => $task->priority,
            'due_at' => $task->due_at,
            'reminder_at' => $task->reminder_at,
            'reminder_sent_at' => $task->reminder_sent_at,
            'completed_at' => $task->completed_at,
            'created_by' => (int) $task->created_by,
            'assigned_to' => $task->assigned_to === null ? null : (int) $task->assigned_to,
            'assignee' => $task->assigned_to === null ? null : $this->userName($task->assignee_first_name, $task->assignee_last_name),
            'department_id' => $task->department_id === null ? null : (string) $task->department_id,
            'department' => $task->department_name ?? null,
            'created_at' => $task->created_at,
            'updated_at' => $task->updated_at,
        ];
    }

    private function userName(?string $first, ?string $last, ?string $fallback = null): string
    {
        return trim(($first ?? '').' '.($last ?? '')) ?: ($fallback ?: 'Administrative user');
    }

    private function event(string $taskId, User $actor, string $event, ?array $before, ?array $after): void
    {
        DB::table('admin_task_events')->insert([
            'id' => (string) Str::uuid7(),
            'task_id' => $taskId,
            'actor_id' => $actor->getKey(),
            'event_type' => $event,
            'before_values' => $before ? json_encode($before, JSON_THROW_ON_ERROR) : null,
            'after_values' => $after ? json_encode($after, JSON_THROW_ON_ERROR) : null,
            'created_at' => now('UTC'),
        ]);
    }

    private function notifyParticipant(int $recipientId, User $actor, string $taskId, string $subject, string $message): void
    {
        $recipient = User::query()->whereKey($recipientId)->where('status', 1)->where('is_banned', 0)->first();
        if ($recipient === null || $recipient->is($actor)) return;
        $recipient->notify(new AdminTaskActivityNotification($taskId, $subject, $message));
    }

    private function notifyOtherParticipants(object $task, User $actor, string $taskId, string $subject, string $message): void
    {
        $participantIds = array_unique(array_filter([(int) $task->created_by, $task->assigned_to === null ? null : (int) $task->assigned_to]));
        foreach ($participantIds as $participantId) {
            if ($participantId === (int) $actor->getKey()) continue;
            $this->notifyParticipant($participantId, $actor, $taskId, $subject, $message);
        }
    }
}
