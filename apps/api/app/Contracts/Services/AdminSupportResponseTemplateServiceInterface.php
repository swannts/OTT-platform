<?php

namespace App\Contracts\Services;

use App\Models\User;
use Illuminate\Support\Collection;

interface AdminSupportResponseTemplateServiceInterface
{
    public function listTemplates(User $actor): Collection;

    public function createTemplate(User $actor, array $data): object;

    public function updateTemplate(User $actor, string $templateId, array $data): object;
}
