<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class AdminAdvertisingOpsController extends Controller
{
    public function overview(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'advertising.campaigns.view'), 403);

        $eventTotals = DB::table('ad_delivery_events')
            ->where('consent_verified', true)
            ->groupBy('campaign_id', 'event_type')
            ->selectRaw('campaign_id, event_type, COUNT(*) as total')
            ->get();

        return response()->json([
            'data' => [
                'agencies' => DB::table('ad_agencies')->orderBy('name')->limit(100)->get(),
                'advertisers' => DB::table('ad_advertisers')->orderBy('name')->limit(100)->get(),
                'display_campaigns' => DB::table('ad_display_campaigns')->orderByDesc('created_at')->limit(100)->get(),
                'invoices' => DB::table('ad_invoices')->orderByDesc('created_at')->limit(100)->get(),
                'verified_event_totals' => $eventTotals,
                'homepage_experiments' => DB::table('homepage_experiments')->orderByDesc('created_at')->limit(50)->get(),
            ],
        ]);
    }

    public function storeAgency(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'advertising.campaigns.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'contact_email' => ['sometimes', 'nullable', 'email', 'max:191'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('ad_agencies')->insert([
            'id' => $id,
            'name' => trim($data['name']),
            'contact_email' => $data['contact_email'] ?? null,
            'status' => 'active',
            'created_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'advertising.agency.created', 'ad_agency', $id, null, $data);

        return response()->json(['data' => DB::table('ad_agencies')->where('id', $id)->first()], 201);
    }

    public function storeAdvertiser(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'advertising.campaigns.manage'), 403);
        $data = $request->validate([
            'agency_id' => ['sometimes', 'nullable', 'uuid', 'exists:ad_agencies,id'],
            'name' => ['required', 'string', 'max:191'],
            'billing_email' => ['sometimes', 'nullable', 'email', 'max:191'],
            'currency' => ['sometimes', 'string', 'size:3'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('ad_advertisers')->insert([
            'id' => $id,
            'agency_id' => $data['agency_id'] ?? null,
            'name' => trim($data['name']),
            'billing_email' => $data['billing_email'] ?? null,
            'currency' => strtoupper($data['currency'] ?? 'BDT'),
            'status' => 'active',
            'created_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'advertising.advertiser.created', 'ad_advertiser', $id, null, $data);

        return response()->json(['data' => DB::table('ad_advertisers')->where('id', $id)->first()], 201);
    }

    public function storeDisplayCampaign(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'advertising.campaigns.manage'), 403);
        $data = $request->validate([
            'advertiser_id' => ['required', 'uuid', 'exists:ad_advertisers,id'],
            'name' => ['required', 'string', 'max:191'],
            'format' => ['required', 'in:display_banner,custom_sponsor,companion'],
            'budget_minor' => ['required', 'integer', 'min:0'],
            'currency' => ['sometimes', 'string', 'size:3'],
            'pacing_mode' => ['required', 'in:even,accelerated'],
            'frequency_cap_per_day' => ['required', 'integer', 'min:0', 'max:100'],
            'consent_required' => ['required', 'boolean'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('ad_display_campaigns')->insert([
            ...$data,
            'id' => $id,
            'currency' => strtoupper($data['currency'] ?? 'BDT'),
            'status' => 'draft',
            'created_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'advertising.display_campaign.created', 'ad_display_campaign', $id, null, $data);

        return response()->json(['data' => DB::table('ad_display_campaigns')->where('id', $id)->first()], 201);
    }

    public function approveDisplayCampaign(Request $request, string $campaign, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'advertising.campaigns.approve'), 403);
        $row = DB::table('ad_display_campaigns')->where('id', $campaign)->first();
        abort_unless((bool) $row, 404);
        abort_if((int) $row->created_by === (int) $request->user()->getKey(), 403, 'Independent approver required.');

        DB::table('ad_display_campaigns')->where('id', $campaign)->update([
            'status' => 'active',
            'approved_by' => $request->user()->getKey(),
            'approved_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $audit->record($request->user(), 'advertising.display_campaign.approved', 'ad_display_campaign', $campaign, ['status' => $row->status], ['status' => 'active']);

        return response()->json(['data' => DB::table('ad_display_campaigns')->where('id', $campaign)->first()]);
    }

    public function storeInvoice(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'advertising.campaigns.manage'), 403);
        $data = $request->validate([
            'advertiser_id' => ['required', 'uuid', 'exists:ad_advertisers,id'],
            'campaign_id' => ['sometimes', 'nullable', 'uuid', 'exists:ad_display_campaigns,id'],
            'invoice_number' => ['required', 'string', 'max:64'],
            'amount_minor' => ['required', 'integer', 'min:1'],
            'currency' => ['sometimes', 'string', 'size:3'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('ad_invoices')->insert([
            ...$data,
            'id' => $id,
            'currency' => strtoupper($data['currency'] ?? 'BDT'),
            'status' => 'issued',
            'created_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'advertising.invoice.created', 'ad_invoice', $id, null, $data);

        return response()->json(['data' => DB::table('ad_invoices')->where('id', $id)->first()], 201);
    }

    public function storeExperiment(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'marketing.campaigns.manage'), 403);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:191'],
            'target_region' => ['required', 'string', 'max:16'],
            'target_device' => ['required', 'in:all,web,mobile,tv'],
            'traffic_split_pct' => ['required', 'integer', 'min:1', 'max:99'],
            'variant_a' => ['sometimes', 'nullable', 'array'],
            'variant_b' => ['sometimes', 'nullable', 'array'],
        ]);

        $id = (string) Str::uuid7();
        $now = now('UTC');
        DB::table('homepage_experiments')->insert([
            'id' => $id,
            'name' => trim($data['name']),
            'target_region' => strtoupper(trim($data['target_region'])),
            'target_device' => $data['target_device'],
            'traffic_split_pct' => (int) $data['traffic_split_pct'],
            'variant_a' => isset($data['variant_a']) ? json_encode($data['variant_a']) : null,
            'variant_b' => isset($data['variant_b']) ? json_encode($data['variant_b']) : null,
            'status' => 'draft',
            'created_by' => $request->user()->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $audit->record($request->user(), 'marketing.experiment.created', 'homepage_experiment', $id, null, $data);

        return response()->json(['data' => DB::table('homepage_experiments')->where('id', $id)->first()], 201);
    }
}
