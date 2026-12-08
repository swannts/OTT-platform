<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminPartnerService;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

final class AdminPartnerController extends Controller
{
    private const TYPES = ['content', 'production', 'distributor', 'advertising', 'affiliate', 'corporate', 'institutional', 'promotional', 'other'];

    public function index(Request $request, AdminPartnerService $partners): JsonResponse
    {
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'min:2', 'max:120'],
            'status' => ['sometimes', Rule::in(['draft', 'in_review', 'active', 'rejected'])],
            'partner_type' => ['sometimes', Rule::in(self::TYPES)],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        return response()->json($partners->index($request->user(), $filters));
    }

    public function show(Request $request, string $partner, AdminPartnerService $partners): JsonResponse
    {
        return response()->json(['data' => $partners->show($request->user(), $partner)]);
    }

    public function store(Request $request, AdminPartnerService $partners, AdminAuditLogger $audit): JsonResponse
    {
        return response()->json(['data' => $partners->create($request->user(), $this->validated($request), $audit)], 201);
    }

    public function update(Request $request, string $partner, AdminPartnerService $partners, AdminAuditLogger $audit): JsonResponse
    {
        return response()->json(['data' => $partners->update($request->user(), $partner, $this->validated($request), $audit)]);
    }

    public function submit(Request $request, string $partner, AdminPartnerService $partners, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['reason' => ['required', 'string', 'min:8', 'max:1000']]);
        return response()->json(['data' => $partners->submit($request->user(), $partner, trim($data['reason']), $audit)]);
    }

    public function decide(Request $request, string $partner, AdminPartnerService $partners, AdminAuditLogger $audit): JsonResponse
    {
        $data = $request->validate(['decision' => ['required', Rule::in(['active', 'rejected'])], 'reason' => ['required', 'string', 'min:8', 'max:1000']]);
        return response()->json(['data' => $partners->decide($request->user(), $partner, $data['decision'], trim($data['reason']), $audit)]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'legal_name' => ['required', 'string', 'min:2', 'max:180'],
            'display_name' => ['nullable', 'string', 'max:180'],
            'partner_type' => ['required', Rule::in(self::TYPES)],
            'country_code' => ['nullable', 'string', 'size:2', 'regex:/^[A-Z]{2}$/', Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at'))],
            'website_url' => ['nullable', 'url', 'max:2048'],
            'overview' => ['nullable', 'string', 'max:5000'],
            'notes' => ['nullable', 'string', 'max:5000'],
            'contacts' => ['required', 'array', 'min:1', 'max:20'],
            'contacts.*.name' => ['required', 'string', 'min:2', 'max:160'],
            'contacts.*.role_title' => ['nullable', 'string', 'max:120'],
            'contacts.*.email' => ['nullable', 'email', 'max:254'],
            'contacts.*.phone' => ['nullable', 'string', 'max:40'],
            'contacts.*.is_primary' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:8', 'max:1000'],
        ]);
        $data['reason'] = trim($data['reason']);
        abort_if(mb_strlen($data['reason']) < 8, 422, 'Provide a meaningful reason of at least eight characters.');
        return $data;
    }
}
