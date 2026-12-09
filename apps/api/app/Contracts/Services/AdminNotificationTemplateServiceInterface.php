<?php

namespace App\Contracts\Services;

use App\Models\User;

interface AdminNotificationTemplateServiceInterface
{
    public function index(array $filters): array;

    public function show(int $templateId): array;

    public function update(User $actor, int $templateId, array $data): array;
}
