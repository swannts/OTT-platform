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

final class AdminFinanceExpenseController extends Controller
{
    public function summary(Request $request): JsonResponse
    {
        $this->authorizeFinanceExpense($request, 'finance.expenses.view');
        $rows = DB::table('finance_expense_claims')->where('status', 'approved')
            ->select('currency')->selectRaw('COUNT(*) as approved_claim_count, SUM(amount_minor) as approved_claims_minor')
            ->groupBy('currency')->orderBy('currency')->get();

        return response()->json(['data' => [
            'pending_approval' => DB::table('finance_expense_claims')->where('status', 'pending_approval')->count(),
            'rejected' => DB::table('finance_expense_claims')->where('status', 'rejected')->count(),
            'approved_claims' => $rows,
            'basis' => 'approved_claims_not_payment_or_accounting_postings',
        ]]);
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeFinanceExpense($request, 'finance.expenses.view');
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:160'],
            'category' => ['sometimes', 'in:content_acquisition,infrastructure,marketing,operations'],
            'status' => ['sometimes', 'in:pending_approval,approved,rejected'],
            'currency' => ['sometimes', 'regex:/^[A-Za-z]{3}$/'],
            'from' => ['sometimes', 'date'],
            'to' => ['sometimes', 'date', 'after_or_equal:from'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = DB::table('finance_expense_claims as claims')
            ->leftJoin('users as submitter', 'submitter.id', '=', 'claims.submitted_by')
            ->leftJoin('users as reviewer', 'reviewer.id', '=', 'claims.reviewed_by')
            ->select([
                'claims.id', 'claims.supplier_name', 'claims.supplier_invoice_number', 'claims.category',
                'claims.description', 'claims.amount_minor', 'claims.currency', 'claims.incurred_on',
                'claims.evidence_reference', 'claims.submission_reason', 'claims.status', 'claims.submitted_by',
                'claims.reviewed_by', 'claims.reviewed_at', 'claims.decision_reason', 'claims.created_at',
                'submitter.first_name as submitter_first_name', 'submitter.last_name as submitter_last_name',
                'submitter.email as submitter_email', 'reviewer.first_name as reviewer_first_name',
                'reviewer.last_name as reviewer_last_name', 'reviewer.email as reviewer_email',
            ]);
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('claims.supplier_name', 'like', $term)
                ->orWhere('claims.supplier_invoice_number', 'like', $term)
                ->orWhere('claims.evidence_reference', 'like', $term));
        }
        foreach (['category', 'status'] as $field) {
            if (isset($filters[$field])) $query->where('claims.'.$field, $filters[$field]);
        }
        if (isset($filters['currency'])) $query->where('claims.currency', strtoupper($filters['currency']));
        if (isset($filters['from'])) $query->whereDate('claims.incurred_on', '>=', $filters['from']);
        if (isset($filters['to'])) $query->whereDate('claims.incurred_on', '<=', $filters['to']);

        return response()->json($query->orderByDesc('claims.incurred_on')->orderByDesc('claims.created_at')->paginate($filters['per_page'] ?? 25));
    }

    public function store(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizeFinanceExpense($request, 'finance.expenses.manage');
        $data = $request->validate([
            'supplier_name' => ['required', 'string', 'max:160'],
            'supplier_invoice_number' => ['required', 'string', 'max:120'],
            'category' => ['required', 'in:content_acquisition,infrastructure,marketing,operations'],
            'description' => ['required', 'string', 'min:5', 'max:5000'],
            'amount_minor' => ['required', 'integer', 'min:1', 'max:9223372036854775807'],
            'currency' => ['required', 'regex:/^[A-Za-z]{3}$/'],
            'incurred_on' => ['required', 'date_format:Y-m-d'],
            'evidence_reference' => ['required', 'string', 'min:3', 'max:255'],
            'submission_reason' => ['required', 'string', 'min:5', 'max:1000'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $data['supplier_name'] = trim($data['supplier_name']);
        $data['supplier_invoice_number'] = trim($data['supplier_invoice_number']);
        $data['amount_minor'] = (int) $data['amount_minor'];
        $data['currency'] = strtoupper($data['currency']);
        $data['description'] = trim($data['description']);
        $data['evidence_reference'] = trim($data['evidence_reference']);
        $data['submission_reason'] = trim($data['submission_reason']);
        $requestHash = hash('sha256', json_encode(array_intersect_key($data, array_flip([
            'supplier_name', 'supplier_invoice_number', 'category', 'description', 'amount_minor',
            'currency', 'incurred_on', 'evidence_reference', 'submission_reason',
        ])), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $idempotency = strtolower($data['idempotency_key']);
        $existing = DB::table('finance_expense_claims')->where('idempotency_key', $idempotency)->first();
        if ($existing) {
            abort_unless((int) $existing->submitted_by === (int) $request->user()->id && hash_equals($existing->request_hash, $requestHash), 409, 'This idempotency key is already bound to a different expense claim.');

            return response()->json(['data' => $this->present($existing), 'idempotent_replay' => true]);
        }
        $invoiceKey = hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', $data['supplier_name'])).'|'.mb_strtolower($data['supplier_invoice_number']));
        abort_if(DB::table('finance_expense_claims')->where('supplier_invoice_key', $invoiceKey)->exists(), 409, 'A claim for this supplier invoice already exists.');

        try {
            $claim = DB::transaction(function () use ($data, $request, $audit, $requestHash, $idempotency, $invoiceKey): object {
                $id = (string) Str::uuid7();
                $now = now();
                DB::table('finance_expense_claims')->insert([
                    'id' => $id, 'supplier_name' => $data['supplier_name'], 'supplier_invoice_number' => $data['supplier_invoice_number'],
                    'supplier_invoice_key' => $invoiceKey, 'category' => $data['category'], 'description' => $data['description'],
                    'amount_minor' => (int) $data['amount_minor'], 'currency' => $data['currency'], 'incurred_on' => $data['incurred_on'],
                    'evidence_reference' => $data['evidence_reference'], 'submission_reason' => $data['submission_reason'],
                    'status' => 'pending_approval', 'idempotency_key' => $idempotency, 'request_hash' => $requestHash,
                    'submitted_by' => $request->user()->id, 'created_at' => $now, 'updated_at' => $now,
                ]);
                $audit->record($request->user(), 'finance.expense_claim.submitted', 'finance_expense_claim', $id, null, [
                    'category' => $data['category'], 'amount_minor' => (int) $data['amount_minor'], 'currency' => $data['currency'],
                    'invoice_reference_hash' => $invoiceKey, 'status' => 'pending_approval', 'reason' => $data['submission_reason'],
                ]);

                return DB::table('finance_expense_claims')->where('id', $id)->first();
            });
        } catch (QueryException $exception) {
            $replay = DB::table('finance_expense_claims')->where('idempotency_key', $idempotency)->first();
            if ($replay && (int) $replay->submitted_by === (int) $request->user()->id && hash_equals($replay->request_hash, $requestHash)) {
                return response()->json(['data' => $this->present($replay), 'idempotent_replay' => true]);
            }
            if (DB::table('finance_expense_claims')->where('supplier_invoice_key', $invoiceKey)->exists()) {
                abort(409, 'A claim for this supplier invoice already exists.');
            }
            throw $exception;
        }

        return response()->json(['data' => $this->present($claim), 'idempotent_replay' => false], 201);
    }

    public function review(Request $request, string $claim, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizeFinanceExpense($request, 'finance.expenses.approve');
        abort_unless(Str::isUuid($claim), 404);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        $item = DB::transaction(function () use ($claim, $data, $request, $audit): object {
            $row = DB::table('finance_expense_claims')->where('id', $claim)->lockForUpdate()->first();
            abort_if(! $row, 404);
            abort_unless((int) $row->submitted_by !== (int) $request->user()->id, 403, 'Expense claims require an independent reviewer.');
            abort_if($row->status !== 'pending_approval', 409, 'This expense claim has already been reviewed.');
            $status = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            $reviewedAt = now();
            DB::table('finance_expense_claims')->where('id', $claim)->update([
                'status' => $status, 'reviewed_by' => $request->user()->id, 'reviewed_at' => $reviewedAt,
                'decision_reason' => trim($data['reason']), 'updated_at' => $reviewedAt,
            ]);
            $audit->record($request->user(), 'finance.expense_claim.'.$status, 'finance_expense_claim', $claim,
                ['status' => $row->status, 'reviewed_by' => null], ['status' => $status, 'reviewed_by' => $request->user()->id, 'reason' => trim($data['reason'])]);

            return DB::table('finance_expense_claims')->where('id', $claim)->first();
        });

        return response()->json(['data' => $this->present($item)]);
    }

    private function authorizeFinanceExpense(Request $request, string $permission): void
    {
        abort_unless(ExplicitPermission::allows($request->user(), $permission), 403);
    }

    private function present(object $claim): array
    {
        return [
            'id' => $claim->id, 'supplier_name' => $claim->supplier_name,
            'supplier_invoice_number' => $claim->supplier_invoice_number, 'category' => $claim->category,
            'description' => $claim->description, 'amount_minor' => (string) $claim->amount_minor,
            'currency' => $claim->currency, 'incurred_on' => $claim->incurred_on,
            'evidence_reference' => $claim->evidence_reference, 'submission_reason' => $claim->submission_reason,
            'status' => $claim->status, 'submitted_by' => (int) $claim->submitted_by,
            'reviewed_by' => $claim->reviewed_by ? (int) $claim->reviewed_by : null,
            'reviewed_at' => $claim->reviewed_at, 'decision_reason' => $claim->decision_reason,
            'created_at' => $claim->created_at,
        ];
    }
}
