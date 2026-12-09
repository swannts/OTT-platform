<?php

namespace App\Services\Support;

use App\Contracts\Repositories\SupportResponseTemplateRepositoryInterface;
use App\Contracts\Services\AdminSupportResponseTemplateServiceInterface;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

final class AdminSupportResponseTemplateService implements AdminSupportResponseTemplateServiceInterface
{
    public function __construct(
        private readonly SupportResponseTemplateRepositoryInterface $templates,
        private readonly AdminAuditLogger $audit,
    ) {}

    public function listTemplates(User $actor): Collection
    {
        $onlyActive = ! ExplicitPermission::allows($actor, Permissions::SUPPORT_TEMPLATES_MANAGE);

        return $this->templates->listTemplates($onlyActive);
    }

    public function createTemplate(User $actor, array $data): object
    {
        $now = now('UTC');

        return DB::transaction(function () use ($data, $actor, $now): object {
            $record = [
                'id' => (string) Str::uuid7(),
                'title' => trim($data['title']),
                'title_bn' => trim($data['title_bn']),
                'category' => $data['category'] ?? null,
                'body_en' => trim($data['body_en']),
                'body_bn' => trim($data['body_bn']),
                'is_active' => $data['is_active'] ?? true,
                'created_by' => $actor->getKey(),
                'updated_by' => $actor->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ];
            $this->templates->insert($record);
            $this->audit->record(
                $actor,
                'support.response_template.created',
                'support_response_template',
                $record['id'],
                null,
                $this->auditValues($record, trim($data['reason']))
            );

            return (object) $record;
        }, 3);
    }

    public function updateTemplate(User $actor, string $templateId, array $data): object
    {
        return DB::transaction(function () use ($data, $actor, $templateId): object {
            $row = $this->templates->findForUpdate($templateId);
            abort_if($row === null, 404);
            $before = $this->auditValues((array) $row);
            $changes = [
                'title' => trim($data['title']),
                'title_bn' => trim($data['title_bn']),
                'category' => $data['category'] ?? null,
                'body_en' => trim($data['body_en']),
                'body_bn' => trim($data['body_bn']),
                'is_active' => $data['is_active'] ?? (bool) $row->is_active,
                'updated_by' => $actor->getKey(),
                'updated_at' => now('UTC'),
            ];
            $this->templates->update($templateId, $changes);
            $after = array_merge((array) $row, $changes);
            $this->audit->record(
                $actor,
                'support.response_template.updated',
                'support_response_template',
                $templateId,
                $before,
                $this->auditValues($after, trim($data['reason']))
            );

            return (object) $after;
        }, 3);
    }

    private function auditValues(array $values, ?string $reason = null): array
    {
        return collect($values)
            ->only(['title', 'title_bn', 'category', 'body_en', 'body_bn', 'is_active'])
            ->when($reason !== null, fn ($items) => $items->put('reason', $reason))
            ->all();
    }
}
