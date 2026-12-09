<?php

namespace App\Services\Admin;

use App\Contracts\Services\AdminApprovalInboxServiceInterface;
use App\Models\User;
use App\Notifications\AdminApprovalAssignmentNotification;
use App\Notifications\AdminApprovalSlaEscalationNotification;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminApprovalInboxService implements AdminApprovalInboxServiceInterface
{
    private const SOURCES = [
        'content' => ['permission' => 'content.approve', 'table' => 'admin_content_review_submissions', 'owner' => 'submitted_by', 'status' => 'in_review', 'date' => 'submitted_at', 'route' => '/dashboard/content/review', 'type' => 'Content review'],
        'acquisition' => ['permission' => 'licensing.acquisition.approve', 'table' => 'content_acquisition_opportunities', 'owner' => 'submitted_by', 'state' => 'stage', 'status' => 'in_review', 'date' => 'submitted_at', 'route' => '/dashboard/content/acquisition', 'type' => 'Content acquisition'],
        'media' => ['permission' => 'media.quality.review', 'table' => 'media_replacement_requests', 'owner' => 'requested_by', 'status' => 'pending', 'date' => 'created_at', 'route' => '/dashboard/media?section=replacements', 'type' => 'Media replacement'],
        'media_quality' => ['permission' => 'media.quality.review', 'table' => 'media_assets', 'owner' => 'uploaded_by', 'state' => 'quality_status', 'status' => 'awaiting_manual_review', 'date' => 'ready_at', 'route' => '/dashboard/media?section=quality', 'type' => 'Media quality review', 'allow_null_owner' => true],
        'campaigns' => ['permission' => 'marketing.campaigns.approve', 'table' => 'marketing_campaigns', 'owner' => 'created_by', 'status' => 'pending_approval', 'date' => 'created_at', 'route' => '/dashboard/marketing', 'type' => 'Campaign'],
        'refunds' => ['permission' => 'finance.refunds.approve', 'table' => 'refund_requests', 'owner' => 'requested_by', 'status' => 'pending', 'date' => 'created_at', 'route' => '/dashboard/finance', 'type' => 'Refund'],
        'expenses' => ['permission' => 'finance.expenses.approve', 'table' => 'finance_expense_claims', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'created_at', 'route' => '/dashboard/finance/expenses', 'type' => 'Expense claim'],
        'budgets' => ['permission' => 'finance.budgets.approve', 'table' => 'finance_budget_versions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'created_at', 'route' => '/dashboard/finance/budgets', 'type' => 'Budget revision'],
        'partners' => ['permission' => 'partners.directory.approve', 'table' => 'commercial_partners', 'owner' => 'submitted_by', 'status' => 'in_review', 'date' => 'submitted_at', 'route' => '/dashboard/partners', 'type' => 'Partner onboarding'],
        'pages' => ['permission' => 'cms.pages.approve', 'table' => 'admin_cms_page_revisions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'submitted_at', 'route' => '/dashboard/cms/pages', 'type' => 'Page publication'],
        'faqs' => ['permission' => 'cms.faqs.approve', 'table' => 'admin_cms_faq_revisions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'submitted_at', 'route' => '/dashboard/cms/faqs', 'type' => 'FAQ publication'],
        'blogs' => ['permission' => 'cms.blogs.approve', 'table' => 'admin_cms_blog_revisions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'submitted_at', 'route' => '/dashboard/cms/blogs', 'type' => 'Blog publication'],
        'advertising' => ['permission' => 'advertising.campaigns.approve', 'table' => 'admin_vast_campaign_revisions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'submitted_at', 'route' => '/dashboard/advertising', 'type' => 'VAST campaign'],
        'privacy' => ['permission' => 'privacy.requests.approve', 'table' => 'admin_privacy_requests', 'owner' => 'review_owner_id', 'status' => 'in_review', 'date' => 'review_started_at', 'route' => '/dashboard/governance/privacy-requests', 'type' => 'Privacy request'],
        'subscription_adjustments' => ['permission' => 'subscriptions.adjustments.approve', 'table' => 'subscription_adjustments', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'created_at', 'route' => '/dashboard/subscriptions/adjustments', 'type' => 'Subscription adjustment'],
    ];

    /** Notify configured escalation roles once when pending approval items exceed their configured SLA. */
    public function processOverdueEscalations(int $limit = 100): int
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('admin_approval_escalations')) return 0;

        $now = now('UTC');
        $policies = DB::table('admin_approval_policies')->where('is_active', true)
            ->whereNotNull('escalation_role')->where('escalation_role', '<>', '')
            ->orderBy('domain')->get();
        $processed = 0;

        foreach ($policies as $policy) {
            $source = self::SOURCES[$policy->domain] ?? null;
            if ($source === null) continue;
            $dateColumn = $source['date'];
            $stateColumn = $source['state'] ?? 'status';
            $dueBefore = $now->copy()->subHours((int) $policy->default_sla_hours);
            $records = DB::table($source['table'])
                ->where($stateColumn, $source['status'])
                ->where($dateColumn, '<=', $dueBefore)
                ->whereNotExists(function ($prior) use ($policy, $source, $dateColumn): void {
                    $prior->selectRaw('1')->from('admin_approval_escalations as sent')
                        ->where('sent.domain', $policy->domain)
                        ->whereColumn('sent.subject_id', $source['table'].'.id')
                        ->whereColumn('sent.submitted_at', $source['table'].'.'.$dateColumn)
                        ->where('sent.escalation_role', $policy->escalation_role)
                        ->where('sent.status', 'notified');
                })
                ->orderBy($dateColumn)->orderBy('id')->limit(max(1, min(1000, $limit)))
                ->get(['id', $dateColumn.' as submitted_at']);

            foreach ($records as $record) {
                $dueAt = \Illuminate\Support\Carbon::parse((string) $record->submitted_at, 'UTC')
                    ->addHours((int) $policy->default_sla_hours);
                if ($dueAt->isFuture()) continue;

                $sent = DB::transaction(function () use ($source, $policy, $record, $dateColumn, $stateColumn): bool {
                    $item = DB::table($source['table'])->where('id', $record->id)->lockForUpdate()->first();
                    if ($item === null || $item->{$stateColumn} !== $source['status'] || $item->{$dateColumn} !== $record->submitted_at) return false;

                    $currentPolicy = DB::table('admin_approval_policies')->where('domain', $policy->domain)->lockForUpdate()->first();
                    if (! $currentPolicy || ! $currentPolicy->is_active || trim((string) $currentPolicy->escalation_role) === '') return false;
                    $effectiveDueAt = \Illuminate\Support\Carbon::parse((string) $item->{$dateColumn}, 'UTC')
                        ->addHours((int) $currentPolicy->default_sla_hours);
                    if ($effectiveDueAt->isFuture()) return false;

                    $recipients = User::query()->where('status', 1)->where('is_banned', 0)
                        ->when(($item->{$source['owner']} ?? null) !== null, fn ($query) => $query->where('id', '<>', $item->{$source['owner']}))
                        ->whereHas('roles', fn ($roles) => $roles->where('roles.name', $currentPolicy->escalation_role)
                            ->where('roles.is_admin_role', true)->where('roles.is_active', true))
                        ->get();
                    $authorized = $recipients->filter(fn (User $recipient): bool => ExplicitPermission::allows($recipient, $source['permission']));

                    $prior = DB::table('admin_approval_escalations')->where('domain', $policy->domain)
                        ->where('subject_id', (string) $record->id)->where('submitted_at', $record->submitted_at)
                        ->where('due_at', $effectiveDueAt)->where('escalation_role', $currentPolicy->escalation_role)
                        ->lockForUpdate()->first();
                    if ($prior !== null) {
                        if ($prior->status !== 'no_eligible_recipients' || $authorized->isEmpty()) return false;
                        DB::table('admin_approval_escalations')->where('id', $prior->id)->update([
                            'status' => 'notified', 'recipient_count' => $authorized->count(),
                        ]);
                        foreach ($authorized as $recipient) {
                            $recipient->notify(new AdminApprovalSlaEscalationNotification($source['type'], $source['route'], $policy->domain));
                        }
                        return true;
                    }

                    $inserted = DB::table('admin_approval_escalations')->insertOrIgnore([
                        'id' => (string) Str::uuid7(), 'domain' => $policy->domain,
                        'subject_id' => (string) $record->id, 'submitted_at' => $record->submitted_at,
                        'due_at' => $effectiveDueAt, 'escalation_role' => $currentPolicy->escalation_role,
                        'status' => $authorized->isEmpty() ? 'no_eligible_recipients' : 'notified',
                        'recipient_count' => $authorized->count(), 'created_at' => now('UTC'),
                    ]);
                    if ($inserted !== 1) return false;

                    foreach ($authorized as $recipient) {
                        $recipient->notify(new AdminApprovalSlaEscalationNotification($source['type'], $source['route'], $policy->domain));
                    }

                    return $authorized->isNotEmpty();
                }, 3);

                if ($sent) $processed++;
            }
        }

        return $processed;
    }

    public static function permissionForDomain(string $domain): ?string
    {
        return self::SOURCES[$domain]['permission'] ?? null;
    }

    /** @return array<int, string> */
    private function activeDelegatedDomains(User $user): array
    {
        if (! \Illuminate\Support\Facades\Schema::hasTable('admin_approval_delegations')) {
            return [];
        }

        $rows = DB::table('admin_approval_delegations as d')
            ->join('users as delegator', 'delegator.id', '=', 'd.delegator_id')
            ->where('d.delegate_id', $user->getKey())
            ->where('d.status', 'active')
            ->whereNull('d.revoked_at')
            ->where('d.starts_at', '<=', now('UTC'))
            ->where('d.expires_at', '>', now('UTC'))
            ->where('delegator.status', 1)
            ->where('delegator.is_banned', 0)
            ->get(['d.domain', 'd.delegator_id']);

        if ($rows->isEmpty()) {
            return [];
        }

        $delegators = User::query()
            ->whereIn('id', $rows->pluck('delegator_id')->unique()->all())
            ->get()
            ->keyBy('id');

        $domains = [];
        foreach ($rows as $row) {
            $domain = (string) $row->domain;
            $source = self::SOURCES[$domain] ?? null;
            $delegator = $delegators->get((int) $row->delegator_id);
            if ($source && $delegator && ExplicitPermission::allows($delegator, $source['permission'])) {
                $domains[] = $domain;
            }
        }

        return array_values(array_unique($domains));
    }

    /** @return array{data:array<int,array<string,mixed>>,meta:array<string,mixed>} */
    public function pending(User $user, ?string $domain, int $page, int $perPage, string $assignment = 'all'): array
    {
        $delegatedDomains = $this->activeDelegatedDomains($user);

        if ($domain !== null) {
            abort_unless(isset(self::SOURCES[$domain]), 422);
            $allowed = ExplicitPermission::allows($user, self::SOURCES[$domain]['permission'])
                || in_array($domain, $delegatedDomains, true);
            abort_unless($allowed, 403);
        }

        $limit = $page * $perPage;
        $items = collect();
        $counts = [];

        foreach (self::SOURCES as $key => $source) {
            if ($domain !== null && $domain !== $key) continue;
            if (! ExplicitPermission::allows($user, $source['permission']) && ! in_array($key, $delegatedDomains, true)) continue;

            $stateColumn = $source['state'] ?? 'status';
            $query = DB::table($source['table'])->select($source['table'].'.*')
                ->where($source['table'].'.'.$stateColumn, $source['status']);
            if ($key === 'media_quality') {
                $query->where('media_assets.status', 'ready')->whereNull('media_assets.deleted_at');
            }
            if ($source['allow_null_owner'] ?? false) {
                $query->where(function ($owners) use ($source, $user): void {
                    $owners->whereNull($source['table'].'.'.$source['owner'])
                        ->orWhere($source['table'].'.'.$source['owner'], '<>', $user->getKey());
                });
            } else {
                $query->whereNotNull($source['table'].'.'.$source['owner'])
                    ->where($source['table'].'.'.$source['owner'], '<>', $user->getKey());
            }
            if ($key === 'budgets') {
                $query->join('finance_budget_scopes as scopes', 'scopes.id', '=', 'finance_budget_versions.scope_id')
                    ->addSelect('scopes.period as budget_period', 'scopes.category as budget_category', 'scopes.currency as budget_currency');
            }
            $query->leftJoin('admin_approval_assignments as assignment', function ($join) use ($key, $source): void {
                $join->on('assignment.subject_id', '=', $source['table'].'.id')->where('assignment.domain', '=', $key);
            })->leftJoin('users as assigned_reviewer', 'assigned_reviewer.id', '=', 'assignment.assigned_to')
                ->addSelect([
                    'assignment.assigned_to as assignment_user_id', 'assignment.assigned_by as assignment_actor_id',
                    'assignment.updated_at as assignment_updated_at',
                    'assigned_reviewer.first_name as assignment_first_name', 'assigned_reviewer.last_name as assignment_last_name',
                    'assigned_reviewer.email as assignment_email',
                ]);
            if ($assignment === 'mine') $query->where('assignment.assigned_to', $user->getKey());
            elseif ($assignment === 'unassigned') $query->whereNull('assignment.assigned_to');
            $counts[$key] = (clone $query)->count();
            $rows = $query->orderByDesc($source['table'].'.'.$source['date'])->orderByDesc($source['table'].'.id')->limit($limit)->get();
            foreach ($rows as $row) $items->push($this->normalize($key, $source, $row));
        }

        $policies = \Illuminate\Support\Facades\Schema::hasTable('admin_approval_policies')
            ? DB::table('admin_approval_policies')->where('is_active', true)->get()->keyBy('domain')
            : collect();

        $items = $items->map(function (array $item) use ($policies): array {
            $policy = $policies->get($item['domain']);
            if ($policy && ! empty($item['submitted_at'])) {
                $dueAt = \Illuminate\Support\Carbon::parse((string) $item['submitted_at'], 'UTC')->addHours((int) $policy->default_sla_hours);
                $item['sla_hours'] = (int) $policy->default_sla_hours;
                $item['sla_due_at'] = $dueAt->toIso8601String();
                $item['is_sla_breached'] = $dueAt->isPast();
            }

            return $item;
        })->sort(function (array $left, array $right): int {
            $dateOrder = strcmp((string) $right['submitted_at'], (string) $left['submitted_at']);
            return $dateOrder !== 0 ? $dateOrder : strcmp($right['id'], $left['id']);
        })->values();

        $total = array_sum($counts);
        return [
            'data' => $items->slice(($page - 1) * $perPage, $perPage)->values()->all(),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
                'counts_by_domain' => $counts,
                'page_limit' => 20,
            ],
        ];
    }

    /** @return array<int,array{id:int,name:string}> */
    public function reviewers(User $actor, string $domain, ?string $search): array
    {
        abort_unless(isset(self::SOURCES[$domain]), 422);
        $permission = self::SOURCES[$domain]['permission'];
        abort_unless(ExplicitPermission::allows($actor, $permission), 403);

        $query = User::query()->where('status', 1)->where('is_banned', 0)
            ->whereHas('roles', fn ($roles) => $roles->where('roles.is_admin_role', true)->where('roles.is_active', true));
        if ($search !== null && trim($search) !== '') {
            $term = '%'.addcslashes(trim($search), '%_\\').'%';
            $query->where(fn ($users) => $users->where('first_name', 'like', $term)->orWhere('last_name', 'like', $term)->orWhere('email', 'like', $term));
        }

        return $query->orderBy('first_name')->orderBy('id')->limit(250)->get(['id', 'first_name', 'last_name', 'email'])
            ->filter(fn (User $candidate): bool => ExplicitPermission::allows($candidate, $permission))
            ->take(50)
            ->map(fn (User $candidate): array => [
                'id' => (int) $candidate->getKey(),
                'name' => trim($candidate->first_name.' '.$candidate->last_name) ?: $candidate->email,
            ])->values()->all();
    }

    public function assign(User $actor, string $domain, string $subjectId, ?int $assigneeId, AdminAuditLogger $audit): array
    {
        abort_unless(isset(self::SOURCES[$domain]), 422);
        $source = self::SOURCES[$domain];
        $delegated = in_array($domain, $this->activeDelegatedDomains($actor), true);
        abort_unless(ExplicitPermission::allows($actor, $source['permission']) || $delegated, 403);
        abort_if($subjectId === '' || strlen($subjectId) > 64, 422);

        return DB::transaction(function () use ($actor, $domain, $subjectId, $assigneeId, $source, $audit): array {
            $stateColumn = $source['state'] ?? 'status';
            $record = DB::table($source['table'])->where('id', $subjectId)->lockForUpdate()->first();
            abort_unless($record !== null && $record->{$stateColumn} === $source['status'], 409, 'This item is no longer awaiting a decision.');
            if ($domain === 'media_quality') {
                abort_unless($record->status === 'ready' && $record->deleted_at === null, 409, 'This asset is no longer awaiting quality review.');
            }

            $current = DB::table('admin_approval_assignments')
                ->where('domain', $domain)->where('subject_id', $subjectId)->lockForUpdate()->first();
            $before = $current ? ['assigned_to' => (int) $current->assigned_to] : null;
            $assignee = null;
            if ($assigneeId !== null) {
                $assignee = User::query()->whereKey($assigneeId)->where('status', 1)->where('is_banned', 0)->lockForUpdate()->first();
                abort_unless($assignee && $assignee->roles()->where('roles.is_admin_role', true)->where('roles.is_active', true)->exists(), 422, 'Choose active administrative staff.');
                abort_unless(ExplicitPermission::allows($assignee, $source['permission']), 422, 'The selected staff member cannot review this domain.');
                $ownerId = $record->{$source['owner']} ?? null;
                abort_if($ownerId !== null && (int) $ownerId === $assigneeId, 422, 'The submitter cannot review their own item.');
            }

            $after = $assigneeId === null ? null : ['assigned_to' => $assigneeId];
            if ($before === $after) {
                return ['domain' => $domain, 'subject_id' => $subjectId, 'assigned_to' => $assigneeId];
            }

            $now = now('UTC');
            if ($assigneeId === null) {
                if ($current) DB::table('admin_approval_assignments')->where('id', $current->id)->delete();
            } elseif ($current) {
                DB::table('admin_approval_assignments')->where('id', $current->id)->update([
                    'assigned_to' => $assigneeId, 'assigned_by' => $actor->getKey(), 'updated_at' => $now,
                ]);
            } else {
                DB::table('admin_approval_assignments')->insert([
                    'id' => (string) Str::uuid7(), 'domain' => $domain, 'subject_id' => $subjectId,
                    'assigned_to' => $assigneeId, 'assigned_by' => $actor->getKey(), 'created_at' => $now, 'updated_at' => $now,
                ]);
            }

            $audit->record($actor, 'admin.approval.assignment_changed', 'admin_approval_assignment', $domain.':'.$subjectId, $before, $after);
            if ($assignee !== null && (int) $assignee->getKey() !== (int) $actor->getKey()
                && (int) ($current->assigned_to ?? 0) !== $assigneeId) {
                $assignee->notify(new AdminApprovalAssignmentNotification($source['type'], $source['route']));
            }

            return ['domain' => $domain, 'subject_id' => $subjectId, 'assigned_to' => $assigneeId];
        }, 3);
    }

    /** @return array{domain:string,subject_id:string,events:array<int,array<string,mixed>>} */
    public function assignmentHistory(User $actor, string $domain, string $subjectId): array
    {
        abort_unless(isset(self::SOURCES[$domain]), 422);
        $source = self::SOURCES[$domain];
        $delegated = in_array($domain, $this->activeDelegatedDomains($actor), true);
        abort_unless(ExplicitPermission::allows($actor, $source['permission']) || $delegated, 403);
        abort_if($subjectId === '' || strlen($subjectId) > 64, 422);

        $stateColumn = $source['state'] ?? 'status';
        $item = DB::table($source['table'])->where('id', $subjectId)->first([$stateColumn, $source['owner']]);
        abort_unless($item !== null && $item->{$stateColumn} === $source['status'], 404);
        if ($domain === 'media_quality') {
            $media = DB::table('media_assets')->where('id', $subjectId)->whereNull('deleted_at')->where('status', 'ready')->exists();
            abort_unless($media, 404);
        }
        $ownerId = $item->{$source['owner']} ?? null;
        if ($source['allow_null_owner'] ?? false) {
            abort_if($ownerId !== null && (int) $ownerId === (int) $actor->getKey(), 404);
        } else {
            abort_unless($ownerId !== null && (int) $ownerId !== (int) $actor->getKey(), 404);
        }

        $logs = DB::table('admin_audit_logs as logs')
            ->leftJoin('users as actors', 'actors.id', '=', 'logs.actor_id')
            ->where('logs.action', 'admin.approval.assignment_changed')
            ->where('logs.resource_type', 'admin_approval_assignment')
            ->where('logs.resource_id', $domain.':'.$subjectId)
            ->orderByDesc('logs.id')
            ->limit(100)
            ->get(['logs.id', 'logs.before_values', 'logs.after_values', 'logs.created_at', 'actors.first_name', 'actors.last_name', 'actors.email'])
            ->reverse()->values();

        $reviewerIds = $logs->flatMap(function (object $log): array {
            $before = is_array($log->before_values) ? $log->before_values : json_decode((string) $log->before_values, true);
            $after = is_array($log->after_values) ? $log->after_values : json_decode((string) $log->after_values, true);
            return array_values(array_filter([(int) ($before['assigned_to'] ?? 0), (int) ($after['assigned_to'] ?? 0)]));
        })->unique()->values();
        $reviewerNames = $reviewerIds->isEmpty() ? collect() : User::query()->whereIn('id', $reviewerIds)
            ->get(['id', 'first_name', 'last_name', 'email'])
            ->mapWithKeys(fn (User $reviewer): array => [(int) $reviewer->getKey() => trim($reviewer->first_name.' '.$reviewer->last_name) ?: $reviewer->email]);

        $events = $logs->map(function (object $log) use ($reviewerNames): array {
            $before = is_array($log->before_values) ? $log->before_values : json_decode((string) $log->before_values, true);
            $after = is_array($log->after_values) ? $log->after_values : json_decode((string) $log->after_values, true);
            $fromId = isset($before['assigned_to']) ? (int) $before['assigned_to'] : null;
            $toId = isset($after['assigned_to']) ? (int) $after['assigned_to'] : null;
            $action = $toId === null ? 'unassigned' : ($fromId === null ? 'assigned' : 'reassigned');

            return [
                'id' => (int) $log->id,
                'action' => $action,
                'from_reviewer' => $fromId === null ? null : $reviewerNames->get($fromId, 'Former staff member'),
                'to_reviewer' => $toId === null ? null : $reviewerNames->get($toId, 'Former staff member'),
                'actor' => trim(($log->first_name ?? '').' '.($log->last_name ?? '')) ?: ($log->email ?? 'System'),
                'created_at' => $log->created_at,
            ];
        })->all();

        return ['domain' => $domain, 'subject_id' => $subjectId, 'events' => $events];
    }

    /** @param array<string,mixed> $source
     *  @return array<string,mixed>
     */
    private function normalize(string $domain, array $source, object $row): array
    {
        $title = $source['type'].' #'.$row->id;
        $summary = null;

        switch ($domain) {
            case 'content':
                $snapshot = is_array($row->snapshot ?? null) ? $row->snapshot : json_decode((string) ($row->snapshot ?? ''), true);
                $title = trim((string) ($snapshot['name'] ?? '')) ?: $title;
                $summary = sprintf('%s · revision %s', ucfirst((string) $row->content_type), $row->revision);
                break;
            case 'acquisition':
                $title = $row->content_title ?: $title;
                $summary = sprintf('%s acquisition opportunity', ucfirst((string) $row->content_type));
                break;
            case 'media':
                $summary = sprintf('%s · %s', ucfirst((string) $row->content_type), (string) $row->content_id);
                break;
            case 'media_quality':
                $title = trim((string) ($row->display_name ?? '')) ?: (trim((string) ($row->original_name ?? '')) ?: $title);
                $summary = ucfirst((string) ($row->category ?? 'video')).' · ready for manual quality review';
                break;
            case 'campaigns':
                $title = $row->name ?: $title;
                $summary = trim(ucfirst((string) $row->kind).' campaign'.($row->channel ? ' · '.$row->channel : ''));
                break;
            case 'refunds':
                $summary = number_format(((int) $row->amount_minor) / 100, 2).' '.strtoupper((string) $row->currency);
                break;
            case 'expenses':
                $title = $row->supplier_name ?: $title;
                $summary = trim(ucfirst((string) $row->category).' · '.number_format(((int) $row->amount_minor) / 100, 2).' '.strtoupper((string) $row->currency));
                break;
            case 'budgets':
                $summary = trim($row->budget_period.' · '.ucfirst($row->budget_category).' · '.number_format(((int) $row->amount_minor) / 100, 2).' '.strtoupper($row->budget_currency));
                break;
            case 'partners':
                $title = $row->display_name ?: $row->legal_name ?: $title;
                $summary = ucfirst((string) $row->partner_type).' partner onboarding';
                break;
            case 'pages':
                $title = $row->name ?: $row->slug ?: $title;
                $summary = ucfirst((string) $row->operation).' page publication';
                break;
            case 'faqs':
                $title = $row->question ?: $title;
                $summary = ucfirst((string) $row->operation).' FAQ revision';
                break;
            case 'blogs':
                $title = $row->title ?: $title;
                $summary = ucfirst((string) $row->operation).' blog publication';
                break;
            case 'advertising':
                $snapshot = is_array($row->snapshot ?? null) ? $row->snapshot : json_decode((string) ($row->snapshot ?? ''), true);
                $title = trim((string) ($snapshot['name'] ?? '')) ?: $title;
                $summary = ucfirst((string) $row->operation).' VAST campaign change';
                break;
            case 'privacy':
                $summary = $row->request_type === 'access_export' ? 'Customer data access request' : 'Account deletion request';
                break;
            case 'subscription_adjustments':
                $title = ucfirst(str_replace('_', ' ', (string) $row->adjustment_type)).' · '.$row->days.' days';
                $summary = trim((string) $row->reason);
                break;
        }

        $stateColumn = $source['state'] ?? 'status';
        return [
            'id' => $domain.':'.$row->id,
            'subject_id' => (string) $row->id,
            'domain' => $domain,
            'type' => $source['type'],
            'title' => $title,
            'summary' => $summary,
            'status' => (string) $row->{$stateColumn},
            'submitted_at' => (string) ($row->{$source['date']} ?? ''),
            'href' => $source['route'],
            'assignment' => ($row->assignment_user_id ?? null) === null ? null : [
                'user_id' => (int) $row->assignment_user_id,
                'name' => trim(($row->assignment_first_name ?? '').' '.($row->assignment_last_name ?? '')) ?: ($row->assignment_email ?? 'Administrative reviewer'),
                'assigned_at' => $row->assignment_updated_at,
            ],
        ];
    }
}
