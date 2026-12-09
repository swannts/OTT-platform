<?php

namespace App\Contracts\Repositories;

use App\Models\Device;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

interface SupportRepositoryInterface
{
    public function getOverviewMetrics(): array;

    public function listSlaPolicies(): Collection;

    public function upsertSlaPolicy(string $category, string $priority, array $values, int|string $actorId): array;

    public function searchCustomers(string $term, int $perPage): LengthAwarePaginator;

    public function findCustomerSummaryOrFail(int $customerId): User;

    public function findCustomerOrFail(int $customerId): User;

    public function listCustomerSubscriptions(int $userId): Collection;

    public function listVerifiedPayments(int $userId): Collection;

    public function listLegacySubscriptionTransactions(int $userId): Collection;

    public function listCustomerDevices(int $userId): EloquentCollection;

    public function listPlaybackSessions(int $userId): Collection;

    public function listPlaybackDiagnosticEvents(int $userId): Collection;

    public function findPlaybackSessionForUpdate(int $customerId, int $sessionId): ?object;

    public function endPlaybackSession(int $sessionId): void;

    public function paginateTickets(array $filters): LengthAwarePaginator;

    public function listSupportAssignees(): EloquentCollection;

    public function findUserOrFail(int $userId): User;

    public function insertTicket(array $attributes): int;

    public function findTicketById(int $ticketId, bool $lock = false): ?object;

    public function updateTicket(int $ticketId, array $attributes): void;

    public function listTicketNotes(int $ticketId): Collection;

    public function insertTicketNote(array $attributes): int;

    public function findTicketNoteById(int $noteId): ?object;

    public function findDeviceForUpdate(int $customerId, int $deviceId): Device;

    public function endPlaybackSessionsForDeviceToken(int $customerId, int $tokenId): void;

    public function deletePersonalAccessToken(int $tokenId): void;

    public function listTicketAttachments(int $ticketId): Collection;

    public function insertTicketAttachment(array $attributes): void;

    public function findTicketAttachment(int $ticketId, string $attachmentId): ?object;

    public function updateTicketAttachment(string $attachmentId, array $attributes): void;

    public function upsertTicketSurvey(int $ticketId, int $rating, ?string $feedback): object;

    public function findTicketSurvey(int $ticketId): ?object;

    public function listOpenSlaCandidateTickets(int $limit = 100): Collection;
}
