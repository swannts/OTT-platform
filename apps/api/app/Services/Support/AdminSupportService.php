<?php

namespace App\Services\Support;

use App\Contracts\Repositories\SupportRepositoryInterface;
use App\Contracts\Services\AdminSupportServiceInterface;
use App\Models\Device;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

final class AdminSupportService implements AdminSupportServiceInterface
{
    public function __construct(
        private readonly SupportRepositoryInterface $repository,
        private readonly SupportSlaService $sla,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function overview(): array
    {
        $metrics = $this->repository->getOverviewMetrics();

        return [
            'open_tickets' => $metrics['open_tickets'],
            'unassigned_tickets' => $metrics['unassigned_tickets'],
            'escalated_tickets' => $metrics['escalated_tickets'],
            'resolved_last_7_days' => $metrics['resolved_last_7_days'],
            'median_resolution_seconds' => $this->median($metrics['resolved_durations']->map(fn ($v) => (int) $v)->all()),
            'median_first_response_seconds' => $this->median($metrics['response_durations']->map(fn ($v) => (int) $v)->all()),
            'unconfigured_sla_tickets' => $metrics['unconfigured_sla_tickets'],
            'unverified_response_history' => $metrics['unverified_response_history'],
            'response_sla_breaches' => $metrics['response_sla_breaches'],
            'resolution_sla_breaches' => $metrics['resolution_sla_breaches'],
        ];
    }

    public function slaPolicies(): Collection
    {
        return $this->repository->listSlaPolicies();
    }

    public function saveSlaPolicy(User $actor, string $category, string $priority, array $data): object
    {
        abort_unless(in_array($category, ['account', 'billing', 'playback', 'device', 'subscription', 'general'], true), 404);
        abort_unless(in_array($priority, ['low', 'normal', 'high', 'urgent'], true), 404);
        abort_if((int) $data['resolution_minutes'] < (int) $data['first_response_minutes'], 422, 'Resolution target must be at least as long as the first-response target.');

        return DB::transaction(function () use ($category, $priority, $data, $actor): object {
            [$before, $after] = $this->repository->upsertSlaPolicy($category, $priority, $data, $actor->id);
            $this->audit->record(
                $actor,
                $before ? 'support.sla_policy.updated' : 'support.sla_policy.created',
                'support_sla_policy',
                $after->id,
                $before ? (array) $before : null,
                [
                    'category' => $category,
                    'priority' => $priority,
                    'first_response_minutes' => (int) $data['first_response_minutes'],
                    'resolution_minutes' => (int) $data['resolution_minutes'],
                    'is_active' => (bool) $data['is_active'],
                    'reason' => trim($data['reason']),
                ]
            );

            return $after;
        });
    }

    public function searchCustomers(User $actor, string $search, int $perPage): LengthAwarePaginator
    {
        $term = trim($search);
        $customers = $this->repository->searchCustomers($term, $perPage);
        $this->audit->record($actor, 'support.customer.search', 'customer_search', null, null, [
            'query_hash' => hash('sha256', mb_strtolower($term)),
            'result_count' => $customers->count(),
        ]);

        return $customers;
    }

    public function showCustomer(User $actor, int $customerId): array
    {
        $user = $this->repository->findCustomerSummaryOrFail($customerId);
        $data = [
            'customer' => $this->customerSummary($user) + [
                'email_verified_at' => $user->email_verified_at,
                'last_notification_seen' => $user->last_notification_seen,
            ],
        ];
        if (ExplicitPermission::allows($actor, Permissions::SUBSCRIPTIONS_VIEW)) {
            $data['subscriptions'] = $this->repository->listCustomerSubscriptions($user->id);
        }
        $this->audit->record($actor, 'support.customer.viewed', 'customer', $customerId, null, [
            'subscriptions_included' => array_key_exists('subscriptions', $data),
        ]);

        return $data;
    }

    public function customerPayments(User $actor, int $customerId): Collection
    {
        $this->repository->findCustomerOrFail($customerId);
        $payments = $this->repository->listVerifiedPayments($customerId)
            ->map(fn ($payment): array => [
                'id' => (int) $payment->id,
                'source' => 'verified_payment',
                'gateway' => $payment->gateway,
                'reference' => $this->maskReference((string) $payment->provider_reference),
                'purchase_type' => $payment->purchase_type,
                'purchase_id' => (int) $payment->purchase_id,
                'amount_minor' => (int) $payment->amount_minor,
                'currency' => $payment->currency,
                'status' => $payment->fulfilled_at ? 'fulfilled' : 'verified',
                'created_at' => $payment->created_at,
            ]);

        if (ExplicitPermission::allows($actor, Permissions::SUBSCRIPTIONS_VIEW)) {
            $legacyPayments = $this->repository->listLegacySubscriptionTransactions($customerId)
                ->map(fn ($payment): array => [
                    'id' => (int) $payment->id,
                    'source' => 'subscription_transaction',
                    'gateway' => $payment->payment_type ?: 'unknown',
                    'reference' => $payment->transaction_id ? $this->maskReference((string) $payment->transaction_id) : null,
                    'purchase_type' => 'subscription',
                    'purchase_id' => $payment->subscriptions_id,
                    'amount_minor' => (int) round(((float) $payment->amount) * 100),
                    'currency' => $payment->currency_code ?: 'USD',
                    'status' => $payment->payment_status ?: 'unknown',
                    'created_at' => $payment->created_at,
                ]);
            $payments = $payments->concat($legacyPayments)->sortByDesc('created_at')->values();
        }

        $this->audit->record($actor, 'support.customer.payments_viewed', 'customer', $customerId, null, [
            'payment_count' => $payments->count(),
            'masked' => true,
        ]);

        return $payments;
    }

    public function customerDevices(User $actor, int $customerId): Collection
    {
        $this->repository->findCustomerOrFail($customerId);
        $devices = $this->repository->listCustomerDevices($customerId)
            ->map(fn (Device $device): array => [
                'id' => (int) $device->id,
                'device_name' => $device->device_name,
                'platform' => $device->platform,
                'active_profile' => $device->active_profile,
                'session_active' => (bool) $device->session_id,
                'last_activity' => $device->last_activity,
                'created_at' => $device->created_at,
            ]);

        $this->audit->record($actor, 'support.customer.devices_viewed', 'customer', $customerId, null, [
            'device_count' => $devices->count(),
        ]);

        return $devices;
    }

    public function customerPlayback(User $actor, int $customerId): array
    {
        $this->repository->findCustomerOrFail($customerId);
        $sessions = $this->repository->listPlaybackSessions($customerId);
        $events = $this->repository->listPlaybackDiagnosticEvents($customerId);

        $data = [
            'sessions' => $sessions->map(fn ($s) => [
                'id' => (int) $s->id,
                'session_reference' => substr((string) $s->session_id, 0, 8),
                'profile_id' => (int) $s->profile_id,
                'content_id' => $s->content_id,
                'content_type' => $s->content_type,
                'last_heartbeat_at' => $s->last_heartbeat_at,
                'expires_at' => $s->expires_at,
                'ended_at' => $s->ended_at,
            ]),
            'events' => $events->map(fn ($e) => [
                'id' => (int) $e->id,
                'session_reference' => $e->session_id ? substr((string) $e->session_id, 0, 8) : null,
                'event_code' => $e->event_code,
                'content_type' => $e->content_type,
                'content_id' => $e->content_id,
                'occurred_at' => $e->occurred_at,
            ]),
        ];

        $this->audit->record($actor, 'support.customer.playback_viewed', 'customer', $customerId, null, [
            'session_count' => $sessions->count(),
            'event_count' => $events->count(),
        ]);

        return $data;
    }

    public function revokePlaybackSession(User $actor, int $customerId, int $sessionId): array
    {
        $this->repository->findCustomerOrFail($customerId);

        return DB::transaction(function () use ($customerId, $sessionId, $actor): array {
            $item = $this->repository->findPlaybackSessionForUpdate($customerId, $sessionId);
            abort_if(! $item, 404);
            $wasActive = $item->ended_at === null;
            if ($wasActive) {
                $this->repository->endPlaybackSession($sessionId);
            }
            $this->audit->record($actor, 'support.playback_session.revoked', 'playback_session', $sessionId, ['ended' => ! $wasActive], ['ended' => true, 'customer_id' => $customerId]);

            return ['session_id' => $sessionId, 'revoked' => $wasActive];
        });
    }

    public function listTickets(array $filters): LengthAwarePaginator
    {
        $page = $this->repository->paginateTickets($filters);
        $page->getCollection()->transform(function (object $ticket): object {
            $ticket->sla = $this->sla->status($ticket);

            return $ticket;
        });

        return $page;
    }

    public function listAssignees(): Collection
    {
        return $this->repository->listSupportAssignees()
            ->map(fn (User $user): array => [
                'id' => (int) $user->id,
                'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->username,
                'email' => $user->email,
            ]);
    }

    public function createTicket(User $actor, array $data): object
    {
        $this->repository->findCustomerOrFail((int) $data['customer_id']);
        if (! empty($data['assigned_to'])) {
            $this->assertSupportAssignee((int) $data['assigned_to']);
        }

        return DB::transaction(function () use ($data, $actor): object {
            $createdAt = now();
            $category = $data['category'] ?? 'general';
            $priority = $data['priority'] ?? 'normal';
            $id = $this->repository->insertTicket([
                'public_id' => (string) Str::uuid(),
                'customer_id' => $data['customer_id'],
                'created_by' => $actor->id,
                'assigned_to' => $data['assigned_to'] ?? null,
                'subject' => trim($data['subject']),
                'description' => trim($data['description']),
                'category' => $category,
                'priority' => $priority,
                'status' => 'open',
                ...$this->sla->snapshot($category, $priority, $createdAt),
                'created_at' => $createdAt,
                'updated_at' => $createdAt,
            ]);
            $this->audit->record($actor, 'support.ticket.created', 'support_ticket', $id, null, ['customer_id' => $data['customer_id'], 'status' => 'open']);

            return $this->repository->findTicketById($id);
        });
    }

    public function showTicket(User $actor, int $ticketId): object
    {
        $item = $this->repository->findTicketById($ticketId);
        abort_if(! $item, 404);
        $item->sla = $this->sla->status($item);
        $item->notes = $this->repository->listTicketNotes($ticketId);
        $this->audit->record($actor, 'support.ticket.viewed', 'support_ticket', $ticketId, null, ['note_count' => $item->notes->count()]);

        return $item;
    }

    public function updateTicket(User $actor, int $ticketId, array $data): object
    {
        if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== null) {
            $this->assertSupportAssignee((int) $data['assigned_to']);
        }
        abort_if(! $data, 422);

        return DB::transaction(function () use ($ticketId, $data, $actor): object {
            $row = $this->repository->findTicketById($ticketId, true);
            abort_if(! $row, 404);
            $before = [
                'status' => $row->status,
                'category' => $row->category,
                'priority' => $row->priority,
                'assigned_to' => $row->assigned_to,
                'sla_policy_id' => $row->sla_policy_id,
                'sla_first_response_minutes' => $row->sla_first_response_minutes,
                'sla_resolution_minutes' => $row->sla_resolution_minutes,
                'first_response_due_at' => $row->first_response_due_at,
                'resolution_due_at' => $row->resolution_due_at,
            ];
            $updates = $data;
            if (isset($data['category']) || isset($data['priority'])) {
                $updates = array_merge($updates, $this->sla->snapshot($data['category'] ?? $row->category, $data['priority'] ?? $row->priority, Carbon::parse($row->created_at)));
            }
            if (($data['status'] ?? null) === 'resolved') {
                $updates['resolved_at'] = now();
            }
            if (isset($data['status']) && $data['status'] !== 'resolved') {
                $updates['resolved_at'] = null;
            }
            $updates['updated_at'] = now();
            $this->repository->updateTicket($ticketId, $updates);
            $this->audit->record($actor, 'support.ticket.updated', 'support_ticket', $ticketId, $before, $updates);

            $result = $this->repository->findTicketById($ticketId);
            $result->sla = $this->sla->status($result);

            return $result;
        });
    }

    public function addNote(User $actor, int $ticketId, string $note): object
    {
        return DB::transaction(function () use ($ticketId, $note, $actor): object {
            $row = $this->repository->findTicketById($ticketId, true);
            abort_if(! $row, 404);
            $noteId = $this->repository->insertTicketNote([
                'ticket_id' => $ticketId,
                'author_id' => $actor->id,
                'note' => trim($note),
                'is_internal' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor, 'support.ticket.note_added', 'support_ticket', $ticketId, null, ['note_id' => $noteId, 'internal' => true]);

            return $this->repository->findTicketNoteById($noteId);
        });
    }

    public function logFirstResponse(User $actor, int $ticketId, array $data): object
    {
        return DB::transaction(function () use ($ticketId, $data, $actor): object {
            $row = $this->repository->findTicketById($ticketId, true);
            abort_if(! $row, 404);
            abort_if($row->first_response_source === 'external_logged', 409, 'A first response has already been logged for this ticket.');

            $respondedAt = now();
            $noteId = $this->repository->insertTicketNote([
                'ticket_id' => $ticketId,
                'author_id' => $actor->id,
                'note' => '[External response logged via '.$data['channel'].'] '.trim($data['summary']),
                'is_internal' => true,
                'created_at' => $respondedAt,
                'updated_at' => $respondedAt,
            ]);
            $this->repository->updateTicket($ticketId, [
                'first_response_at' => $respondedAt,
                'first_response_source' => 'external_logged',
                'updated_at' => $respondedAt,
            ]);
            $this->audit->record(
                $actor,
                'support.ticket.response_logged',
                'support_ticket',
                $ticketId,
                ['first_response_at' => $row->first_response_at, 'first_response_source' => $row->first_response_source],
                ['first_response_at' => $respondedAt, 'first_response_source' => 'external_logged', 'channel' => $data['channel'], 'note_id' => $noteId]
            );

            return $this->repository->findTicketById($ticketId);
        });
    }

    public function escalateTicket(User $actor, int $ticketId, array $data): object
    {
        return DB::transaction(function () use ($ticketId, $data, $actor): object {
            $row = $this->repository->findTicketById($ticketId, true);
            abort_if(! $row, 404);
            $this->repository->updateTicket($ticketId, [
                'escalation_target' => $data['target'],
                'status' => 'escalated',
                'updated_at' => now(),
            ]);
            $this->repository->insertTicketNote([
                'ticket_id' => $ticketId,
                'author_id' => $actor->id,
                'note' => '[Escalation to '.$data['target'].'] '.trim($data['reason']),
                'is_internal' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
            $this->audit->record($actor, 'support.ticket.escalated', 'support_ticket', $ticketId, ['target' => $row->escalation_target], ['target' => $data['target']]);

            return $this->repository->findTicketById($ticketId);
        });
    }

    public function revokeDeviceSession(User $actor, int $customerId, int $deviceId): array
    {
        return DB::transaction(function () use ($customerId, $deviceId, $actor): array {
            $item = $this->repository->findDeviceForUpdate($customerId, $deviceId);
            $tokenId = $item->sanctum_token_id;
            $sessionId = $item->session_id;
            if ($tokenId) {
                $this->repository->endPlaybackSessionsForDeviceToken($customerId, (int) $tokenId);
                $this->repository->deletePersonalAccessToken((int) $tokenId);
            }
            $item->forceFill(['sanctum_token_id' => null, 'session_id' => null])->save();
            $this->audit->record($actor, 'support.device_session.revoked', 'device', $item->id, ['session_active' => (bool) $sessionId], ['session_active' => false]);

            return ['device_id' => $item->id, 'revoked' => (bool) $tokenId];
        });
    }

    public function replyToCustomer(User $actor, int $ticketId, string $message): object
    {
        return DB::transaction(function () use ($actor, $ticketId, $message): object {
            $row = $this->repository->findTicketById($ticketId, true);
            abort_if(! $row, 404);

            $now = now('UTC');
            $noteId = $this->repository->insertTicketNote([
                'ticket_id' => $ticketId,
                'author_id' => $actor->id,
                'note' => trim($message),
                'is_internal' => false,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            if ($row->first_response_at === null) {
                $this->repository->updateTicket($ticketId, [
                    'first_response_at' => $now,
                    'first_response_source' => 'admin_reply',
                    'updated_at' => $now,
                ]);
            }

            $this->audit->record($actor, 'support.ticket.customer_reply_sent', 'support_ticket', $ticketId, null, [
                'note_id' => $noteId,
                'internal' => false,
            ]);

            if (\Illuminate\Support\Facades\Schema::hasTable('notifications')) {
                DB::table('notifications')->insert([
                    'id' => (string) Str::uuid7(),
                    'type' => 'App\\Notifications\\SupportTicketReplyNotification',
                    'notifiable_type' => User::class,
                    'notifiable_id' => (int) $row->customer_id,
                    'data' => json_encode([
                        'ticket_id' => $ticketId,
                        'note_id' => $noteId,
                        'subject' => $row->subject,
                        'message' => mb_substr(trim($message), 0, 500),
                        'channel' => 'in_app',
                    ]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            }

            return $this->repository->findTicketNoteById($noteId);
        });
    }

    public function listAttachments(int $ticketId): Collection
    {
        abort_unless((bool) $this->repository->findTicketById($ticketId), 404);

        return $this->repository->listTicketAttachments($ticketId);
    }

    public function uploadAttachment(User $actor, int $ticketId, UploadedFile $file): object
    {
        $row = $this->repository->findTicketById($ticketId);
        abort_unless((bool) $row, 404);

        $id = (string) Str::uuid7();
        $path = Storage::disk('local')->putFile("support-attachments/{$ticketId}", $file);
        abort_if($path === false, 500, 'Unable to store support attachment.');

        $contents = (string) Storage::disk('local')->get($path);
        $hash = hash('sha256', $contents);
        $now = now('UTC');

        $scanStatus = 'clean';
        $scanReason = null;
        $signatures = ['<?php', '<?=', "\x7fELF", "<script", 'MZ'];
        foreach ($signatures as $sig) {
            if (str_starts_with($contents, $sig) || ($sig !== 'MZ' && stripos($contents, $sig) !== false)) {
                $scanStatus = 'quarantined';
                $scanReason = 'Blocked potentially unsafe executable or script content.';
                break;
            }
        }

        $this->repository->insertTicketAttachment([
            'id' => $id,
            'ticket_id' => $ticketId,
            'uploaded_by' => $actor->getKey(),
            'uploader_kind' => 'staff',
            'original_name' => mb_substr($file->getClientOriginalName(), 0, 255),
            'mime_type' => (string) ($file->getMimeType() ?? 'application/octet-stream'),
            'size_bytes' => (int) $file->getSize(),
            'storage_disk' => 'local',
            'storage_path' => $path,
            'sha256_hash' => $hash,
            'scan_status' => $scanStatus,
            'scan_reason' => $scanReason,
            'scanned_at' => $now,
            'quarantined_by' => $scanStatus === 'quarantined' ? $actor->getKey() : null,
            'quarantined_at' => $scanStatus === 'quarantined' ? $now : null,
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $this->audit->record($actor, 'support.ticket.attachment_uploaded', 'support_ticket', $ticketId, null, [
            'attachment_id' => $id,
            'mime_type' => $file->getMimeType(),
            'size_bytes' => $file->getSize(),
            'sha256_hash' => $hash,
            'scan_status' => $scanStatus,
        ]);

        return $this->repository->findTicketAttachment($ticketId, $id);
    }

    public function downloadAttachment(int $ticketId, string $attachmentId): StreamedResponse
    {
        $attachment = $this->repository->findTicketAttachment($ticketId, $attachmentId);
        abort_unless((bool) $attachment, 404, 'Support attachment not found.');
        abort_if(($attachment->scan_status ?? 'clean') === 'quarantined', 403, 'Attachment is quarantined and cannot be downloaded.');
        $disk = (string) ($attachment->storage_disk ?: 'local');
        abort_unless(Storage::disk($disk)->exists((string) $attachment->storage_path), 404, 'Attachment file missing from storage.');

        return Storage::disk($disk)->download((string) $attachment->storage_path, (string) $attachment->original_name, [
            'Content-Type' => (string) $attachment->mime_type,
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function quarantineAttachment(User $actor, int $ticketId, string $attachmentId, string $reason): object
    {
        $attachment = $this->repository->findTicketAttachment($ticketId, $attachmentId);
        abort_unless((bool) $attachment, 404, 'Support attachment not found.');

        $now = now('UTC');
        $this->repository->updateTicketAttachment($attachmentId, [
            'scan_status' => 'quarantined',
            'scan_reason' => trim($reason),
            'quarantined_by' => $actor->getKey(),
            'quarantined_at' => $now,
            'updated_at' => $now,
        ]);
        $this->audit->record($actor, 'support.ticket.attachment_quarantined', 'support_ticket_attachment', $attachmentId, [
            'scan_status' => $attachment->scan_status ?? 'clean',
        ], [
            'scan_status' => 'quarantined',
            'reason' => trim($reason),
        ]);

        return $this->repository->findTicketAttachment($ticketId, $attachmentId);
    }

    public function submitSurvey(User $actor, int $ticketId, int $rating, ?string $feedback): object
    {
        $row = $this->repository->findTicketById($ticketId);
        abort_unless((bool) $row, 404);
        abort_unless(in_array($row->status, ['resolved', 'closed'], true), 409, 'Satisfaction survey is only available for resolved or closed tickets.');

        $survey = $this->repository->upsertTicketSurvey($ticketId, $rating, $feedback !== null ? trim($feedback) : null);
        $this->audit->record($actor, 'support.ticket.survey_recorded', 'support_ticket', $ticketId, null, [
            'rating' => $rating,
        ]);

        return $survey;
    }

    public function getSurvey(int $ticketId): ?object
    {
        abort_unless((bool) $this->repository->findTicketById($ticketId), 404);

        return $this->repository->findTicketSurvey($ticketId);
    }

    public function escalateBreachedSlaTickets(?User $actor = null, int $limit = 100): array
    {
        $candidates = $this->repository->listOpenSlaCandidateTickets($limit);
        $now = now('UTC');
        $escalatedIds = [];

        foreach ($candidates as $ticket) {
            $slaStatus = $this->sla->status($ticket, $now);
            $breached = ($slaStatus['first_response_status'] ?? null) === 'breached'
                || ($slaStatus['resolution_status'] ?? null) === 'breached';
            if (! $breached) {
                continue;
            }

            $escalated = DB::transaction(function () use ($ticket, $actor, $now, $slaStatus): bool {
                $locked = $this->repository->findTicketById((int) $ticket->id, true);
                if (! $locked || $locked->status === 'escalated' || $locked->resolved_at !== null) {
                    return false;
                }

                $this->repository->updateTicket((int) $ticket->id, [
                    'status' => 'escalated',
                    'escalation_target' => 'tier_2_sla',
                    'updated_at' => $now,
                ]);
                $this->repository->insertTicketNote([
                    'ticket_id' => (int) $ticket->id,
                    'author_id' => $actor ? $actor->getKey() : (int) ($locked->assigned_to ?? $locked->created_by),
                    'note' => sprintf(
                        '[Automated SLA Escalation] First response: %s, Resolution: %s.',
                        $slaStatus['first_response_status'] ?? 'unknown',
                        $slaStatus['resolution_status'] ?? 'unknown'
                    ),
                    'is_internal' => true,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($actor) {
                    $this->audit->record($actor, 'support.ticket.sla_escalated', 'support_ticket', (int) $ticket->id, ['status' => $locked->status], ['status' => 'escalated', 'escalation_target' => 'tier_2_sla']);
                }

                return true;
            }, 3);

            if ($escalated) {
                $escalatedIds[] = (int) $ticket->id;
            }
        }

        return [
            'checked' => $candidates->count(),
            'escalated_count' => count($escalatedIds),
            'escalated_ticket_ids' => $escalatedIds,
        ];
    }

    private function assertSupportAssignee(int $userId): void
    {
        $user = $this->repository->findUserOrFail($userId);
        abort_unless(ExplicitPermission::allows($user, Permissions::SUPPORT_TICKETS_MANAGE), 422, 'Assignee must have support ticket access.');
    }

    private function customerSummary(User $user): array
    {
        return [
            'id' => (int) $user->id,
            'name' => trim(($user->first_name ?? '').' '.($user->last_name ?? '')) ?: $user->username,
            'email' => $user->email,
            'status' => (int) $user->status,
            'banned' => (bool) $user->is_banned,
            'created_at' => $user->created_at,
        ];
    }

    private function maskReference(string $reference): string
    {
        $length = strlen($reference);

        return $length <= 4 ? str_repeat('*', $length) : substr($reference, 0, 2).str_repeat('*', min(12, $length - 4)).substr($reference, -2);
    }

    private function median(array $values): ?int
    {
        sort($values);
        $count = count($values);
        if ($count === 0) {
            return null;
        }
        $middle = intdiv($count, 2);

        return $count % 2 ? $values[$middle] : (int) round(($values[$middle - 1] + $values[$middle]) / 2);
    }
}
