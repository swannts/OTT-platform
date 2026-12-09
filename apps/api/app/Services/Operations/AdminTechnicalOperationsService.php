<?php

namespace App\Services\Operations;

use App\Contracts\Repositories\TechnicalOperationsRepositoryInterface;
use App\Contracts\Services\AdminAutomationServiceInterface;
use App\Contracts\Services\AdminTechnicalOperationsServiceInterface;
use App\Models\User;
use App\Notifications\OperationsIncidentAlert;
use App\Notifications\OperationsIncidentInAppNotification;
use App\Services\AdminOperationsService;
use App\Services\PlaybackOperationsService;
use App\Support\Operations\OperationsEventLogger;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Notification;

final class AdminTechnicalOperationsService implements AdminTechnicalOperationsServiceInterface
{
    public function __construct(
        private readonly TechnicalOperationsRepositoryInterface $repository,
        private readonly AdminOperationsService $operations,
        private readonly PlaybackOperationsService $playback,
        private readonly AdminAutomationServiceInterface $automation,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function health(): array
    {
        return $this->operations->health();
    }

    public function playback(int $hours, ?string $eventCode, int $perPage): array
    {
        return $this->playback->inspect($hours, $eventCode, $perPage);
    }

    public function logs(?string $severity, int $perPage): LengthAwarePaginator
    {
        return $this->repository->paginateOperationsEvents($severity, $perPage);
    }

    public function jobs(int $perPage): LengthAwarePaginator
    {
        $jobs = $this->repository->paginateFailedJobs($perPage);
        $jobs->getCollection()->transform(function (object $job): array {
            $payload = json_decode((string) $job->payload, true);
            $name = data_get($payload, 'data.commandName');

            return [
                'id' => $job->uuid ?: (string) $job->id,
                'queue' => (string) $job->queue,
                'connection' => (string) $job->connection,
                'job_type' => is_string($name) ? class_basename($name) : 'Unknown job',
                'failed_at' => $job->failed_at,
                'retry_allowed' => in_array($name, $this->retryableJobs(), true),
            ];
        });

        return $jobs;
    }

    public function retryJob(User $actor, string $jobIdentifier): array
    {
        $record = $this->repository->findFailedJobByIdentifier($jobIdentifier);
        abort_if($record === null, 404);

        $payload = json_decode((string) $record->payload, true);
        $name = data_get($payload, 'data.commandName');
        abort_unless(is_string($name) && in_array($name, $this->retryableJobs(), true), 409, 'This job type is not approved for operations retry.');

        $id = $record->uuid ?: (string) $record->id;
        Artisan::call('queue:retry', ['id' => [$id]]);
        $this->audit->record($actor, 'operations.job.retry_requested', 'failed_job', $id, ['job_type' => class_basename($name)], ['status' => 'queued']);

        return ['id' => $id, 'job_type' => class_basename($name), 'status' => 'queued'];
    }

    public function incidents(array $filters): LengthAwarePaginator
    {
        return $this->repository->paginateIncidents($filters);
    }

    public function createIncident(User $actor, array $data): object
    {
        $incident = DB::transaction(function () use ($data, $actor): object {
            $now = now('UTC');
            $id = $this->repository->insertIncident([
                'title' => $data['title'],
                'summary' => $data['summary'],
                'severity' => $data['severity'],
                'status' => 'open',
                'affected_services' => json_encode(array_values(array_unique($data['affected_services'] ?? []))),
                'opened_by' => $actor->id,
                'assigned_to' => null,
                'resolved_by' => null,
                'acknowledged_at' => null,
                'resolved_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
            $this->audit->record($actor, 'operations.incident.created', 'operations_incident', $id, null, ['severity' => $data['severity'], 'status' => 'open']);
            $incident = $this->repository->findIncidentById($id);
            $this->automation->enqueueIncidentCreated($incident);
            $this->notifyIncidentStaff($incident, 'opened', (int) $actor->id);

            return $incident;
        });

        $this->notifyIncidentRoute($incident);

        return $incident;
    }

    public function updateIncident(User $actor, int $incidentId, array $data): object
    {
        $result = DB::transaction(function () use ($incidentId, $data, $actor): array {
            $row = $this->repository->findIncidentById($incidentId, true);
            abort_if($row === null, 404);
            $before = ['status' => $row->status, 'assigned_to' => $row->assigned_to];
            $update = array_intersect_key($data, array_flip(['status', 'assigned_to', 'summary']));
            if (array_key_exists('assigned_to', $data) && $data['assigned_to'] !== null) {
                $staff = $this->repository->findActiveIncidentAssignee((int) $data['assigned_to']);
                abort_unless($staff && ExplicitPermission::allows($staff, Permissions::OPERATIONS_INCIDENTS_MANAGE), 422, 'Incidents can only be assigned to active staff who can manage incidents.');
            }
            if (($data['status'] ?? null) === 'acknowledged' && $row->status === 'resolved') {
                abort(409, 'Reopen a resolved incident before acknowledging it again.');
            }
            if (($data['status'] ?? null) === 'acknowledged' && $row->acknowledged_at === null) {
                $update['acknowledged_at'] = now('UTC');
            }
            if (($data['status'] ?? null) === 'resolved') {
                $update['resolved_at'] = now('UTC');
                $update['resolved_by'] = $actor->id;
            } elseif (($data['status'] ?? null) === 'open') {
                $update['resolved_at'] = null;
                $update['resolved_by'] = null;
            }
            $update['updated_at'] = now('UTC');
            $this->repository->updateIncident($incidentId, $update);
            $after = ['status' => $update['status'] ?? $row->status, 'assigned_to' => $update['assigned_to'] ?? $row->assigned_to];
            $this->audit->record($actor, 'operations.incident.updated', 'operations_incident', $incidentId, $before, $after);
            $updatedIncident = $this->repository->findIncidentById($incidentId);
            $stateChanged = isset($data['status']) && $data['status'] !== $row->status;
            $assigneeChanged = array_key_exists('assigned_to', $data) && (int) ($data['assigned_to'] ?? 0) !== (int) ($row->assigned_to ?? 0);
            if ($stateChanged || $assigneeChanged) {
                $this->notifyIncidentStaff($updatedIncident, $stateChanged ? (string) $updatedIncident->status : 'assignment changed', (int) $actor->id);
            }

            return [
                'incident' => $updatedIncident,
                'state_changed' => $stateChanged,
            ];
        });

        if ($result['state_changed']) {
            $this->notifyIncidentRoute($result['incident']);
        }

        return $result['incident'];
    }

    private function notifyIncidentRoute(object $incident): void
    {
        $recipient = filter_var(config('operations.alerts.mail_to'), FILTER_VALIDATE_EMAIL);
        if ($recipient === false || $recipient === null) {
            return;
        }

        $severityOrder = ['low' => 1, 'medium' => 2, 'high' => 3, 'critical' => 4];
        $minimum = config('operations.alerts.minimum_severity', 'high');
        if (! isset($severityOrder[$incident->severity], $severityOrder[$minimum])
            || $severityOrder[$incident->severity] < $severityOrder[$minimum]) {
            return;
        }

        try {
            Notification::route('mail', $recipient)->notify(new OperationsIncidentAlert(
                (int) $incident->id,
                (string) $incident->severity,
                (string) $incident->status,
            ));
        } catch (\Throwable $exception) {
            Log::warning('Operations incident alert delivery failed.', ['exception' => $exception::class]);
            app(OperationsEventLogger::class)->record('operations.incident.alert_failed');
        }
    }

    private function notifyIncidentStaff(object $incident, string $event, int $actorId): void
    {
        $recipients = $this->repository->getIncidentRecipientsExcluding($actorId);

        foreach ($recipients as $recipient) {
            $recipient->notify(new OperationsIncidentInAppNotification(
                $event,
                (string) $incident->severity,
                (string) $incident->status,
            ));
        }
    }

    /** @return list<class-string> */
    private function retryableJobs(): array
    {
        return [\App\Jobs\DispatchMarketingCampaign::class, \App\Jobs\SendMarketingCampaignDelivery::class];
    }
}
