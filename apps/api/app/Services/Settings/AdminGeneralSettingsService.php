<?php

namespace App\Services\Settings;

use App\Contracts\Repositories\GeneralSettingsRepositoryInterface;
use App\Contracts\Services\AdminGeneralSettingsServiceInterface;
use App\Models\Setting;
use App\Models\User;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AdminGeneralSettingsService implements AdminGeneralSettingsServiceInterface
{
    /** Settings exposed here are intentionally limited to public business identity and contact data. */
    public const FIELDS = [
        'app_name' => ['label' => 'Business name', 'rules' => 'required|string|min:2|max:100'],
        'user_app_name' => ['label' => 'Customer-facing app name', 'rules' => 'required|string|min:2|max:100'],
        'helpline_number' => ['label' => 'Support phone', 'rules' => 'nullable|string|max:40'],
        'inquriy_email' => ['label' => 'Contact email', 'rules' => 'nullable|email|max:191'],
        'short_description' => ['label' => 'Short description', 'rules' => 'nullable|string|max:500'],
    ];

    public function __construct(
        private readonly GeneralSettingsRepositoryInterface $repository,
        private readonly AdminAuditLogger $audit,
    ) {
    }

    public function show(): array
    {
        $stored = $this->repository->getBusinessSettings(array_keys(self::FIELDS));
        $definitions = collect(config('setting_fields'))->pluck('elements')->flatten(1)->keyBy('name');

        $fields = [];
        foreach (self::FIELDS as $name => $definition) {
            $fields[$name] = [
                'label' => $definition['label'],
                'value' => $stored->get($name)?->val ?? ($definitions->get($name)['value'] ?? ''),
            ];
        }

        return $fields;
    }

    public function update(User $actor, array $changes, string $reason): array
    {
        $reason = trim($reason);

        DB::transaction(function () use ($changes, $actor, $reason): void {
            $before = [];
            foreach ($changes as $name => $value) {
                $record = $this->repository->findBusinessSettingForUpdate($name);
                $before[$name] = $record?->val;

                if ($record) {
                    $this->repository->updateSettingValue($record->getKey(), $value, $actor->getKey());
                } else {
                    $this->repository->insertBusinessSetting($name, $value, $actor->getKey());
                }
            }

            $this->audit->record($actor, 'settings.general.updated', Setting::class, 'general', $before, $changes + ['reason' => $reason]);
            DB::afterCommit(static fn () => Cache::forget('settings.all'));
        }, 3);

        return $this->show();
    }
}
