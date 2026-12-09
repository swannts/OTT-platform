<?php

namespace App\Services\Support;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;

final class SupportSlaService
{
    public function snapshot(string $category, string $priority, CarbonInterface $createdAt): array
    {
        $policy = DB::table('support_sla_policies')->where('category', $category)
            ->where('priority', $priority)->where('is_active', true)->lockForShare()->first();

        if (! $policy) {
            return [
                'sla_policy_id' => null,
                'sla_first_response_minutes' => null,
                'sla_resolution_minutes' => null,
                'first_response_due_at' => null,
                'resolution_due_at' => null,
            ];
        }

        return [
            'sla_policy_id' => $policy->id,
            'sla_first_response_minutes' => (int) $policy->first_response_minutes,
            'sla_resolution_minutes' => (int) $policy->resolution_minutes,
            'first_response_due_at' => \Illuminate\Support\Carbon::parse($createdAt)->addMinutes((int) $policy->first_response_minutes),
            'resolution_due_at' => \Illuminate\Support\Carbon::parse($createdAt)->addMinutes((int) $policy->resolution_minutes),
        ];
    }

    public function status(object $ticket, ?CarbonInterface $now = null): array
    {
        $now ??= now();
        $responseStatus = ! empty($ticket->first_response_at) && ($ticket->first_response_source ?? null) !== 'external_logged'
            ? 'unverified_history'
            : $this->deadlineStatus($ticket->first_response_at ?? null, $ticket->first_response_due_at ?? null, $ticket, $now, 'sla_first_response_minutes');

        return [
            'response' => $responseStatus,
            'resolution' => $this->deadlineStatus($ticket->resolved_at ?? null, $ticket->resolution_due_at ?? null, $ticket, $now, 'sla_resolution_minutes'),
            'clock' => 'elapsed_calendar_time',
        ];
    }

    private function deadlineStatus(?string $completedAt, ?string $dueAt, object $ticket, CarbonInterface $now, string $snapshotField): string
    {
        if (($ticket->{$snapshotField} ?? null) === null) {
            return 'not_configured';
        }
        if (! $dueAt) {
            return 'not_applicable';
        }

        $due = \Illuminate\Support\Carbon::parse($dueAt);
        if ($completedAt) {
            return \Illuminate\Support\Carbon::parse($completedAt)->lte($due) ? 'met' : 'breached';
        }
        if ($snapshotField === 'sla_resolution_minutes' && in_array($ticket->status ?? '', ['resolved', 'closed'], true)) {
            return 'not_applicable';
        }

        return $now->gt($due) ? 'overdue' : 'on_track';
    }
}
