<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Finance\FinanceAccountingService;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminFinanceAccountingController extends Controller
{
    public function overview(Request $request, FinanceAccountingService $accounting): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.view'), 403);
        $accounting->ensureDefaultChart();

        $period = $request->string('period')->toString() ?: now('UTC')->format('Y-m');
        $trialBalance = DB::table('finance_gl_entries as e')
            ->join('finance_gl_accounts as a', 'a.code', '=', 'e.account_code')
            ->where('e.period', $period)
            ->groupBy('a.code', 'a.name', 'a.account_type', 'e.currency')
            ->selectRaw('a.code, a.name, a.account_type, e.currency, SUM(e.debit_minor) as total_debit_minor, SUM(e.credit_minor) as total_credit_minor')
            ->orderBy('a.code')
            ->get();

        $budgetVsActual = DB::table('finance_budget_scopes as s')
            ->join('finance_budget_versions as v', function ($join): void {
                $join->on('v.scope_id', '=', 's.id')->where('v.status', '=', 'approved');
            })
            ->where('s.period', $period)
            ->get(['s.category', 's.currency', 'v.amount_minor as budget_minor'])
            ->map(function (object $row) use ($period): object {
                $paid = (int) DB::table('finance_expense_claims')
                    ->where('category', $row->category)
                    ->where('currency', $row->currency)
                    ->where('status', 'approved')
                    ->whereNotNull('paid_at')
                    ->whereRaw("DATE_FORMAT(incurred_on, '%Y-%m') = ?", [$period])
                    ->sum('amount_minor');
                $approvedUnpaid = (int) DB::table('finance_expense_claims')
                    ->where('category', $row->category)
                    ->where('currency', $row->currency)
                    ->where('status', 'approved')
                    ->whereNull('paid_at')
                    ->whereRaw("DATE_FORMAT(incurred_on, '%Y-%m') = ?", [$period])
                    ->sum('amount_minor');

                return (object) [
                    'category' => $row->category,
                    'currency' => $row->currency,
                    'budget_minor' => (int) $row->budget_minor,
                    'paid_actual_minor' => $paid,
                    'approved_unpaid_minor' => $approvedUnpaid,
                    'remaining_minor' => (int) $row->budget_minor - $paid,
                ];
            });

        return response()->json([
            'data' => [
                'period' => $period,
                'periods' => DB::table('finance_periods')->orderByDesc('period')->limit(24)->get(),
                'trial_balance' => $trialBalance,
                'budget_vs_actual' => $budgetVsActual,
                'accounts' => DB::table('finance_gl_accounts')->orderBy('code')->get(),
            ],
        ]);
    }

    public function transitionPeriod(Request $request, FinanceAccountingService $accounting, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.approve'), 403);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'action' => ['required', 'in:open,close,lock'],
            'notes' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $row = DB::transaction(function () use ($data, $request, $audit): object {
            $existing = DB::table('finance_periods')->where('period', $data['period'])->lockForUpdate()->first();
            $now = now('UTC');
            if ($existing && $existing->status === 'locked') {
                abort(409, 'Locked financial periods cannot be reopened or modified.');
            }
            $nextStatus = match ($data['action']) {
                'open' => 'open',
                'close' => 'closed',
                'lock' => 'locked',
            };
            if (! $existing) {
                $id = (string) Str::uuid7();
                DB::table('finance_periods')->insert([
                    'id' => $id,
                    'period' => $data['period'],
                    'status' => $nextStatus,
                    'closed_by' => in_array($nextStatus, ['closed', 'locked'], true) ? $request->user()->getKey() : null,
                    'closed_at' => in_array($nextStatus, ['closed', 'locked'], true) ? $now : null,
                    'locked_by' => $nextStatus === 'locked' ? $request->user()->getKey() : null,
                    'locked_at' => $nextStatus === 'locked' ? $now : null,
                    'notes' => $data['notes'] ?? null,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } else {
                DB::table('finance_periods')->where('id', $existing->id)->update([
                    'status' => $nextStatus,
                    'closed_by' => $nextStatus === 'closed' ? $request->user()->getKey() : $existing->closed_by,
                    'closed_at' => $nextStatus === 'closed' ? ($existing->closed_at ?? $now) : $existing->closed_at,
                    'locked_by' => $nextStatus === 'locked' ? $request->user()->getKey() : $existing->locked_by,
                    'locked_at' => $nextStatus === 'locked' ? $now : $existing->locked_at,
                    'notes' => $data['notes'] ?? $existing->notes,
                    'updated_at' => $now,
                ]);
            }
            $audit->record($request->user(), 'finance.period.transition', 'finance_period', $data['period'], ['status' => $existing->status ?? 'open'], ['status' => $nextStatus]);

            return DB::table('finance_periods')->where('period', $data['period'])->first();
        }, 3);

        return response()->json(['data' => $row]);
    }

    public function taxRules(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.view'), 403);

        return response()->json(['data' => DB::table('finance_tax_rules')->orderBy('code')->get()]);
    }

    public function saveTaxRule(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.manage'), 403);
        $data = $request->validate([
            'code' => ['required', 'string', 'max:64'],
            'name' => ['required', 'string', 'max:120'],
            'scope' => ['required', 'in:subscription,pay_per_view,advertising,general'],
            'rate_bps' => ['required', 'integer', 'min:0', 'max:10000'],
            'is_inclusive' => ['required', 'boolean'],
            'is_active' => ['required', 'boolean'],
            'effective_from' => ['sometimes', 'nullable', 'date'],
            'effective_to' => ['sometimes', 'nullable', 'date', 'after_or_equal:effective_from'],
        ]);

        $now = now('UTC');
        $existing = DB::table('finance_tax_rules')->where('code', $data['code'])->first();
        if ($existing) {
            DB::table('finance_tax_rules')->where('id', $existing->id)->update([
                ...$data,
                'updated_by' => $request->user()->getKey(),
                'updated_at' => $now,
            ]);
            $id = $existing->id;
        } else {
            $id = (string) Str::uuid7();
            DB::table('finance_tax_rules')->insert([
                ...$data,
                'id' => $id,
                'updated_by' => $request->user()->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }
        $audit->record($request->user(), 'finance.tax_rule.saved', 'finance_tax_rule', $id, $existing ? (array) $existing : null, $data);

        return response()->json(['data' => DB::table('finance_tax_rules')->where('id', $id)->first()]);
    }

    public function settlements(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.view'), 403);
        $batches = DB::table('finance_settlement_batches')->orderByDesc('created_at')
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return response()->json($batches);
    }

    public function importSettlement(Request $request, FinanceAccountingService $accounting): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.manage'), 403);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'reference_no' => ['required', 'string', 'max:120'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'store_id' => ['required', 'string', 'max:120'],
            'sandbox' => ['sometimes', 'boolean'],
            'lines' => ['required', 'array', 'min:1', 'max:500'],
            'lines.*.tran_id' => ['required', 'string', 'max:191'],
            'lines.*.bank_tran_id' => ['sometimes', 'nullable', 'string', 'max:191'],
            'lines.*.gross_minor' => ['required', 'integer', 'min:1'],
            'lines.*.gateway_fee_minor' => ['required', 'integer', 'min:0'],
            'lines.*.net_minor' => ['required', 'integer', 'min:0'],
            'lines.*.currency' => ['sometimes', 'string', 'size:3'],
            'lines.*.settled_at' => ['sometimes', 'nullable', 'date'],
        ]);

        $batch = $accounting->importSettlementBatch(
            $request->user(),
            $data['period'],
            trim($data['reference_no']),
            $data['currency'] ?? 'BDT',
            $data['lines'],
            $data['store_id'] ?? null,
            (bool) ($data['sandbox'] ?? false)
        );

        return response()->json(['data' => $batch], 201);
    }

    public function postSettlement(Request $request, string $batch, FinanceAccountingService $accounting): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.approve'), 403);

        return response()->json(['data' => $accounting->postSettlementBatchToGl($request->user(), $batch)]);
    }

    public function glEntries(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.view'), 403);
        $query = DB::table('finance_gl_entries as e')
            ->leftJoin('finance_gl_accounts as a', 'a.code', '=', 'e.account_code')
            ->select('e.*', 'a.name as account_name');
        if ($request->filled('period')) {
            $query->where('e.period', $request->string('period'));
        }
        if ($request->filled('account_code')) {
            $query->where('e.account_code', $request->string('account_code'));
        }

        return response()->json($query->orderByDesc('e.entry_date')->orderByDesc('e.created_at')->paginate(50));
    }

    public function postGlJournal(Request $request, FinanceAccountingService $accounting): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.manage'), 403);
        $data = $request->validate([
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'entry_date' => ['required', 'date'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'description' => ['required', 'string', 'min:3', 'max:500'],
            'lines' => ['required', 'array', 'min:2', 'max:20'],
            'lines.*.account_code' => ['required', 'string', 'max:32', 'exists:finance_gl_accounts,code'],
            'lines.*.debit_minor' => ['required', 'integer', 'min:0'],
            'lines.*.credit_minor' => ['required', 'integer', 'min:0'],
        ]);

        $accounting->postManualJournal($request->user(), $data['period'], $data['entry_date'], $data['currency'] ?? 'BDT', $data['description'], $data['lines']);

        return response()->json(['message' => 'Journal entry posted.'], 201);
    }

    public function documents(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.view'), 403);
        $query = DB::table('finance_ap_ar_documents');
        if ($request->filled('doc_type')) {
            $query->where('doc_type', $request->string('doc_type'));
        }
        if ($request->filled('status')) {
            $query->where('status', $request->string('status'));
        }

        return response()->json($query->orderByDesc('created_at')->paginate(25));
    }

    public function storeDocument(Request $request, FinanceAccountingService $accounting, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.manage'), 403);
        $data = $request->validate([
            'doc_type' => ['required', 'in:ap_bill,ar_invoice,credit_note'],
            'doc_number' => ['required', 'string', 'max:64'],
            'counterparty_name' => ['required', 'string', 'max:191'],
            'counterparty_ref' => ['sometimes', 'nullable', 'string', 'max:120'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'subtotal_minor' => ['required', 'integer', 'min:1'],
            'tax_minor' => ['sometimes', 'integer', 'min:0'],
            'due_date' => ['sometimes', 'nullable', 'date'],
            'period' => ['required', 'regex:/^\d{4}-\d{2}$/'],
            'idempotency_key' => ['required', 'uuid'],
        ]);
        $id = DB::transaction(function () use ($data, $request, $accounting, $audit): string {
            $accounting->assertPeriodWritable($data['period']);

            $existing = DB::table('finance_ap_ar_documents')->where('idempotency_key', $data['idempotency_key'])->first();
            if ($existing) {
                return (string) $existing->id;
            }

            $id = (string) Str::uuid7();
            $now = now('UTC');
            $tax = (int) ($data['tax_minor'] ?? 0);
            $total = (int) $data['subtotal_minor'] + $tax;
            DB::table('finance_ap_ar_documents')->insert([
                'id' => $id,
                'doc_type' => $data['doc_type'],
                'doc_number' => trim($data['doc_number']),
                'counterparty_name' => trim($data['counterparty_name']),
                'counterparty_ref' => $data['counterparty_ref'] ?? null,
                'currency' => strtoupper($data['currency'] ?? 'BDT'),
                'subtotal_minor' => (int) $data['subtotal_minor'],
                'tax_minor' => $tax,
                'total_minor' => $total,
                'settled_minor' => 0,
                'status' => 'pending_approval',
                'due_date' => $data['due_date'] ?? null,
                'period' => $data['period'],
                'submitted_by' => $request->user()->getKey(),
                'idempotency_key' => $data['idempotency_key'],
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'finance.document.created', 'finance_ap_ar_document', $id, null, $data);

            return $id;
        }, 3);

        return response()->json(['data' => DB::table('finance_ap_ar_documents')->where('id', $id)->first()], 201);
    }

    public function reviewDocument(Request $request, string $doc, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.approve'), 403);
        $data = $request->validate([
            'decision' => ['required', 'in:approve,reject'],
            'note' => ['required', 'string', 'min:3', 'max:500'],
        ]);

        $updated = DB::transaction(function () use ($doc, $data, $request, $audit): object {
            $row = DB::table('finance_ap_ar_documents')->where('id', $doc)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_if((int) $row->submitted_by === (int) $request->user()->getKey(), 403, 'Independent reviewer required.');
            abort_unless($row->status === 'pending_approval', 409, 'Document is not awaiting approval.');

            $next = $data['decision'] === 'approve' ? 'approved' : 'rejected';
            DB::table('finance_ap_ar_documents')->where('id', $doc)->update([
                'status' => $next,
                'reviewed_by' => $request->user()->getKey(),
                'reviewed_at' => now('UTC'),
                'review_note' => trim($data['note']),
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'finance.document.reviewed', 'finance_ap_ar_document', $doc, ['status' => $row->status], ['status' => $next]);

            return DB::table('finance_ap_ar_documents')->where('id', $doc)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function settleDocument(Request $request, string $doc, FinanceAccountingService $accounting, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.accounting.approve'), 403);
        $data = $request->validate(['amount_minor' => ['required', 'integer', 'min:1']]);

        $updated = DB::transaction(function () use ($doc, $data, $request, $accounting, $audit): object {
            $row = DB::table('finance_ap_ar_documents')->where('id', $doc)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_unless($row->status === 'approved', 409, 'Only approved documents can be settled.');
            $accounting->assertPeriodWritable((string) $row->period);

            $nextSettled = (int) $row->settled_minor + (int) $data['amount_minor'];
            abort_if($nextSettled > (int) $row->total_minor, 422, 'Settlement exceeds document total.');

            $isFull = $nextSettled === (int) $row->total_minor;
            DB::table('finance_ap_ar_documents')->where('id', $doc)->update([
                'settled_minor' => $nextSettled,
                'status' => $isFull ? 'settled' : 'approved',
                'settled_at' => $isFull ? now('UTC') : null,
                'updated_at' => now('UTC'),
            ]);
            $audit->record($request->user(), 'finance.document.settled', 'finance_ap_ar_document', $doc, ['settled_minor' => $row->settled_minor], ['settled_minor' => $nextSettled]);

            return DB::table('finance_ap_ar_documents')->where('id', $doc)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }

    public function markExpensePaid(Request $request, string $claim, FinanceAccountingService $accounting, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'finance.expenses.approve'), 403);
        $data = $request->validate(['payment_reference' => ['required', 'string', 'min:2', 'max:120']]);

        $updated = DB::transaction(function () use ($claim, $data, $request, $accounting, $audit): object {
            $row = DB::table('finance_expense_claims')->where('id', $claim)->lockForUpdate()->first();
            abort_unless((bool) $row, 404);
            abort_unless($row->status === 'approved', 409, 'Only approved expense claims can be marked paid.');
            abort_if($row->paid_at !== null, 409, 'Expense claim is already marked paid.');

            $period = substr((string) $row->incurred_on, 0, 7);
            $accounting->assertPeriodWritable($period);

            $now = now('UTC');
            DB::table('finance_expense_claims')->where('id', $claim)->update([
                'paid_at' => $now,
                'payment_reference' => trim($data['payment_reference']),
                'paid_by' => $request->user()->getKey(),
                'updated_at' => $now,
            ]);
            $audit->record($request->user(), 'finance.expense.marked_paid', 'finance_expense_claim', $claim, null, ['payment_reference' => trim($data['payment_reference'])]);

            return DB::table('finance_expense_claims')->where('id', $claim)->first();
        }, 3);

        return response()->json(['data' => $updated]);
    }
}
