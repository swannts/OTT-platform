<?php

namespace App\Contracts\Repositories;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;

interface AdminCustomerRepositoryInterface
{
    public function paginateCustomers(array $filters, int $perPage): LengthAwarePaginator;

    public function findCustomerOrFail(int $customerId, bool $lockForUpdate = false): User;

    public function getProfiles(int $customerId, array $columns): Collection;

    public function getDevices(int $customerId): Collection;

    public function getNotes(int $customerId): Collection;

    public function paginateNotes(int $customerId, int $perPage = 50): LengthAwarePaginator;

    public function insertNote(int $customerId, int $authorId, string $note): int;

    public function findNote(int $noteId): ?object;

    public function getMarketingConsents(int $customerId): Collection;

    public function getMarketingConsentEvents(int $customerId): Collection;

    public function getSubscriptions(int $customerId): Collection;

    public function getEntitlementPeriods(int $customerId): Collection;

    public function getRentals(int $customerId): Collection;

    public function getVerifiedPayments(int $customerId): Collection;

    public function getLegacySubscriptionTransactions(int $customerId): Collection;

    public function getSecurityEvents(int $customerId): Collection;

    public function getSupportTickets(int $customerId): Collection;

    public function clearDeviceSessions(int $userId): void;

    public function endActivePlaybackSessions(int $userId): void;
}
