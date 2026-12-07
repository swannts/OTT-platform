<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminFinanceBudgetController extends Controller
{
    private const CATEGORIES = 'content_acquisition,infrastructure,marketing,operations';

    public function index(Request $request): JsonResponse
    {
        $this->authorizeBudget($request, 'finance.budgets.view');
        $filters = $request->validate([
            'period' => ['sometimes', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'category' => ['sometimes', 'in:'.self::CATEGORIES],
            'currency' => ['sometimes', 'regex:/^[A-Za-z]{3}$/'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('finance_budget_versions as versions')
            ->join('finance_budget_scopes as scopes', 'scopes.id', '=', 'versions.scope_id')
            ->leftJoin('users as submitter', 'submitter.id', '=', 'versions.submitted_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'versions.reviewed_by')
            ->select([
                'versions.id', 'versions.scope_id', 'versions.revision', 'versions.amount_minor', 'versions.status',
                'versions.submission_reason', 'versions.submitted_by', 'versions.reviewed_by', 'versions.reviewed_at',
                'versions.decision_reason', 'versions.created_at', 'scopes.period', 'scopes.category', 'scopes.currency',
                'submitter.first_name as submitter_first_name', 'submitter.last_name as submitter_last_name',
                'submitter.email as submitter_email', 'reviewer.first_name as reviewer_first_name',
                'reviewer.last_name as reviewer_last_name', 'reviewer.email as reviewer_email',
            ]);
        if (isset($filters['period'])) $query->where('scopes.period', $filters['period']);
        if (isset($filters['category'])) $query->where('scopes.category', $filters['category']);
        if (isset($filters['currency'])) $query->where('scopes.currency', strtoupper($filters['currency']));

        $page = $query->orderByDesc('scopes.period')->orderBy('scopes.category')->orderByDesc('versions.revision')
            ->paginate($filters['per_page'] ?? 25);
        $versions = $page->items();
        $periods = collect($versions)->pluck('period')->unique()->sort()->values();
        $categories = collect($versions)->pluck('category')->unique()->values();
        $currencies = collect($versions)->pluck('currency')->unique()->values();
        $claimTotals = collect();
        if ($periods->isNotEmpty()) {
            $from = $periods->first().'-01';
            $until = date('Y-m-d', strtotime($periods->last().'-01 +1 month'));
            $claimTotals = DB::table('finance_expense_claims')->whereIn('category', $categories)
                ->whereIn('currency', $currencies)->where('incurred_on', '>=', $from)->where('incurred_on', '<', $until)
                ->select('category', 'currency', 'status')->selectRaw("DATE_FORMAT(incurred_on, '%Y-%m') as period, SUM(amount_minor) as total_minor")
                ->groupBy('category', 'currency', 'status')->groupByRaw("DATE_FORMAT(incurred_on, '%Y-%m')")->get()
                ->keyBy(fn (object $row): string => $row->period.'|'.$row->category.'|'.$row->currency.'|'.$row->status);
        }
        $items = collect($versions)->map(function (object $version) use ($claimTotals): array {
            $approvedKey = $version->period.'|'.$version->category.'|'.$version->currency.'|approved';
            $pendingKey = $version->period.'|'.$version->category.'|'.$version->currency.'|pending_approval';
            return [
                'id' => $version->id, 'scope_id' => $version->scope_id, 'revision' => (int) $version->revision,
                'period' => $version->period, 'category' => $version->category, 'currency' => $version->currency,
                'amount_minor' => (string) $version->amount_minor, 'status' => $version->status,
                'approved_claims_minor' => (string) ($claimTotals->get($approvedKey)->total_minor ?? 0),
                'pending_claims_minor' => (string) ($claimTotals->get($pendingKey)->total_minor ?? 0),
                'submission_reason' => $version->submission_reason, 'submitted_by' => (int) $version->submitted_by,
                'submitter_name' => trim(($version->submitter_first_name ?? '').' '.($version->submitter_last_name ?? '')) ?: $version->submitter_email,
                'reviewed_by' => $version->reviewed_by ? (int) $version->reviewed_by : null,
                'reviewer_name' => trim(($version->reviewer_first_name ?? '').' '.($version->reviewer_last_name ?? '')) ?: $version->reviewer_email,
                'reviewed_at' => $version->reviewed_at, 'decision_reason' => $version->decision_reason,
                'created_at' => $version->created_at,
            ];
        });

        return response()->json([
            'data' => $items, 'current_page' => $page->currentPage(), 'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(), 'total' => $page->total(),
            'basis' => 'approved_and_pending_claims_are_claims_not_paid_expenses',
        ]);
    }

    public function store(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizeBudget($request, 'finance.budgets.manage');
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
            'category' => ['required', 'in:'.self::CATEGORIES],
            'currency' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
            'submission_reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $data['currency'] = strtoupper($data['currency']);
        $data['amount_minor'] = (int) $data['amount_minor'];
        $data['submission_reason'] = trim($data['submission_reason']);
        $idempotency = strtolower($data['idempotency_key']);
        $hash = hash('sha256', json_encode(array_intersect_key($data, array_flip(['period', 'category', 'currency', 'amount_minor', 'submission_reason'])), JSON_THROW_ON_ERROR));
        $existing = DB::table('finance_budget_versions')->where('idempotency_key', $idempotency)->first();
        if ($existing) return $this->replayOrConflict($existing, $request, $hash);

        try {
            $version = DB::transaction(function () use ($data, $idempotency, $hash, $request, $audit): object {
                $now = now();
                $scopeId = (string) Str::uuid7();
                DB::table('finance_budget_scopes')->insertOrIgnore([
                    'id' => $scopeId, 'period' => $data['period'], 'category' => $data['category'],
                    'currency' => $data['currency'], 'next_revision' => 1, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $scope = DB::table('finance_budget_scopes')->where('period', $data['period'])
                    ->where('category', $data['category'])->where('currency', $data['currency'])->lockForUpdate()->first();
                abort_if(DB::table('finance_budget_versions')->where('scope_id', $scope->id)->where('status', 'pending_approval')->exists(), 409, 'A budget revision for this period and category is already awaiting review.');
                $revision = (int) $scope->next_revision;
                $id = (string) Str::uuid7();
                DB::table('finance_budget_versions')->insert([
                    'id' => $id, 'scope_id' => $scope->id, 'revision' => $revision,
                    'amount_minor' => $data['amount_minor'], 'status' => 'pending_approval',
                    'submission_reason' => $data['submission_reason'], 'idempotency_key' => $idempotency,
                    'request_hash' => $hash, 'submitted_by' => $request->user()->id,
                    'created_at' => $now, 'updated_at' => $now,
                ]);
                DB::table('finance_budget_scopes')->where('id', $scope->id)->update(['next_revision' => $revision + 1, 'updated_at' => $now]);
                $audit->record($request->user(), 'finance.budget_revision.submitted', 'finance_budget_version', $id, null, [
                    'period' => $data['period'], 'category' => $data['category'], 'currency' => $data['currency'],
                    'amount_minor' => $data['amount_minor'], 'revision' => $revision, 'reason' => $data['submission_reason'],
                ]);

                return DB::table('finance_budget_versions')->where('id', $id)->first();
            });
        } catch (QueryException $exception) {
            $replay = DB::table('finance_budget_versions')->where('idempotency_key', $idempotency)->first();
            if ($replay) return $this->replayOrConflict($replay, $request, $hash);
            throw $exception;
        }

        return response()->json(['data' => ['id' => $version->id, 'revision' => (int) $version->revision, 'status' => $version->status], 'idempotent_replay' => false], 201);
    }

    public function review(Request $request, string $versionId, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizeBudget($request, 'finance.budgets.approve');
        abort_unless(Str::isUuid($versionId), 404);
        $data = $request->validate(['decision' => ['required', 'in:approve,reject'], 'reason' => ['required', 'string', 'min:5', 'max:1000']]);
        $version = DB::transaction(function () use ($versionId, $data, $request, $audit): object {
            $candidate = DB::table('finance_budget_versions')->where('id', $versionId)->first();
            abort_if(! $candidate, 404);
            $scope = DB::table('finance_budget_scopes')->where('id', $candidate->scope_id)->lockForUpdate()->first();
            $row = DB::table('finance_budget_versions')->where('id', $versionId)->lockForUpdate()->first();
            abort_unless((int) $row->submitted_by !== (int) $request->user()->id, 403, 'Budget revisions require an independent reviewer.');
            abort_unless($row->status === 'pending_approval', 409, 'This budget revision has already been reviewed.');
            abort_unless((int) $row->revision === (int) $scope->next_revision - 1, 409, 'A newer budget revision exists; review the latest revision instead.');
            $now = now();
            $status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            if ($status === 'approved') {
                DB::table('finance_budget_versions')->where('scope_id', $scope->id)->where('status', 'approved')
                    ->update(['status' => 'superseded', 'updated_at' => $now]);
            }
            DB::table('finance_budget_versions')->where('id', $versionId)->update([
                'status' => $status, 'reviewed_by' => $request->user()->id, 'reviewed_at' => $now,
                'decision_reason' => trim($data['reason']), 'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'finance.budget_revision.'.$status, 'finance_budget_version', $versionId,
                ['status' => $row->status], ['status' => $status, 'reviewed_by' => $request->user()->id, 'reason' => trim($data['reason'])]);

            return DB::table('finance_budget_versions')->where('id', $versionId)->first();
        });

        return response()->json(['data' => ['id' => $version->id, 'revision' => (int) $version->revision, 'status' => $version->status, 'decision_reason' => $version->decision_reason]]);
    }

    private function authorizeBudget(Request $request, string $permission): void
    {
        abort_unless(ExplicitPermission::allows($request->user(), $permission), 403);
    }

    private function replayOrConflict(object $existing, Request $request, string $hash): JsonResponse
    {
        abort_unless((int) $existing->submitted_by === (int) $request->user()->id && hash_equals($existing->request_hash, $hash), 409, 'This idempotency key is already bound to another budget revision.');

        return response()->json(['data' => ['id' => $existing->id, 'revision' => (int) $existing->revision, 'status' => $existing->status], 'idempotent_replay' => true]);
    }
}
