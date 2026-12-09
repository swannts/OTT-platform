<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

final class AdminPartnerService
{
    public function index(User $actor, array $filters): array
    {
        $this->authorizeRead($actor);
        $query = DB::table('commercial_partners as partners')->orderByDesc('partners.updated_at')->orderBy('partners.legal_name');
        if (isset($filters['status'])) $query->where('partners.status', $filters['status']);
        if (isset($filters['partner_type'])) $query->where('partners.partner_type', $filters['partner_type']);
        if (isset($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('partners.legal_name', 'like', $term)->orWhere('partners.display_name', 'like', $term));
        }
        $query->select('partners.*')->selectSub(DB::table('commercial_partner_contacts')->selectRaw('count(*)')->whereColumn('partner_id', 'partners.id'), 'contact_count');
        $page = $query->paginate($filters['per_page'] ?? 25);

        return [
            'data' => collect($page->items())->map(fn (object $partner): array => $this->payload($partner))->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
        ];
    }

    public function show(User $actor, string $id): array
    {
        $this->authorizeRead($actor);
        $partner = DB::table('commercial_partners')->where('id', $id)->first();
        abort_unless($partner !== null, 404);
        $payload = $this->payload($partner);
        $payload['contacts'] = DB::table('commercial_partner_contacts')->where('partner_id', $id)->orderByDesc('is_primary')->orderBy('name')->get()->map(fn (object $contact): array => $this->contactPayload($contact))->all();
        return $payload;
    }

    public function create(User $actor, array $data, AdminAuditLogger $audit): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::PARTNERS_DIRECTORY_MANAGE), 403);
        $this->validateContacts($data['contacts']);
        $id = (string) Str::uuid7();
        DB::transaction(function () use ($actor, $data, $audit, $id): void {
            $values = $this->partnerValues($data);
            DB::table('commercial_partners')->insert($values + [
                'id' => $id, 'status' => 'draft', 'created_by' => $actor->getKey(), 'updated_by' => $actor->getKey(),
                'created_at' => now('UTC'), 'updated_at' => now('UTC'),
            ]);
            $this->replaceContacts($id, $data['contacts']);
            $audit->record($actor, 'partner.onboarding.created', 'commercial_partner', $id, null, $values + ['status' => 'draft', 'contacts' => $data['contacts'], 'reason' => $data['reason']]);
        }, 3);
        return $this->show($actor, $id);
    }

    public function update(User $actor, string $id, array $data, AdminAuditLogger $audit): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::PARTNERS_DIRECTORY_MANAGE), 403);
        $this->validateContacts($data['contacts']);
        DB::transaction(function () use ($actor, $id, $data, $audit): void {
            $before = DB::table('commercial_partners')->where('id', $id)->lockForUpdate()->first();
            abort_unless($before !== null, 404);
            abort_unless(in_array($before->status, ['draft', 'rejected', 'active'], true), 409, 'Partner records under review cannot be edited.');
            $contactsBefore = DB::table('commercial_partner_contacts')->where('partner_id', $id)->orderBy('name')->get()->map(fn (object $contact): array => $this->contactPayload($contact))->all();
            $values = $this->partnerValues($data);
            $status = $before->status === 'active' ? 'active' : 'draft';
            $lifecycle = $before->status === 'active' ? [] : [
                'status' => 'draft', 'submission_reason' => null, 'decision_reason' => null,
                'submitted_by' => null, 'submitted_at' => null, 'reviewed_by' => null, 'reviewed_at' => null,
            ];
            DB::table('commercial_partners')->where('id', $id)->update($values + $lifecycle + [
                'updated_by' => $actor->getKey(), 'updated_at' => now('UTC'),
            ]);
            $this->replaceContacts($id, $data['contacts']);
            $audit->record($actor, 'partner.onboarding.updated', 'commercial_partner', $id,
                ['partner' => (array) $before, 'contacts' => $contactsBefore],
                ['partner' => $values, 'status' => $status, 'contacts' => $data['contacts'], 'reason' => $data['reason']]);
        }, 3);
        return $this->show($actor, $id);
    }

    public function submit(User $actor, string $id, string $reason, AdminAuditLogger $audit): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::PARTNERS_DIRECTORY_MANAGE), 403);
        $after = DB::transaction(function () use ($actor, $id, $reason, $audit): object {
            $before = DB::table('commercial_partners')->where('id', $id)->lockForUpdate()->first();
            abort_unless($before !== null, 404);
            abort_unless(in_array($before->status, ['draft', 'rejected'], true), 409, 'Only draft or rejected partner records can be submitted.');
            abort_if(DB::table('commercial_partner_contacts')->where('partner_id', $id)->where('is_primary', true)->count() !== 1, 409, 'A partner needs exactly one primary contact before review.');
            DB::table('commercial_partners')->where('id', $id)->update([
                'status' => 'in_review', 'submission_reason' => trim($reason), 'decision_reason' => null,
                'submitted_by' => $actor->getKey(), 'submitted_at' => now('UTC'), 'reviewed_by' => null, 'reviewed_at' => null,
                'updated_by' => $actor->getKey(), 'updated_at' => now('UTC'),
            ]);
            $after = DB::table('commercial_partners')->where('id', $id)->first();
            $audit->record($actor, 'partner.onboarding.submitted', 'commercial_partner', $id, ['status' => $before->status], ['status' => 'in_review', 'reason' => trim($reason)]);
            return $after;
        }, 3);
        return $this->show($actor, (string) $after->id);
    }

    public function decide(User $actor, string $id, string $decision, string $reason, AdminAuditLogger $audit): array
    {
        abort_unless(ExplicitPermission::allows($actor, Permissions::PARTNERS_DIRECTORY_APPROVE), 403);
        DB::transaction(function () use ($actor, $id, $decision, $reason, $audit): void {
            $before = DB::table('commercial_partners')->where('id', $id)->lockForUpdate()->first();
            abort_unless($before !== null, 404);
            abort_unless($before->status === 'in_review', 409, 'Only submitted partner records can be reviewed.');
            abort_if((int) $before->submitted_by === (int) $actor->getKey(), 403, 'A staff member cannot approve their own partner submission.');
            DB::table('commercial_partners')->where('id', $id)->update([
                'status' => $decision, 'decision_reason' => trim($reason), 'reviewed_by' => $actor->getKey(),
                'reviewed_at' => now('UTC'), 'updated_by' => $actor->getKey(), 'updated_at' => now('UTC'),
            ]);
            $audit->record($actor, 'partner.onboarding.'.$decision, 'commercial_partner', $id,
                ['status' => $before->status], ['status' => $decision, 'reason' => trim($reason)]);
        }, 3);
        return $this->show($actor, $id);
    }

    private function validateContacts(array $contacts): void
    {
        abort_if(count(array_filter($contacts, fn (array $contact): bool => (bool) ($contact['is_primary'] ?? false))) !== 1, 422, 'Choose exactly one primary partner contact.');
        foreach ($contacts as $contact) {
            if (mb_strlen(trim($contact['name'])) < 2) {
                throw ValidationException::withMessages(['contacts' => ['Each partner contact needs a name.']]);
            }
            if (blank($contact['email'] ?? null) && blank($contact['phone'] ?? null)) {
                throw ValidationException::withMessages(['contacts' => ['Every contact must include an email address or phone number.']]);
            }
        }
    }

    private function partnerValues(array $data): array
    {
        $legalName = trim($data['legal_name']);
        abort_if(mb_strlen($legalName) < 2, 422, 'Partner legal name must include at least two non-space characters.');
        return [
            'legal_name' => $legalName, 'display_name' => isset($data['display_name']) ? trim($data['display_name']) : null,
            'partner_type' => $data['partner_type'], 'country_code' => $data['country_code'] ?? null,
            'website_url' => $data['website_url'] ?? null, 'overview' => isset($data['overview']) ? trim($data['overview']) : null,
            'notes' => isset($data['notes']) ? trim($data['notes']) : null,
        ];
    }

    private function replaceContacts(string $partnerId, array $contacts): void
    {
        DB::table('commercial_partner_contacts')->where('partner_id', $partnerId)->delete();
        $now = now('UTC');
        foreach ($contacts as $contact) {
            DB::table('commercial_partner_contacts')->insert([
                'id' => (string) Str::uuid7(), 'partner_id' => $partnerId, 'name' => trim($contact['name']),
                'role_title' => isset($contact['role_title']) ? trim($contact['role_title']) : null,
                'email' => isset($contact['email']) ? trim($contact['email']) : null,
                'phone' => isset($contact['phone']) ? trim($contact['phone']) : null,
                'is_primary' => (bool) ($contact['is_primary'] ?? false), 'created_at' => $now, 'updated_at' => $now,
            ]);
        }
    }

    private function payload(object $partner): array
    {
        return [
            'id' => (string) $partner->id, 'legal_name' => $partner->legal_name, 'display_name' => $partner->display_name,
            'partner_type' => $partner->partner_type, 'country_code' => $partner->country_code, 'website_url' => $partner->website_url,
            'overview' => $partner->overview, 'notes' => $partner->notes, 'status' => $partner->status,
            'submission_reason' => $partner->submission_reason, 'decision_reason' => $partner->decision_reason,
            'submitted_by' => $partner->submitted_by === null ? null : (int) $partner->submitted_by,
            'reviewed_by' => $partner->reviewed_by === null ? null : (int) $partner->reviewed_by,
            'submitted_at' => $partner->submitted_at, 'reviewed_at' => $partner->reviewed_at,
            'contact_count' => isset($partner->contact_count) ? (int) $partner->contact_count : null,
            'created_at' => $partner->created_at, 'updated_at' => $partner->updated_at,
        ];
    }

    private function contactPayload(object $contact): array
    {
        return ['id' => (string) $contact->id, 'name' => $contact->name, 'role_title' => $contact->role_title,
            'email' => $contact->email, 'phone' => $contact->phone, 'is_primary' => (bool) $contact->is_primary];
    }

    private function authorizeRead(User $actor): void
    {
        abort_unless(
            ExplicitPermission::allows($actor, Permissions::PARTNERS_DIRECTORY_VIEW)
                || ExplicitPermission::allows($actor, Permissions::PARTNERS_DIRECTORY_MANAGE)
                || ExplicitPermission::allows($actor, Permissions::PARTNERS_DIRECTORY_APPROVE),
            403,
        );
    }
}
