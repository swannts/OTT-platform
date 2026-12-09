<?php

namespace App\Repositories\Settings;

use App\Contracts\Repositories\GeneralSettingsRepositoryInterface;
use App\Models\Setting;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class GeneralSettingsRepository implements GeneralSettingsRepositoryInterface
{
    public function getBusinessSettings(array $names): Collection
    {
        return Setting::query()
            ->whereIn('name', $names)
            ->where('datatype', 'bussiness')
            ->orderBy('id')
            ->get(['name', 'val'])
            ->keyBy('name');
    }

    public function findBusinessSettingForUpdate(string $name): ?object
    {
        return Setting::query()
            ->where('name', $name)
            ->where('datatype', 'bussiness')
            ->orderBy('id')
            ->lockForUpdate()
            ->first(['id', 'val']);
    }

    public function updateSettingValue(int $id, mixed $value, int $actorId): void
    {
        DB::table('settings')->where('id', $id)->update([
            'val' => $value,
            'updated_by' => $actorId,
            'updated_at' => now(),
        ]);
    }

    public function insertBusinessSetting(string $name, mixed $value, int $actorId): void
    {
        DB::table('settings')->insert([
            'name' => $name,
            'val' => $value,
            'type' => 'string',
            'datatype' => 'bussiness',
            'created_by' => $actorId,
            'updated_by' => $actorId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
