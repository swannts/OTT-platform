<?php

namespace App\Services\Notifications;

use App\Contracts\Repositories\NotificationTemplateRepositoryInterface;
use App\Contracts\Services\AdminNotificationTemplateServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\DB;
use Modules\NotificationTemplate\Models\NotificationTemplate;

class AdminNotificationTemplateService implements AdminNotificationTemplateServiceInterface
{
    public function __construct(
        private readonly NotificationTemplateRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function index(array $filters): array
    {
        $page = $this->repository->paginate($filters, (int) ($filters['per_page'] ?? 25));
        $ids = $page->getCollection()->pluck('id');
        $mappings = $this->repository->getMappingsSummaryForTemplates($ids);

        return [
            'data' => $page->getCollection()->map(fn (NotificationTemplate $template): array => [
                'id' => $template->id,
                'name' => $template->name,
                'label' => $template->label,
                'type' => $template->type,
                'status' => (bool) $template->status,
                'channels' => $template->channels ?? [],
                'mappings' => $mappings->where('template_id', $template->id)->values(),
                'updated_at' => $template->updated_at?->toIso8601String(),
            ])->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
            'channels' => config('notificationtemplate.channels', []),
        ];
    }

    public function show(int $templateId): array
    {
        $record = $this->repository->findOrFail($templateId);
        $mappings = $this->repository->getMappingsDetailForTemplate($record->id);

        return [
            'data' => [
                'id' => $record->id,
                'name' => $record->name,
                'label' => $record->label,
                'type' => $record->type,
                'description' => $record->description,
                'status' => (bool) $record->status,
                'channels' => $record->channels ?? [],
                'mappings' => $mappings,
            ],
            'channel_options' => config('notificationtemplate.channels', []),
        ];
    }

    public function update(User $actor, int $templateId, array $data): array
    {
        abort_if(empty($data['mapping']), 422, 'Template content is required.');
        $reason = trim($data['reason']);

        DB::transaction(function () use ($actor, $templateId, $data, $reason): void {
            $record = $this->repository->findOrFail($templateId, true);
            $before = ['status' => (bool) $record->status, 'channels' => $record->channels ?? []];
            if (array_key_exists('status', $data)) {
                $record->status = $data['status'];
            }
            if (array_key_exists('channels', $data)) {
                $record->channels = $data['channels'];
            }
            $record->updated_by = $actor->getKey();
            $this->repository->saveTemplate($record);

            $key = ['template_id' => $record->id, 'language' => $data['language'], 'user_type' => $data['user_type']];
            $mapping = $this->repository->findMappingForUpdate($record->id, $data['language'], $data['user_type']);
            $mappingValues = $data['mapping'] + ['updated_at' => now(), 'updated_by' => $actor->getKey()];

            if ($mapping) {
                $this->repository->updateMapping($mapping->id, $mappingValues);
            } else {
                $this->repository->insertMapping($key + $mappingValues + [
                    'status' => true,
                    'created_at' => now(),
                    'created_by' => $actor->getKey(),
                ]);
            }

            $this->audit->record(
                $actor,
                'notification.template.updated',
                NotificationTemplate::class,
                $record->id,
                $before,
                [
                    'language' => $data['language'],
                    'user_type' => $data['user_type'],
                    'fields' => array_keys($data['mapping']),
                    'reason' => $reason,
                ]
            );
        }, 3);

        return $this->show($templateId);
    }
}
