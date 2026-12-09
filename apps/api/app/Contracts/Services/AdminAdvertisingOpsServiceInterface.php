<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminAdvertisingOpsServiceInterface
{
    public function overview(): array;

    public function storeAgency(User $actor, array $data): object;

    public function storeAdvertiser(User $actor, array $data): object;

    public function storeDisplayCampaign(User $actor, array $data): object;

    public function approveDisplayCampaign(User $actor, string $campaignId): object;

    public function storeInvoice(User $actor, array $data): object;

    public function markInvoicePaid(User $actor, string $invoiceId, string $paymentReference): object;

    public function campaignMetrics(string $campaignId): array;

    public function storeExperiment(User $actor, array $data): object;

    public function approveExperiment(User $actor, string $experimentId): object;
}
