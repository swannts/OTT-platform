<?php

namespace App\Services\Admin;

use App\Models\User;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Support\Facades\DB;

final class AdminApprovalInboxService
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
        'faqs' => ['permission' => 'cms.faqs.approve', 'table' => 'admin_cms_faq_revisions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'submitted_at', 'route' => '/dashboard/cms/faqs', 'type' => 'FAQ publication'],
        'blogs' => ['permission' => 'cms.blogs.approve', 'table' => 'admin_cms_blog_revisions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'submitted_at', 'route' => '/dashboard/cms/blogs', 'type' => 'Blog publication'],
        'advertising' => ['permission' => 'advertising.campaigns.approve', 'table' => 'admin_vast_campaign_revisions', 'owner' => 'submitted_by', 'status' => 'pending_approval', 'date' => 'submitted_at', 'route' => '/dashboard/advertising', 'type' => 'VAST campaign'],
        'privacy' => ['permission' => 'privacy.requests.approve', 'table' => 'admin_privacy_requests', 'owner' => 'review_owner_id', 'status' => 'in_review', 'date' => 'review_started_at', 'route' => '/dashboard/governance/privacy-requests', 'type' => 'Privacy request'],
    ];

    /** @return array{data:array<int,array<string,mixed>>,meta:array<string,mixed>} */
    public function pending(User $user, ?string $domain, int $page, int $perPage): array
    {
        if ($domain !== null) {
            abort_unless(isset(self::SOURCES[$domain]), 422);
            abort_unless(ExplicitPermission::allows($user, self::SOURCES[$domain]['permission']), 403);
        }

        $limit = $page * $perPage;
        $items = collect();
        $counts = [];

        foreach (self::SOURCES as $key => $source) {
            if ($domain !== null && $domain !== $key) continue;
            if (! ExplicitPermission::allows($user, $source['permission'])) continue;

            $stateColumn = $source['state'] ?? 'status';
            $query = DB::table($source['table'])->where($source['table'].'.'.$stateColumn, $source['status']);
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
                    ->select('finance_budget_versions.*', 'scopes.period as budget_period', 'scopes.category as budget_category', 'scopes.currency as budget_currency');
            }
            $counts[$key] = (clone $query)->count();
            $rows = $query->orderByDesc($source['table'].'.'.$source['date'])->orderByDesc($source['table'].'.id')->limit($limit)->get();
            foreach ($rows as $row) $items->push($this->normalize($key, $source, $row));
        }

        $items = $items->sort(function (array $left, array $right): int {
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
        }

        $stateColumn = $source['state'] ?? 'status';
        return [
            'id' => $domain.':'.$row->id,
            'domain' => $domain,
            'type' => $source['type'],
            'title' => $title,
            'summary' => $summary,
            'status' => (string) $row->{$stateColumn},
            'submitted_at' => (string) ($row->{$source['date']} ?? ''),
            'href' => $source['route'],
        ];
    }
}
