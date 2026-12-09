<?php

namespace App\Repositories\Notifications;

use App\Contracts\Repositories\NotificationTemplateRepositoryInterface;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Modules\NotificationTemplate\Models\NotificationTemplate;

class NotificationTemplateRepository implements NotificationTemplateRepositoryInterface
{
    public function paginate(array $filters, int $perPage): LengthAwarePaginator
    {
        $query = NotificationTemplate::query()->orderBy('type')->orderBy('id');

        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('type', 'like', $term)->orWhere('name', 'like', $term)->orWhere('label', 'like', $term));
        }

        if (array_key_exists('status', $filters)) {
            $query->where('status', (bool) $filters['status']);
        }

        return $query->paginate($perPage)->withQueryString();
    }

    public function getMappingsSummaryForTemplates(Collection $templateIds): Collection
    {
        return DB::table('notification_template_content_mapping')
            ->whereIn('template_id', $templateIds)
            ->whereNull('deleted_at')
            ->orderBy('language')
            ->orderBy('user_type')
            ->get(['template_id', 'language', 'user_type', 'subject', 'notification_subject', 'status']);
    }

    public function findOrFail(int $templateId, bool $lockForUpdate = false): NotificationTemplate
    {
        $query = NotificationTemplate::query();
        if ($lockForUpdate) {
            $query->lockForUpdate();
        }

        return $query->findOrFail($templateId);
    }

    public function getMappingsDetailForTemplate(int $templateId): Collection
    {
        return DB::table('notification_template_content_mapping')
            ->where('template_id', $templateId)
            ->whereNull('deleted_at')
            ->orderBy('language')
            ->orderBy('user_type')
            ->get([
                'id',
                'language',
                'user_type',
                'subject',
                'template_detail',
                'notification_subject',
                'notification_template_detail',
                'notification_message',
                'notification_link',
                'status',
            ]);
    }

    public function saveTemplate(NotificationTemplate $template): void
    {
        $template->save();
    }

    public function findMappingForUpdate(int $templateId, string $language, string $userType): ?object
    {
        return DB::table('notification_template_content_mapping')
            ->where([
                'template_id' => $templateId,
                'language' => $language,
                'user_type' => $userType,
            ])
            ->whereNull('deleted_at')
            ->lockForUpdate()
            ->first();
    }

    public function updateMapping(int $id, array $values): void
    {
        DB::table('notification_template_content_mapping')->where('id', $id)->update($values);
    }

    public function insertMapping(array $values): void
    {
        DB::table('notification_template_content_mapping')->insert($values);
    }
}
