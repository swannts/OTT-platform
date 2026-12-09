<?php

namespace App\Contracts\Repositories;

use Illuminate\Support\Collection;

interface GeneralSettingsRepositoryInterface
{
    public function getBusinessSettings(array $names): Collection;

    public function findBusinessSettingForUpdate(string $name): ?object;

    public function updateSettingValue(int $id, mixed $value, int $actorId): void;

    public function insertBusinessSetting(string $name, mixed $value, int $actorId): void;
}
