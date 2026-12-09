<?php

namespace App\Repositories\Support;

use App\Contracts\Repositories\SupportRepositoryInterface;
use App\Models\Device;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Sanctum\PersonalAccessToken;

final class SupportRepository implements SupportRepositoryInterface
{
    public function getOverviewMetrics(): array
    {
        $tickets = DB::table('support_tickets');

        return [
            'open_tickets' => (clone $tickets)->whereNotIn('status', ['resolved', 'closed'])->count(),
            'unassigned_tickets' => (clone $tickets)->whereNull('assigned_to')->whereNotIn('status', ['resolved', 'closed'])->count(),
            'escalated_tickets' => (clone $tickets)->where('status', 'escalated')->count(),
            'resolved_last_7_days' => (clone $tickets)->where('status', 'resolved')->where('resolved_at', '>=', now()->subDays(7))->count(),
            'resolved_durations' => DB::table('support_tickets')->whereNotNull('resolved_at')
                ->selectRaw('TIMESTAMPDIFF(SECOND, created_at, resolved_at) as duration_seconds')->pluck('duration_seconds')->filter(),
            'response_durations' => DB::table('support_tickets')->where('first_response_source', 'external_logged')->whereNotNull('first_response_at')
                ->selectRaw('TIMESTAMPDIFF(SECOND, created_at, first_response_at) as duration_seconds')->pluck('duration_seconds')->filter(),
            'unconfigured_sla_tickets' => (clone $tickets)->whereNull('sla_first_response_minutes')->whereNotIn('status', ['resolved', 'closed'])->count(),
            'unverified_response_history' => (clone $tickets)->whereNotNull('first_response_at')->whereNull('first_response_source')->count(),
            'response_sla_breaches' => (clone $tickets)->whereNotNull('sla_first_response_minutes')->where(function ($query): void {
                $query->where(function ($pending): void {
                    $pending->whereNull('first_response_at')->where('first_response_due_at', '<', now());
                })->orWhere(function ($recorded): void {
                    $recorded->where('first_response_source', 'external_logged')->whereColumn('first_response_at', '>', 'first_response_due_at');
                });
            })->count(),
            'resolution_sla_breaches' => (clone $tickets)->whereNotNull('sla_resolution_minutes')->where(function ($query): void {
                $query->where(function ($pending): void {
                    $pending->whereNull('resolved_at')->whereNotIn('status', ['resolved', 'closed'])->where('resolution_due_at', '<', now());
                })->orWhereColumn('resolved_at', '>', 'resolution_due_at');
            })->count(),
        ];
    }

    public function listSlaPolicies(): Collection
    {
        return DB::table('support_sla_policies')->orderBy('category')->orderBy('priority')->get();
    }

    public function upsertSlaPolicy(string $category, string $priority, array $values, int|string $actorId): array
    {
        $before = DB::table('support_sla_policies')->where(compact('category', 'priority'))->first();
        $now = now();
        $id = $before?->id ?? (string) Str::uuid7();

        DB::table('support_sla_policies')->upsert([[
            'id' => $id,
            'category' => $category,
            'priority' => $priority,
            'first_response_minutes' => (int) $values['first_response_minutes'],
            'resolution_minutes' => (int) $values['resolution_minutes'],
            'is_active' => (bool) $values['is_active'],
            'updated_by' => $actorId,
            'created_at' => $before?->created_at ?? $now,
            'updated_at' => $now,
        ]], ['category', 'priority'], ['first_response_minutes', 'resolution_minutes', 'is_active', 'updated_by', 'updated_at']);

        return [$before, DB::table('support_sla_policies')->where(compact('category', 'priority'))->first()];
    }

    public function searchCustomers(string $term, int $perPage): LengthAwarePaginator
    {
        return User::query()->whereDoesntHave('roles')->where(function ($query) use ($term): void {
            if (ctype_digit($term)) {
                $query->orWhere('id', (int) $term);
            }
            $query->orWhere('email', 'like', '%'.$term.'%')
                ->orWhere('username', 'like', '%'.$term.'%')
                ->orWhere('first_name', 'like', '%'.$term.'%')
                ->orWhere('last_name', 'like', '%'.$term.'%');
        })->orderBy('id')->paginate($perPage, ['id', 'first_name', 'last_name', 'username', 'email', 'status', 'is_banned', 'created_at']);
    }

    public function findCustomerSummaryOrFail(int $customerId): User
    {
        return User::query()->whereDoesntHave('roles')
            ->select(['id', 'first_name', 'last_name', 'username', 'email', 'status', 'is_banned', 'is_subscribe', 'created_at', 'email_verified_at', 'last_notification_seen'])
            ->findOrFail($customerId);
    }

    public function findCustomerOrFail(int $customerId): User
    {
        return User::query()->whereDoesntHave('roles')->findOrFail($customerId);
    }

    public function listCustomerSubscriptions(int $userId): Collection
    {
        return DB::table('subscriptions')
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->limit(20)
            ->get(['id', 'name', 'identifier', 'status', 'start_date', 'end_date', 'amount', 'level']);
    }

    public function listVerifiedPayments(int $userId): Collection
    {
        return DB::table('verified_payments')
            ->where('user_id', $userId)
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'gateway', 'provider_reference', 'purchase_type', 'purchase_id', 'amount_minor', 'currency', 'fulfilled_at', 'created_at']);
    }

    public function listLegacySubscriptionTransactions(int $userId): Collection
    {
        return DB::table('subscriptions_transactions')
            ->where('user_id', $userId)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->limit(50)
            ->get(['id', 'subscriptions_id', 'payment_type', 'transaction_id', 'amount', 'currency_code', 'payment_status', 'created_at']);
    }

    public function listCustomerDevices(int $userId): EloquentCollection
    {
        return Device::query()
            ->where('user_id', $userId)
            ->orderByDesc('last_activity')
            ->limit(100)
            ->get(['id', 'device_id', 'device_name', 'platform', 'active_profile', 'session_id', 'last_activity', 'created_at']);
    }

    public function listPlaybackSessions(int $userId): Collection
    {
        return DB::table('playback_sessions')
            ->where('user_id', $userId)
            ->orderByDesc('updated_at')
            ->limit(50)
            ->get(['id', 'session_id', 'profile_id', 'content_id', 'content_type', 'last_heartbeat_at', 'expires_at', 'ended_at']);
    }

    public function listPlaybackDiagnosticEvents(int $userId): Collection
    {
        return DB::table('playback_diagnostic_events')
            ->where('user_id', $userId)
            ->orderByDesc('occurred_at')
            ->limit(100)
            ->get(['id', 'session_id', 'event_code', 'content_type', 'content_id', 'occurred_at']);
    }

    public function findPlaybackSessionForUpdate(int $customerId, int $sessionId): ?object
    {
        return DB::table('playback_sessions')
            ->where('user_id', $customerId)
            ->where('id', $sessionId)
            ->lockForUpdate()
            ->first();
    }

    public function endPlaybackSession(int $sessionId): void
    {
        DB::table('playback_sessions')->where('id', $sessionId)->update(['ended_at' => now(), 'updated_at' => now()]);
    }

    public function paginateTickets(array $filters): LengthAwarePaginator
    {
        $query = DB::table('support_tickets')->select([
            'id', 'public_id', 'customer_id', 'subject', 'category', 'priority', 'status',
            'escalation_target', 'assigned_to', 'created_at', 'first_response_at',
            'first_response_source', 'resolved_at', 'sla_first_response_minutes',
            'sla_resolution_minutes', 'first_response_due_at', 'resolution_due_at',
        ]);

        if (! empty($filters['search'])) {
            $term = trim((string) $filters['search']);
            $query->where(function ($searchQuery) use ($term): void {
                if (ctype_digit($term)) {
                    $searchQuery->orWhere('support_tickets.id', (int) $term)
                        ->orWhere('support_tickets.customer_id', (int) $term);
                }
                $searchQuery->orWhere('support_tickets.subject', 'like', '%'.$term.'%')
                    ->orWhere('support_tickets.public_id', 'like', '%'.$term.'%');
            });
        }

        foreach (['status', 'priority', 'category'] as $filter) {
            if (isset($filters[$filter])) {
                $query->where('support_tickets.'.$filter, $filters[$filter]);
            }
        }

        if (isset($filters['assigned_to'])) {
            if ($filters['assigned_to'] === 'unassigned') {
                $query->whereNull('support_tickets.assigned_to');
            } else {
                $query->where('support_tickets.assigned_to', (int) $filters['assigned_to']);
            }
        }

        if (isset($filters['escalated'])) {
            $filters['escalated'] === '1'
                ? $query->whereNotNull('support_tickets.escalation_target')
                : $query->whereNull('support_tickets.escalation_target');
        }

        if (($filters['sla'] ?? null) === 'unconfigured') {
            $query->whereNull('sla_first_response_minutes')->whereNotIn('status', ['resolved', 'closed']);
        } elseif (($filters['sla'] ?? null) === 'unverified') {
            $query->whereNotNull('first_response_at')->whereNull('first_response_source');
        } elseif (($filters['sla'] ?? null) === 'breached') {
            $query->where(function ($slaQuery): void {
                $slaQuery->where(function ($response): void {
                    $response->whereNotNull('sla_first_response_minutes')->where(function ($state): void {
                        $state->where(function ($pending): void {
                            $pending->whereNull('first_response_at')->where('first_response_due_at', '<', now());
                        })->orWhere(function ($recorded): void {
                            $recorded->where('first_response_source', 'external_logged')->whereColumn('first_response_at', '>', 'first_response_due_at');
                        });
                    });
                })->orWhere(function ($resolution): void {
                    $resolution->whereNotNull('sla_resolution_minutes')->where(function ($state): void {
                        $state->where(function ($pending): void {
                            $pending->whereNull('resolved_at')->whereNotIn('status', ['resolved', 'closed'])->where('resolution_due_at', '<', now());
                        })->orWhereColumn('resolved_at', '>', 'resolution_due_at');
                    });
                });
            });
        }

        return $query->orderByDesc('support_tickets.created_at')->paginate((int) ($filters['per_page'] ?? 25));
    }

    public function listSupportAssignees(): EloquentCollection
    {
        return User::query()->where('status', 1)->where(function ($query): void {
            $query->whereHas('permissions', fn ($permissions) => $permissions->where('name', 'support.tickets.manage'))
                ->orWhereHas('roles', fn ($roles) => $roles->where('roles.is_active', true)->whereHas('permissions', fn ($permissions) => $permissions->where('name', 'support.tickets.manage')));
        })->orderBy('id')->get(['id', 'first_name', 'last_name', 'username', 'email']);
    }

    public function findUserOrFail(int $userId): User
    {
        return User::query()->findOrFail($userId);
    }

    public function insertTicket(array $attributes): int
    {
        return DB::table('support_tickets')->insertGetId($attributes);
    }

    public function findTicketById(int $ticketId, bool $lock = false): ?object
    {
        $query = DB::table('support_tickets')->where('id', $ticketId);
        if ($lock) {
            $query->lockForUpdate();
        }

        return $query->first();
    }

    public function updateTicket(int $ticketId, array $attributes): void
    {
        DB::table('support_tickets')->where('id', $ticketId)->update($attributes);
    }

    public function listTicketNotes(int $ticketId): Collection
    {
        return DB::table('support_ticket_notes')
            ->where('ticket_id', $ticketId)
            ->orderBy('id')
            ->get(['id', 'author_id', 'note', 'is_internal', 'created_at']);
    }

    public function insertTicketNote(array $attributes): int
    {
        return DB::table('support_ticket_notes')->insertGetId($attributes);
    }

    public function findTicketNoteById(int $noteId): ?object
    {
        return DB::table('support_ticket_notes')->find($noteId);
    }

    public function findDeviceForUpdate(int $customerId, int $deviceId): Device
    {
        return Device::query()->where('user_id', $customerId)->whereKey($deviceId)->lockForUpdate()->firstOrFail();
    }

    public function endPlaybackSessionsForDeviceToken(int $customerId, int $tokenId): void
    {
        DB::table('playback_sessions')
            ->where('user_id', $customerId)
            ->where('device_token_id', $tokenId)
            ->whereNull('ended_at')
            ->update(['ended_at' => now(), 'updated_at' => now()]);
    }

    public function deletePersonalAccessToken(int $tokenId): void
    {
        PersonalAccessToken::query()->whereKey($tokenId)->delete();
    }

    public function listTicketAttachments(int $ticketId): Collection
    {
        return DB::table('support_ticket_attachments')
            ->where('ticket_id', $ticketId)
            ->orderByDesc('created_at')
            ->get(['id', 'ticket_id', 'note_id', 'uploaded_by', 'uploader_kind', 'original_name', 'mime_type', 'size_bytes', 'sha256_hash', 'scan_status', 'scan_reason', 'scanned_at', 'quarantined_at', 'created_at']);
    }

    public function insertTicketAttachment(array $attributes): void
    {
        DB::table('support_ticket_attachments')->insert($attributes);
    }

    public function findTicketAttachment(int $ticketId, string $attachmentId): ?object
    {
        return DB::table('support_ticket_attachments')
            ->where('ticket_id', $ticketId)
            ->where('id', $attachmentId)
            ->first();
    }

    public function updateTicketAttachment(string $attachmentId, array $attributes): void
    {
        DB::table('support_ticket_attachments')->where('id', $attachmentId)->update($attributes);
    }

    public function upsertTicketSurvey(int $ticketId, int $rating, ?string $feedback): object
    {
        $now = now('UTC');
        $existing = $this->findTicketSurvey($ticketId);
        if ($existing) {
            DB::table('support_ticket_surveys')->where('id', $existing->id)->update([
                'rating' => $rating,
                'feedback' => $feedback,
                'submitted_at' => $now,
                'updated_at' => $now,
            ]);
        } else {
            DB::table('support_ticket_surveys')->insert([
                'id' => (string) \Illuminate\Support\Str::uuid7(),
                'ticket_id' => $ticketId,
                'rating' => $rating,
                'feedback' => $feedback,
                'submitted_at' => $now,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        return $this->findTicketSurvey($ticketId);
    }

    public function findTicketSurvey(int $ticketId): ?object
    {
        return DB::table('support_ticket_surveys')->where('ticket_id', $ticketId)->first();
    }

    public function listOpenSlaCandidateTickets(int $limit = 100): Collection
    {
        return DB::table('support_tickets')
            ->whereIn('status', ['open', 'in_progress', 'pending_customer'])
            ->whereNull('resolved_at')
            ->orderBy('created_at')
            ->limit($limit)
            ->get();
    }
}
