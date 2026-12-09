<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;

interface AdminSupportServiceInterface
{
    public function overview(): array;

    public function slaPolicies(): Collection;

    public function saveSlaPolicy(User $actor, string $category, string $priority, array $data): object;

    public function searchCustomers(User $actor, string $search, int $perPage): LengthAwarePaginator;

    public function showCustomer(User $actor, int $customerId): array;

    public function customerPayments(User $actor, int $customerId): Collection;

    public function customerDevices(User $actor, int $customerId): Collection;

    public function customerPlayback(User $actor, int $customerId): array;

    public function revokePlaybackSession(User $actor, int $customerId, int $sessionId): array;

    public function listTickets(array $filters): LengthAwarePaginator;

    public function listAssignees(): Collection;

    public function createTicket(User $actor, array $data): object;

    public function showTicket(User $actor, int $ticketId): object;

    public function updateTicket(User $actor, int $ticketId, array $data): object;

    public function addNote(User $actor, int $ticketId, string $note): object;

    public function logFirstResponse(User $actor, int $ticketId, array $data): object;

    public function escalateTicket(User $actor, int $ticketId, array $data): object;

    public function revokeDeviceSession(User $actor, int $customerId, int $deviceId): array;

    public function replyToCustomer(User $actor, int $ticketId, string $message): object;

    public function listAttachments(int $ticketId): Collection;

    public function uploadAttachment(User $actor, int $ticketId, UploadedFile $file): object;

    public function downloadAttachment(int $ticketId, string $attachmentId): StreamedResponse;

    public function quarantineAttachment(User $actor, int $ticketId, string $attachmentId, string $reason): object;

    public function submitSurvey(User $actor, int $ticketId, int $rating, ?string $feedback): object;

    public function getSurvey(int $ticketId): ?object;

    public function escalateBreachedSlaTickets(?User $actor = null, int $limit = 100): array;
}
