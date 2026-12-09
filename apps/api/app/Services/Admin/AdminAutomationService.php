<?php

namespace App\Services\Admin;

use App\Contracts\Services\AdminAutomationServiceInterface;
use App\Models\User;
use App\Notifications\OperationsIncidentInAppNotification;
use App\Notifications\SupportSlaAutomationNotification;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use App\Support\Rbac\AdminAuditLogger;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminAutomationService implements AdminAutomationServiceInterface
{
    public function __construct(
        private readonly AdminTaskService $tasks,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function index(array $filters): array
    {
        $query = DB::table('admin_automation_rules')->orderByDesc('updated_at');
        if (! empty($filters['status'])) $query->where('status', $filters['status']);
        if (! empty($filters['search'])) $query->where('name', 'like', '%'.addcslashes($filters['search'], '%_\\').'%');
        $page = $query->paginate($filters['per_page'] ?? 25);

        return ['data' => $page->items(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    public function executions(array $filters): array
    {
        $query = DB::table('admin_automation_executions as runs')
            ->join('admin_automation_rules as rules', 'rules.id', '=', 'runs.rule_id')
            ->select(['runs.id', 'runs.rule_id', 'runs.source_type', 'runs.source_id', 'runs.event_type', 'rules.trigger_type', 'rules.name as rule_name', 'runs.rule_version', 'runs.status', 'runs.context', 'runs.attempt_count', 'runs.manual_retry_count', 'runs.manual_retry_requested_by', 'runs.manual_retry_requested_at', 'runs.manual_retry_reason', 'runs.failure_reason', 'runs.completed_at', 'runs.created_at']);
        if (! empty($filters['status'])) $query->where('runs.status', $filters['status']);
        $page = $query->orderByDesc('runs.created_at')->paginate($filters['per_page'] ?? 25);

        return ['data' => collect($page->items())->map(function (object $run): array {
            $run->context = json_decode($run->context, true);
            return (array) $run;
        })->all(), 'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()]];
    }

    public function versions(string $ruleId): array
    {
        abort_unless(DB::table('admin_automation_rules')->where('id', $ruleId)->exists(), 404);
        return DB::table('admin_automation_rule_versions as versions')
            ->join('users', 'users.id', '=', 'versions.changed_by')->where('versions.rule_id', $ruleId)
            ->orderByDesc('versions.version')
            ->limit(100)
            ->get(['versions.id', 'versions.version', 'versions.name', 'versions.trigger_type', 'versions.action_type', 'versions.breach_kind', 'versions.status', 'versions.change_reason', 'versions.created_at', 'users.first_name', 'users.last_name', 'users.email'])
            ->map(fn (object $version): array => [
                'id' => $version->id, 'version' => (int) $version->version, 'name' => $version->name,
                'trigger_type' => $version->trigger_type, 'action_type' => $version->action_type,
                'breach_kind' => $version->breach_kind, 'status' => $version->status,
                'change_reason' => $version->change_reason, 'created_at' => $version->created_at,
                'changed_by' => trim(($version->first_name ?? '').' '.($version->last_name ?? '')) ?: $version->email,
            ])->all();
    }

    public function retryExecution(User $actor, string $executionId, string $reason): object
    {
        return DB::transaction(function () use ($actor, $executionId, $reason): object {
            $reference = DB::table('admin_automation_executions')->where('id', $executionId)->first();
            abort_unless($reference, 404);
            $rule = DB::table('admin_automation_rules')->where('id', $reference->rule_id)->lockForUpdate()->first();
            $run = DB::table('admin_automation_executions')->where('id', $executionId)->lockForUpdate()->first();
            abort_unless($run && (string) $run->rule_id === (string) $reference->rule_id, 404);
            abort_unless($run->status === 'failed' && (int) $run->attempt_count >= 5, 409, 'Only executions that exhausted automatic retries can be manually retried.');
            abort_unless((int) $run->manual_retry_count === 0, 409, 'This execution has already used its one manual retry.');
            $isSupportRun = $run->source_type === 'support_ticket' && in_array($run->event_type, ['first_response', 'resolution'], true);
            $isIncidentRun = $run->source_type === 'operations_incident' && $run->event_type === 'incident_created';
            abort_unless($isSupportRun || $isIncidentRun, 409, 'The execution source is not eligible for manual retry.');

            if ($isSupportRun) {
                abort_unless(DB::table('support_tickets')->where('public_id', $run->source_id)->exists(), 409, 'The source support ticket no longer exists.');
            } else {
                $incident = DB::table('operations_incidents')->where('id', $run->source_id)->lockForUpdate()->first();
                abort_unless($incident && in_array($incident->status, ['open', 'acknowledged'], true) && $incident->assigned_to !== null,
                    409, 'The source incident must still be open and assigned.');
                $assignee = User::query()->whereKey($incident->assigned_to)->where('status', 1)->where('is_banned', 0)
                    ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true))->first();
                abort_unless($assignee && ExplicitPermission::allows($assignee, Permissions::OPERATIONS_INCIDENTS_MANAGE), 409, 'The current incident assignee is no longer eligible.');
            }

            $eligibleRule = $rule && $rule->status === 'active';
            if ($isSupportRun) {
                $eligibleRule = $eligibleRule && $rule->trigger_type === 'support.sla_breached'
                    && in_array($rule->action_type, ['notify_ticket_assignee', 'create_assignee_task'], true)
                    && $rule->breach_kind === $run->event_type;
            } else {
                $eligibleRule = $eligibleRule && $rule->trigger_type === 'operations.incident_created'
                    && $rule->breach_kind === 'created'
                    && in_array($rule->action_type, ['notify_incident_assignee', 'create_incident_task'], true);
            }
            abort_unless($eligibleRule, 409, 'The source rule is not active and eligible for retry.');

            $now = now('UTC');
            DB::table('admin_automation_executions')->where('id', $executionId)->update([
                'status' => 'pending', 'manual_retry_count' => 1,
                'manual_retry_requested_by' => $actor->getKey(), 'manual_retry_requested_at' => $now,
                'manual_retry_reason' => trim($reason), 'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'admin.automation_execution.manual_retry_requested', 'admin_automation_execution', $executionId,
                ['status' => $run->status, 'attempt_count' => (int) $run->attempt_count],
                ['status' => 'pending', 'manual_retry_count' => 1, 'source_type' => $run->source_type, 'reason' => trim($reason)]);

            return DB::table('admin_automation_executions')->where('id', $executionId)->first();
        }, 3);
    }

    public function create(User $actor, array $data, AdminAuditLogger $audit): object
    {
        $triggerType = $data['trigger_type'] ?? 'support.sla_breached';
        $actionType = $data['action_type'] ?? ($triggerType === 'operations.incident_created' ? 'notify_incident_assignee' : 'notify_ticket_assignee');
        $breachKind = $data['breach_kind'] ?? null;
        $validConfiguration = $triggerType === 'support.sla_breached'
            ? in_array($breachKind, ['first_response', 'resolution'], true) && in_array($actionType, ['notify_ticket_assignee', 'create_assignee_task'], true)
            : ($triggerType === 'operations.incident_created'
                && $breachKind === 'created'
                && in_array($actionType, ['notify_incident_assignee', 'create_incident_task'], true));
        abort_unless($validConfiguration, 422, 'The selected automation trigger and action are not a supported combination.');

        $id = (string) Str::uuid7();
        return DB::transaction(function () use ($actor, $data, $audit, $id, $triggerType, $actionType, $breachKind): object {
            $now = now('UTC');
            $values = [
                'name' => trim($data['name']), 'trigger_type' => $triggerType,
                'action_type' => $actionType, 'breach_kind' => $breachKind,
                'status' => 'draft', 'version' => 1, 'created_by' => $actor->id,
                'updated_by' => $actor->id, 'change_reason' => trim($data['reason']),
                'created_at' => $now, 'updated_at' => $now,
            ];
            DB::table('admin_automation_rules')->insert(['id' => $id] + $values);
            $this->snapshotVersion($id, 1, $values, $actor->id);
            $audit->record($actor, 'admin.automation_rule.created', 'admin_automation_rule', $id, null, $values);
            return DB::table('admin_automation_rules')->where('id', $id)->first();
        }, 3);
    }

    public function setStatus(User $actor, string $id, string $status, string $reason, AdminAuditLogger $audit): object
    {
        return DB::transaction(function () use ($actor, $id, $status, $reason, $audit): object {
            $rule = DB::table('admin_automation_rules')->where('id', $id)->lockForUpdate()->first();
            abort_unless($rule, 404);
            abort_if($rule->status === 'active' && $status === 'active', 422, 'The rule is already active.');
            abort_if($rule->status === 'paused' && $status === 'paused', 422, 'The rule is already paused.');
            $version = (int) $rule->version + 1;
            $now = now('UTC');
            DB::table('admin_automation_rules')->where('id', $id)->update([
                'status' => $status, 'version' => $version, 'updated_by' => $actor->id,
                'change_reason' => trim($reason), 'updated_at' => $now,
            ]);
            if ($status === 'paused') {
                DB::table('admin_automation_executions')->where('rule_id', $id)->where('status', 'pending')->where('manual_retry_count', '>', 0)
                    ->update(['status' => 'skipped', 'failure_reason' => 'The source rule was paused before the manual retry ran.', 'completed_at' => $now, 'updated_at' => $now]);
                DB::table('admin_automation_executions')->where('rule_id', $id)->whereIn('status', ['pending', 'failed'])
                    ->where('source_type', 'operations_incident')->where('event_type', 'incident_created')
                    ->update(['status' => 'skipped', 'failure_reason' => 'The incident automation rule was paused before the event ran.', 'completed_at' => $now, 'updated_at' => $now]);
            }
            $values = ['name' => $rule->name, 'trigger_type' => $rule->trigger_type, 'action_type' => $rule->action_type,
                'breach_kind' => $rule->breach_kind, 'status' => $status, 'change_reason' => trim($reason)];
            $this->snapshotVersion($id, $version, $values, $actor->id);
            $audit->record($actor, 'admin.automation_rule.status_changed', 'admin_automation_rule', $id,
                ['status' => $rule->status, 'version' => (int) $rule->version], ['status' => $status, 'version' => $version, 'reason' => trim($reason)]);
            return DB::table('admin_automation_rules')->where('id', $id)->first();
        }, 3);
    }

    /** Records incident-created executions in the incident transaction, so the trigger cannot be lost. */
    public function enqueueIncidentCreated(object $incident): int
    {
        $rules = DB::table('admin_automation_rules')->where('status', 'active')
            ->where('trigger_type', 'operations.incident_created')->where('breach_kind', 'created')
            ->whereIn('action_type', ['notify_incident_assignee', 'create_incident_task'])
            ->orderBy('id')->lockForUpdate()->get(['id', 'version']);
        $created = 0;
        $key = hash('sha256', implode('|', ['operations_incident', (string) $incident->id, 'incident_created', (string) $incident->created_at]));
        foreach ($rules as $rule) {
            $created += DB::table('admin_automation_executions')->insertOrIgnore([
                'id' => (string) Str::uuid7(), 'rule_id' => $rule->id, 'rule_version' => $rule->version,
                'idempotency_key' => $key, 'source_type' => 'operations_incident', 'source_id' => (string) $incident->id,
                'event_type' => 'incident_created', 'status' => 'pending',
                'context' => json_encode(['incident_id' => (string) $incident->id, 'event_type' => 'incident_created'], JSON_THROW_ON_ERROR),
                'attempt_count' => 0, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
        }

        return $created;
    }

    /** Processes durable executions created alongside incident opening. */
    public function processIncidentCreated(int $limit = 500): int
    {
        $ids = DB::table('admin_automation_executions as runs')
            ->join('admin_automation_rules as rules', 'rules.id', '=', 'runs.rule_id')
            ->join('operations_incidents as incidents', 'incidents.id', '=', 'runs.source_id')
            ->where('rules.status', 'active')->where('rules.trigger_type', 'operations.incident_created')
            ->whereIn('rules.action_type', ['notify_incident_assignee', 'create_incident_task'])
            ->where('runs.source_type', 'operations_incident')->where('runs.event_type', 'incident_created')
            ->whereNotNull('incidents.assigned_to')
            ->where(function ($query): void {
                $query->where(function ($automatic): void {
                    $automatic->whereIn('runs.status', ['pending', 'failed'])->where('runs.attempt_count', '<', 5);
                })->orWhere(function ($manual): void {
                    $manual->whereIn('runs.status', ['pending', 'failed'])->where('runs.manual_retry_count', '>', 0)->where('runs.attempt_count', '<', 6);
                })->orWhere(function ($stale): void {
                    $stale->where('runs.status', 'running')->where('runs.updated_at', '<', now('UTC')->subMinutes(5));
                });
            })->orderBy('runs.created_at')->limit(max(1, min(2000, $limit)))->pluck('runs.id');

        $processed = 0;
        foreach ($ids as $id) {
            if ($this->executeIncidentExecution((string) $id)) $processed++;
        }

        return $processed;
    }

    private function executeIncidentExecution(string $executionId): bool
    {
        $claim = DB::transaction(function () use ($executionId): array {
            $reference = DB::table('admin_automation_executions')->where('id', $executionId)->first();
            if (! $reference) return [null, false];
            $rule = DB::table('admin_automation_rules')->where('id', $reference->rule_id)->lockForUpdate()->first();
            $run = DB::table('admin_automation_executions')->where('id', $executionId)->lockForUpdate()->first();
            if (! $run || ! $rule || $rule->status !== 'active' || $rule->trigger_type !== 'operations.incident_created'
                || $rule->breach_kind !== 'created' || ! in_array($rule->action_type, ['notify_incident_assignee', 'create_incident_task'], true)
                || $run->source_type !== 'operations_incident' || $run->event_type !== 'incident_created') return [null, false];
            if (in_array($run->status, ['completed', 'skipped'], true)) return [$run, false];
            if ($run->status === 'running') {
                if ($run->updated_at >= now('UTC')->subMinutes(5)) return [$run, false];
                $attemptLimit = (int) $run->manual_retry_count > 0 ? 6 : 5;
                if ((int) $run->attempt_count >= $attemptLimit) {
                    DB::table('admin_automation_executions')->where('id', $executionId)->update([
                        'status' => 'failed', 'failure_reason' => 'Execution was interrupted after the retry limit; administrator investigation is required.', 'updated_at' => now('UTC'),
                    ]);
                    return [$run, false];
                }
            }
            $attemptLimit = (int) $run->manual_retry_count > 0 ? 6 : 5;
            if ((int) $run->attempt_count >= $attemptLimit) return [$run, false];
            $updated = DB::table('admin_automation_executions')->where('id', $executionId)->whereIn('status', ['pending', 'failed', 'running'])
                ->where('attempt_count', '<', $attemptLimit)->update([
                    'status' => 'running', 'rule_version' => $rule->version,
                    'attempt_count' => DB::raw('attempt_count + 1'), 'failure_reason' => null, 'updated_at' => now('UTC'),
                ]);

            return [$run, $updated === 1];
        }, 3);

        [$run, $claimed] = $claim;
        if (! $claimed || ! $run) return false;

        try {
            DB::transaction(function () use ($executionId): void {
                $reference = DB::table('admin_automation_executions')->where('id', $executionId)->first();
                if (! $reference) return;
                $rule = DB::table('admin_automation_rules')->where('id', $reference->rule_id)->lockForUpdate()->first();
                $run = DB::table('admin_automation_executions')->where('id', $executionId)->lockForUpdate()->first();
                if (! $run || $run->status !== 'running') return;
                if (! $rule || $rule->status !== 'active' || $rule->trigger_type !== 'operations.incident_created'
                    || $rule->breach_kind !== 'created' || ! in_array($rule->action_type, ['notify_incident_assignee', 'create_incident_task'], true)) {
                    DB::table('admin_automation_executions')->where('id', $executionId)->update([
                        'status' => 'skipped', 'failure_reason' => 'The source rule is no longer active and eligible.', 'completed_at' => now('UTC'), 'updated_at' => now('UTC'),
                    ]);
                    return;
                }

                $incident = DB::table('operations_incidents')->where('id', $run->source_id)->lockForUpdate()->first();
                if (! $incident || ! in_array($incident->status, ['open', 'acknowledged'], true) || $incident->assigned_to === null) {
                    DB::table('admin_automation_executions')->where('id', $executionId)->update([
                        'status' => 'skipped', 'failure_reason' => 'The incident is no longer open or assigned.', 'completed_at' => now('UTC'), 'updated_at' => now('UTC'),
                    ]);
                    return;
                }

                $assignee = User::query()->whereKey($incident->assigned_to)->where('status', 1)->where('is_banned', 0)
                    ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true))->first();
                if (! $assignee || ! ExplicitPermission::allows($assignee, Permissions::OPERATIONS_INCIDENTS_MANAGE)) {
                    DB::table('admin_automation_executions')->where('id', $executionId)->update([
                        'status' => 'skipped', 'failure_reason' => 'The incident assignee is no longer eligible.', 'completed_at' => now('UTC'), 'updated_at' => now('UTC'),
                    ]);
                    return;
                }

                $context = ['incident_id' => (string) $incident->id, 'event_type' => 'incident_created'];
                if ($rule->action_type === 'notify_incident_assignee') {
                    $assignee->notify(new OperationsIncidentInAppNotification('automation reminder', $incident->severity, $incident->status));
                } else {
                    $creator = User::query()->whereKey($rule->created_by)->where('status', 1)->where('is_banned', 0)->first();
                    if (! $creator) {
                        DB::table('admin_automation_executions')->where('id', $executionId)->update([
                            'status' => 'skipped', 'failure_reason' => 'The rule creator is no longer an active staff account.', 'completed_at' => now('UTC'), 'updated_at' => now('UTC'),
                        ]);
                        return;
                    }
                    $taskId = $this->tasks->createFromAutomation(
                        $creator, $assignee,
                        'Incident follow-up: '.mb_substr($incident->title, 0, 130),
                        'Review operations incident #'.$incident->id.': '.mb_substr($incident->summary, 0, 2800),
                        ['rule_id' => $rule->id, 'incident_id' => (string) $incident->id, 'event_type' => 'incident_created'],
                        $this->audit,
                    );
                    $context['task_id'] = $taskId;
                }

                DB::table('admin_automation_executions')->where('id', $executionId)->update([
                    'status' => 'completed', 'context' => json_encode($context, JSON_THROW_ON_ERROR),
                    'failure_reason' => null, 'completed_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
            }, 3);
            return true;
        } catch (\Throwable $exception) {
            $current = DB::table('admin_automation_executions')->where('id', $executionId)->first();
            if ($current && $current->status === 'running') {
                $reason = (int) $current->attempt_count < 5 ? 'Automation action failed; an automatic retry remains.' : 'Automatic retry limit reached; an administrator must investigate this execution.';
                DB::table('admin_automation_executions')->where('id', $executionId)->where('status', 'running')->update([
                    'status' => 'failed', 'failure_reason' => $reason, 'updated_at' => now('UTC'),
                ]);
            }
            report($exception);
            return false;
        }
    }

    /** Processes the supported SLA-breach trigger with allowlisted in-app actions. */
    public function processSupportSlaBreaches(int $limit = 500): int
    {
        $rules = DB::table('admin_automation_rules')->where('status', 'active')
            ->where('trigger_type', 'support.sla_breached')
            ->whereIn('action_type', ['notify_ticket_assignee', 'create_assignee_task'])->get();
        $processed = 0;
        foreach ($rules as $rule) {
            if (! in_array($rule->breach_kind, ['first_response', 'resolution'], true)) continue;
            $kind = $rule->breach_kind;
            $failedRuns = DB::table('admin_automation_executions')->where('rule_id', $rule->id)
                ->where('event_type', $kind)
                ->where(function ($query): void {
                    $query->where(function ($failed): void {
                        $failed->where('status', 'failed')->where(function ($attempts): void {
                            $attempts->where('attempt_count', '<', 5)
                                ->orWhere(function ($manual): void { $manual->where('manual_retry_count', '>', 0)->where('attempt_count', '<', 6); });
                        });
                    })->orWhere(function ($stale): void {
                        $stale->where('status', 'running')->where(function ($attempts): void {
                            $attempts->where('attempt_count', '<=', 5)
                                ->orWhere(function ($manual): void { $manual->where('manual_retry_count', '>', 0)->where('attempt_count', '<', 6); });
                        })->where('updated_at', '<', now('UTC')->subMinutes(5));
                    })->orWhere(function ($manualPending): void {
                        $manualPending->where('status', 'pending')->where('manual_retry_count', '>', 0)->where('attempt_count', '<', 6);
                    });
                })->orderBy('created_at')->limit($limit)
                ->get(['source_id', 'idempotency_key', 'manual_retry_count']);
            foreach ($failedRuns as $failedRun) {
                $ticket = DB::table('support_tickets')->where('public_id', $failedRun->source_id)->first(['id', 'public_id', 'assigned_to', 'subject', 'first_response_due_at', 'resolution_due_at']);
                if ($ticket) {
                    $this->executeAction($rule, $ticket, $kind, $failedRun->idempotency_key);
                    $processed++;
                } elseif ((int) $failedRun->manual_retry_count > 0) {
                    DB::table('admin_automation_executions')->where('rule_id', $rule->id)->where('source_id', $failedRun->source_id)
                        ->where('event_type', $kind)->where('status', 'pending')->where('manual_retry_count', '>', 0)
                        ->update(['status' => 'skipped', 'failure_reason' => 'The source support ticket no longer exists.', 'completed_at' => now('UTC'), 'updated_at' => now('UTC')]);
                }
            }
            $tickets = DB::table('support_tickets')->whereNotNull('assigned_to')
                ->whereNotExists(function ($query) use ($rule, $kind): void {
                    $query->selectRaw('1')->from('admin_automation_executions as prior')
                        ->whereColumn('prior.source_id', 'support_tickets.public_id')
                        ->where('prior.rule_id', $rule->id)->where('prior.source_type', 'support_ticket')->where('prior.event_type', $kind);
                })
                ->when($kind === 'first_response', fn ($q) => $q->whereNotNull('sla_first_response_minutes')->whereNotNull('first_response_due_at')->where(function ($breach): void {
                    $breach->where(function ($pending): void {
                        $pending->whereNull('first_response_at')->whereNotIn('status', ['resolved', 'closed'])->where('first_response_due_at', '<', now('UTC'));
                    })->orWhere(function ($late): void {
                        $late->whereNotNull('first_response_at')->where('first_response_source', 'external_logged')->whereColumn('first_response_at', '>', 'first_response_due_at');
                    });
                }))
                ->when($kind === 'resolution', fn ($q) => $q->whereNotIn('status', ['resolved', 'closed'])->whereNotNull('sla_resolution_minutes')->whereNull('resolved_at')->whereNotNull('resolution_due_at')->where('resolution_due_at', '<', now('UTC')))
                ->orderBy('id')->limit($limit)->get(['id', 'public_id', 'assigned_to', 'subject', 'first_response_due_at', 'resolution_due_at']);
            foreach ($tickets as $ticket) {
                $dueAt = $kind === 'first_response' ? $ticket->first_response_due_at : $ticket->resolution_due_at;
                $key = hash('sha256', implode('|', [$ticket->public_id, $kind, $dueAt]));
                $this->executeAction($rule, $ticket, $kind, $key);
                $processed++;
            }
        }

        return $processed;
    }

    private function executeAction(object $rule, object $ticket, string $kind, string $key): void
    {
        $executionId = null;
        $claimed = false;
        try {
            $claim = DB::transaction(function () use ($rule, $ticket, $kind, $key): array {
                $currentRule = DB::table('admin_automation_rules')->where('id', $rule->id)->lockForUpdate()->first();
                if (! $currentRule || $currentRule->status !== 'active'
                    || $currentRule->trigger_type !== 'support.sla_breached'
                    || ! in_array($currentRule->action_type, ['notify_ticket_assignee', 'create_assignee_task'], true)) return [null, false];
                DB::table('admin_automation_executions')->insertOrIgnore([
                    'id' => (string) Str::uuid7(), 'rule_id' => $rule->id, 'rule_version' => $currentRule->version,
                    'idempotency_key' => $key, 'source_type' => 'support_ticket', 'source_id' => $ticket->public_id,
                    'event_type' => $kind, 'status' => 'pending',
                    'context' => json_encode(['ticket_id' => $ticket->public_id, 'breach_kind' => $kind], JSON_THROW_ON_ERROR),
                    'attempt_count' => 0, 'created_at' => now('UTC'), 'updated_at' => now('UTC'),
                ]);
                $run = DB::table('admin_automation_executions')->where('rule_id', $rule->id)->where('idempotency_key', $key)->lockForUpdate()->first();
                if (! $run || in_array($run->status, ['completed', 'skipped'], true)) return [$run?->id, false];
                if ($run->status === 'running') {
                    if ($run->updated_at >= now('UTC')->subMinutes(5)) return [$run->id, false];
                    DB::table('admin_automation_executions')->where('id', $run->id)->where('status', 'running')->update([
                        'status' => 'failed', 'failure_reason' => (int) $run->attempt_count < 5
                            ? 'An interrupted execution was recovered for retry.'
                            : 'Execution was interrupted after the retry limit; administrator investigation is required.',
                        'updated_at' => now('UTC'),
                    ]);
                    if ((int) $run->attempt_count >= 5) return [$run->id, false];
                }
                $attemptLimit = (int) $run->manual_retry_count > 0 ? 6 : 5;
                if ((int) $run->attempt_count >= $attemptLimit) return [$run->id, false];
                $updated = DB::table('admin_automation_executions')->where('id', $run->id)->whereIn('status', ['pending', 'failed'])
                    ->where('attempt_count', '<', $attemptLimit)->update([
                        'status' => 'running', 'rule_version' => $currentRule->version,
                        'attempt_count' => DB::raw('attempt_count + 1'), 'failure_reason' => null, 'updated_at' => now('UTC'),
                    ]);
                return [$run->id, $updated === 1];
            }, 3);
            [$executionId, $claimed] = $claim;
            if (! $claimed || ! $executionId) return;

            DB::transaction(function () use ($rule, $ticket, $kind, $executionId): void {
                $currentRule = DB::table('admin_automation_rules')->where('id', $rule->id)->lockForUpdate()->first();
                $run = DB::table('admin_automation_executions')->where('id', $executionId)->lockForUpdate()->first();
                if (! $run || $run->status !== 'running') return;
                if (! $currentRule || $currentRule->status !== 'active'
                    || $currentRule->trigger_type !== 'support.sla_breached'
                    || ! in_array($currentRule->action_type, ['notify_ticket_assignee', 'create_assignee_task'], true)) {
                    DB::table('admin_automation_executions')->where('id', $executionId)->update(['status' => 'skipped', 'completed_at' => now('UTC'), 'updated_at' => now('UTC')]);
                    return;
                }
                $currentTicket = DB::table('support_tickets')->where('public_id', $ticket->public_id)->lockForUpdate()->first();
                $dueAt = $kind === 'first_response' ? $currentTicket?->first_response_due_at : $currentTicket?->resolution_due_at;
                $breachStillApplies = $currentTicket && $dueAt && Carbon::parse($dueAt, 'UTC')->lt(now('UTC'))
                    && ($kind === 'first_response'
                        ? (! in_array($currentTicket->status, ['resolved', 'closed'], true)
                            && ($currentTicket->first_response_at === null
                                || ($currentTicket->first_response_source === 'external_logged'
                                    && Carbon::parse($currentTicket->first_response_at, 'UTC')->gt(Carbon::parse($dueAt, 'UTC')))))
                        : (! in_array($currentTicket->status, ['resolved', 'closed'], true) && $currentTicket->resolved_at === null));
                if (! $currentTicket || $currentTicket->assigned_to === null || ! $breachStillApplies) {
                    DB::table('admin_automation_executions')->where('id', $executionId)->update(['status' => 'skipped', 'completed_at' => now('UTC'), 'updated_at' => now('UTC')]);
                    return;
                }
                $assignee = User::query()->whereKey($currentTicket->assigned_to)->where('status', 1)->where('is_banned', 0)
                    ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true))->first();
                if (! $assignee) {
                    DB::table('admin_automation_executions')->where('id', $executionId)->update(['status' => 'skipped', 'completed_at' => now('UTC'), 'updated_at' => now('UTC')]);
                    return;
                }
                if ($currentRule->action_type === 'notify_ticket_assignee') {
                    $assignee->notify(new SupportSlaAutomationNotification($kind));
                } else {
                    $creator = User::query()->findOrFail($currentRule->created_by);
                    $title = 'Support '.$kind.' SLA breach: '.mb_substr($currentTicket->subject, 0, 90);
                    $taskId = $this->tasks->createFromAutomation(
                        $creator,
                        $assignee,
                        $title,
                        'Follow up on the '.$kind.' SLA breach for support ticket '.$currentTicket->public_id.'.',
                        ['rule_id' => $currentRule->id, 'ticket_id' => $currentTicket->public_id, 'breach_kind' => $kind],
                        $this->audit,
                    );
                    DB::table('admin_automation_executions')->where('id', $executionId)->update([
                        'context' => json_encode(['ticket_id' => $currentTicket->public_id, 'breach_kind' => $kind, 'task_id' => $taskId], JSON_THROW_ON_ERROR),
                    ]);
                }
                DB::table('admin_automation_executions')->where('id', $executionId)->update(['status' => 'completed', 'completed_at' => now('UTC'), 'updated_at' => now('UTC')]);
            }, 3);
        } catch (\Throwable $exception) {
            $run = $executionId ? DB::table('admin_automation_executions')->where('id', $executionId)->first() : null;
            if ($run && $claimed && $run->status === 'running') {
                $failureReason = (int) $run->attempt_count < 5
                    ? 'Automation action failed; an automatic retry remains.'
                    : 'Automatic retry limit reached; an administrator must investigate this execution.';
                DB::table('admin_automation_executions')->where('id', $run->id)->update([
                    'status' => 'failed', 'failure_reason' => $failureReason, 'updated_at' => now('UTC'),
                ]);
            }
            report($exception);
        }
    }

    private function snapshotVersion(string $ruleId, int $version, array $values, int $actorId): void
    {
        DB::table('admin_automation_rule_versions')->insert([
            'id' => (string) Str::uuid7(), 'rule_id' => $ruleId, 'version' => $version,
            'name' => $values['name'], 'trigger_type' => $values['trigger_type'], 'action_type' => $values['action_type'],
            'breach_kind' => $values['breach_kind'], 'status' => $values['status'], 'changed_by' => $actorId,
            'change_reason' => $values['change_reason'], 'created_at' => now('UTC'),
        ]);
    }
}
