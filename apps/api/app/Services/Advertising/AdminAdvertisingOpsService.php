<?php

namespace App\Services\Advertising;

use App\Contracts\Repositories\AdvertisingOpsRepositoryInterface;
use App\Contracts\Services\AdminAdvertisingOpsServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Str;

final class AdminAdvertisingOpsService implements AdminAdvertisingOpsServiceInterface
{
    public function __construct(
        private readonly AdvertisingOpsRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function overview(): array
    {
        return $this->repository->getOverviewData();
    }

    public function storeAgency(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertAgency([
            'id' => $id,
            'name' => trim($data['name']),
            'contact_email' => $data['contact_email'] ?? null,
            'status' => 'active',
            'created_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'advertising.agency.created', 'ad_agency', $id, null, $data);

        return $this->repository->findAgencyById($id);
    }

    public function storeAdvertiser(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertAdvertiser([
            'id' => $id,
            'agency_id' => $data['agency_id'] ?? null,
            'name' => trim($data['name']),
            'billing_email' => $data['billing_email'] ?? null,
            'currency' => strtoupper($data['currency'] ?? 'BDT'),
            'status' => 'active',
            'created_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'advertising.advertiser.created', 'ad_advertiser', $id, null, $data);

        return $this->repository->findAdvertiserById($id);
    }

    public function storeDisplayCampaign(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertDisplayCampaign([
            ...$data,
            'id' => $id,
            'currency' => strtoupper($data['currency'] ?? 'BDT'),
            'status' => 'draft',
            'created_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'advertising.display_campaign.created', 'ad_display_campaign', $id, null, $data);

        return $this->repository->findDisplayCampaignById($id);
    }

    public function approveDisplayCampaign(User $actor, string $campaignId): object
    {
        $row = $this->repository->findDisplayCampaignById($campaignId);
        abort_unless((bool) $row, 404);
        abort_if((int) $row->created_by === (int) $actor->getKey(), 403, 'Independent approver required.');

        $this->repository->updateDisplayCampaign($campaignId, [
            'status' => 'active',
            'approved_by' => $actor->getKey(),
            'approved_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        $this->audit->record($actor, 'advertising.display_campaign.approved', 'ad_display_campaign', $campaignId, ['status' => $row->status], ['status' => 'active']);

        return $this->repository->findDisplayCampaignById($campaignId);
    }

    public function storeInvoice(User $actor, array $data): object
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $data): object {
            $id = (string) Str::uuid7();
            $now = now('UTC');
            $evidence = ['impressions' => 0, 'clicks' => 0, 'completions' => 0];
            $campaignId = ! empty($data['campaign_id']) ? (string) $data['campaign_id'] : null;
            $periodStart = $data['billing_period_start'] ?? null;
            $periodEnd = $data['billing_period_end'] ?? null;

            if ($campaignId !== null) {
                $campaign = $this->repository->findDisplayCampaignById($campaignId, true);
                abort_unless((bool) $campaign, 404, 'Display campaign not found.');
                if ($periodStart !== null && $periodEnd !== null) {
                    abort_if(
                        $this->repository->hasOverlappingCampaignInvoice($campaignId, (string) $periodStart, (string) $periodEnd),
                        409,
                        'An advertisement invoice already exists for this campaign covering an overlapping billing period.'
                    );
                }
                $evidence = $this->repository->claimUnbilledDeliveryEventsForInvoice($campaignId, $id, $periodStart, $periodEnd);
            }

            $this->repository->insertInvoice([
                ...$data,
                'id' => $id,
                'currency' => strtoupper($data['currency'] ?? 'BDT'),
                'verified_impressions' => $evidence['impressions'],
                'verified_clicks' => $evidence['clicks'],
                'verified_completions' => $evidence['completions'],
                'status' => 'issued',
                'created_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'advertising.invoice.created', 'ad_invoice', $id, null, $data + ['verified_evidence' => $evidence]);

            return $this->repository->findInvoiceById($id);
        }, 3);
    }

    public function markInvoicePaid(User $actor, string $invoiceId, string $paymentReference): object
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $invoiceId, $paymentReference): object {
            $invoice = $this->repository->findInvoiceById($invoiceId, true);
            abort_unless((bool) $invoice, 404, 'Advertising invoice not found.');
            abort_unless($invoice->status === 'issued', 409, 'Only issued invoices can be marked paid.');
            abort_if((int) $invoice->created_by === (int) $actor->getKey(), 403, 'Independent approver required to confirm invoice payment.');

            $now = now('UTC');
            $this->repository->updateInvoice($invoiceId, [
                'status' => 'paid',
                'paid_at' => $now,
                'paid_by' => $actor->getKey(),
                'payment_reference' => trim($paymentReference),
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'advertising.invoice.paid', 'ad_invoice', $invoiceId, ['status' => 'issued'], [
                'status' => 'paid',
                'payment_reference' => trim($paymentReference),
            ]);

            return $this->repository->findInvoiceById($invoiceId);
        }, 3);
    }

    public function campaignMetrics(string $campaignId): array
    {
        $campaign = $this->repository->findDisplayCampaignById($campaignId);
        abort_unless((bool) $campaign, 404, 'Display campaign not found.');
        $counts = $this->repository->verifiedDeliveryCountsForCampaign($campaignId);
        $impressions = $counts['impressions'];
        $clicks = $counts['clicks'];

        return [
            'campaign' => $campaign,
            'verified_events' => $counts,
            'ctr_pct' => $impressions > 0 ? round(($clicks / $impressions) * 100, 4) : 0.0,
            'completion_rate_pct' => $impressions > 0 ? round(($counts['completions'] / $impressions) * 100, 4) : 0.0,
        ];
    }

    public function storeExperiment(User $actor, array $data): object
    {
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertHomepageExperiment([
            'id' => $id,
            'name' => trim($data['name']),
            'target_region' => strtoupper(trim($data['target_region'])),
            'target_device' => $data['target_device'],
            'traffic_split_pct' => (int) $data['traffic_split_pct'],
            'variant_a' => isset($data['variant_a']) ? json_encode($data['variant_a']) : null,
            'variant_b' => isset($data['variant_b']) ? json_encode($data['variant_b']) : null,
            'status' => 'draft',
            'created_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'marketing.experiment.created', 'homepage_experiment', $id, null, $data);

        return $this->repository->findHomepageExperimentById($id);
    }

    public function approveExperiment(User $actor, string $experimentId): object
    {
        return \Illuminate\Support\Facades\DB::transaction(function () use ($actor, $experimentId): object {
            $row = $this->repository->findHomepageExperimentById($experimentId, true);
            abort_unless((bool) $row, 404, 'Homepage experiment not found.');
            abort_if((int) $row->created_by === (int) $actor->getKey(), 403, 'Independent approver required.');
            abort_unless($row->status === 'draft', 409, 'Only draft experiments can be approved.');

            $now = now('UTC');
            $this->repository->updateHomepageExperiment($experimentId, [
                'status' => 'active',
                'approved_by' => $actor->getKey(),
                'approved_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'marketing.experiment.approved', 'homepage_experiment', $experimentId, ['status' => 'draft'], ['status' => 'active']);

            return $this->repository->findHomepageExperimentById($experimentId);
        }, 3);
    }
}
