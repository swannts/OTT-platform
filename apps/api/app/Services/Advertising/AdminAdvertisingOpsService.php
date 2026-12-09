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
        $id = (string) Str::uuid7();
        $now = now('UTC');
        $this->repository->insertInvoice([
            ...$data,
            'id' => $id,
            'currency' => strtoupper($data['currency'] ?? 'BDT'),
            'status' => 'issued',
            'created_by' => $actor->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'advertising.invoice.created', 'ad_invoice', $id, null, $data);

        return $this->repository->findInvoiceById($id);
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
}
