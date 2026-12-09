<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;

interface AdminSecurityGovernanceServiceInterface
{
    public function overview(): array;

    public function updateMfaPolicy(User $actor, bool $mfaEnforced): array;

    public function revokeStaffSession(User $actor, int $tokenId): void;

    public function enrollMfa(Request $request, User $actor, ?string $currentCode): array;

    public function confirmMfa(Request $request, User $actor, string $code): void;

    public function verifyMfaSession(Request $request, User $actor, string $code): string;

    public function resetStaffMfa(User $actor, int $staffId, string $reason): void;

    public function revokeTemporaryPermission(User $actor, string $grant): void;

    public function revokeDelegation(User $actor, string $delegation): void;

    public function requestTemporaryPermission(User $actor, array $data): ?object;

    public function approveTemporaryPermission(User $actor, string $grant): object;

    public function storeDelegation(User $actor, array $data): ?object;

    public function recordAccessReview(User $actor, array $data): ?object;

    public function verifyAccessReviewRemediation(User $actor, string $reviewId, string $notes): ?object;

    public function accessReviewCampaigns(): Collection;

    public function assignedAccessReviewItems(User $actor): Collection;

    public function createAccessReviewCampaign(User $actor, array $data): array;

    public function accessReviewCampaignItems(string $campaignId): array;

    public function reassignAccessReviewCampaignItem(User $actor, string $campaignId, string $itemId, int $reviewerStaffId, string $reason): void;

    public function waiveAccessReviewCampaignItem(User $actor, string $campaignId, string $itemId, string $reason): void;

    public function approveAccessReviewCampaignItemWaiver(User $actor, string $campaignId, string $itemId, string $decision, ?string $reason): void;

    public function accessReviewSubjects(User $actor, array $filters): array;

    public function storeSecurityCase(User $actor, array $data): ?object;

    public function securityCaseEvents(string $caseId): Collection;

    public function securityCases(array $filters): array;

    public function addSecurityCaseNote(User $actor, string $caseId, string $note): object;

    public function resolveSecurityCase(User $actor, string $caseId, array $data): ?object;
}
