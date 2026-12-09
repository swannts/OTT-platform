<?php

namespace App\Repositories\Advertising;

use App\Contracts\Repositories\AdvertisingOpsRepositoryInterface;
use Illuminate\Support\Facades\DB;

final class AdvertisingOpsRepository implements AdvertisingOpsRepositoryInterface
{
    public function getOverviewData(): array
    {
        $eventTotals = DB::table('ad_delivery_events')
            ->where('consent_verified', true)
            ->groupBy('campaign_id', 'event_type')
            ->selectRaw('campaign_id, event_type, COUNT(*) as total')
            ->get();

        return [
            'agencies' => DB::table('ad_agencies')->orderBy('name')->limit(100)->get(),
            'advertisers' => DB::table('ad_advertisers')->orderBy('name')->limit(100)->get(),
            'display_campaigns' => DB::table('ad_display_campaigns')->orderByDesc('created_at')->limit(100)->get(),
            'invoices' => DB::table('ad_invoices')->orderByDesc('created_at')->limit(100)->get(),
            'verified_event_totals' => $eventTotals,
            'homepage_experiments' => DB::table('homepage_experiments')->orderByDesc('created_at')->limit(50)->get(),
        ];
    }

    public function insertAgency(array $attributes): void
    {
        DB::table('ad_agencies')->insert($attributes);
    }

    public function findAgencyById(string $id): ?object
    {
        return DB::table('ad_agencies')->where('id', $id)->first();
    }

    public function insertAdvertiser(array $attributes): void
    {
        DB::table('ad_advertisers')->insert($attributes);
    }

    public function findAdvertiserById(string $id): ?object
    {
        return DB::table('ad_advertisers')->where('id', $id)->first();
    }

    public function insertDisplayCampaign(array $attributes): void
    {
        DB::table('ad_display_campaigns')->insert($attributes);
    }

    public function findDisplayCampaignById(string $id): ?object
    {
        return DB::table('ad_display_campaigns')->where('id', $id)->first();
    }

    public function updateDisplayCampaign(string $id, array $attributes): void
    {
        DB::table('ad_display_campaigns')->where('id', $id)->update($attributes);
    }

    public function insertInvoice(array $attributes): void
    {
        DB::table('ad_invoices')->insert($attributes);
    }

    public function findInvoiceById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('ad_invoices')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateInvoice(string $id, array $attributes): void
    {
        DB::table('ad_invoices')->where('id', $id)->update($attributes);
    }

    public function verifiedDeliveryCountsForCampaign(string $campaignId): array
    {
        $rows = DB::table('ad_delivery_events')
            ->where('campaign_id', $campaignId)
            ->where('consent_verified', true)
            ->selectRaw('event_type, COUNT(*) as total')
            ->groupBy('event_type')
            ->pluck('total', 'event_type');

        return [
            'impressions' => (int) ($rows['impression'] ?? 0),
            'clicks' => (int) ($rows['click'] ?? 0),
            'completions' => (int) ($rows['completion'] ?? 0),
        ];
    }

    public function insertHomepageExperiment(array $attributes): void
    {
        DB::table('homepage_experiments')->insert($attributes);
    }

    public function findHomepageExperimentById(string $id, bool $lock = false): ?object
    {
        $query = DB::table('homepage_experiments')->where('id', $id);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateHomepageExperiment(string $id, array $attributes): void
    {
        DB::table('homepage_experiments')->where('id', $id)->update($attributes);
    }
}
