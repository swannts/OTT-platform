<?php

namespace App\Contracts\Repositories;

interface AdvertisingOpsRepositoryInterface
{
    public function getOverviewData(): array;

    public function insertAgency(array $attributes): void;

    public function findAgencyById(string $id): ?object;

    public function insertAdvertiser(array $attributes): void;

    public function findAdvertiserById(string $id): ?object;

    public function insertDisplayCampaign(array $attributes): void;

    public function findDisplayCampaignById(string $id, bool $lock = false): ?object;

    public function updateDisplayCampaign(string $id, array $attributes): void;

    public function hasOverlappingCampaignInvoice(string $campaignId, string $periodStart, string $periodEnd): bool;

    public function claimUnbilledDeliveryEventsForInvoice(string $campaignId, string $invoiceId, ?string $periodStart, ?string $periodEnd): array;

    public function insertInvoice(array $attributes): void;

    public function findInvoiceById(string $id, bool $lock = false): ?object;

    public function updateInvoice(string $id, array $attributes): void;

    public function verifiedDeliveryCountsForCampaign(string $campaignId): array;

    public function insertHomepageExperiment(array $attributes): void;

    public function findHomepageExperimentById(string $id, bool $lock = false): ?object;

    public function updateHomepageExperiment(string $id, array $attributes): void;
}
