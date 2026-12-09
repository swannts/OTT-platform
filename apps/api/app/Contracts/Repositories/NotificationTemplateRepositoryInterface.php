<?php

namespace App\Contracts\Repositories;

use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
use Modules\NotificationTemplate\Models\NotificationTemplate;

interface NotificationTemplateRepositoryInterface
{
    public function paginate(array $filters, int $perPage): LengthAwarePaginator;

    public function getMappingsSummaryForTemplates(Collection $templateIds): Collection;

    public function findOrFail(int $templateId, bool $lockForUpdate = false): NotificationTemplate;

    public function getMappingsDetailForTemplate(int $templateId): Collection;

    public function saveTemplate(NotificationTemplate $template): void;

    public function findMappingForUpdate(int $templateId, string $language, string $userType): ?object;

    public function updateMapping(int $id, array $values): void;

    public function insertMapping(array $values): void;
}
