<?php

namespace App\Http\Requests\API\Subscriptions;

use App\Support\Rbac\ExplicitPermission;
use App\Support\Rbac\Permissions;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

abstract class SaveSubscriptionPlanRequest extends FormRequest
{
    protected function authorizeTrialDays(string $primaryPermission): bool
    {
        if (! ExplicitPermission::allows($this->user(), $primaryPermission)) {
            return false;
        }
        if ($this->exists('trial_days') && ! ExplicitPermission::allows($this->user(), Permissions::SUBSCRIPTIONS_TRIALS_MANAGE)) {
            return false;
        }

        return true;
    }

    protected function planRules(bool $updating, ?int $planId = null): array
    {
        $req = $updating ? ['sometimes', 'required'] : ['required'];
        $uniqueIdentifier = 'unique:plan,identifier'.($planId !== null ? ','.$planId : '');

        $rules = [
            'name' => [...$req, 'string', 'max:120'],
            'name_translations' => ['sometimes', 'array:en,bn'],
            'name_translations.en' => ['nullable', 'string', 'max:120'],
            'name_translations.bn' => ['nullable', 'string', 'max:120'],
            'identifier' => $updating
                ? ['sometimes', 'required', 'string', 'max:120', 'alpha_dash', $uniqueIdentifier]
                : ['sometimes', 'nullable', 'string', 'max:120', 'alpha_dash', 'unique:plan,identifier'],
            'price' => [...$req, 'numeric', 'min:0', 'max:99999999'],
            'level' => [...$req, 'integer', 'min:0', 'max:10000'],
            'duration' => [...$req, 'in:day,week,month,year'],
            'duration_value' => [...$req, 'integer', 'min:1', 'max:120'],
            'trial_days' => ['sometimes', 'integer', 'min:0', 'max:90'],
            'limits' => ['sometimes', 'array'],
            'limits.device_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:100'],
            'limits.profile_limit' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:50'],
            'limits.simultaneous_streams' => ['sometimes', 'nullable', 'integer', 'min:1', 'max:10'],
            'limits.max_video_quality' => ['sometimes', 'nullable', 'integer', 'in:480,720,1080,1440,2160'],
            'description' => $updating ? ['sometimes', 'nullable', 'string', 'max:5000'] : ['nullable', 'string', 'max:5000'],
            'regional_prices' => ['sometimes', 'array', 'max:250'],
            'regional_prices.*.country_code' => ['required', 'string', 'regex:/^[A-Z]{2}$/', 'distinct', Rule::exists('countries', 'code')->where(fn ($query) => $query->where('status', 1)->whereNull('deleted_at'))],
            'regional_prices.*.currency_code' => ['required', 'string', 'regex:/^[A-Z]{3}$/', Rule::exists('currencies', 'currency_code')->where(fn ($query) => $query->whereNull('deleted_at')->whereIn('no_of_decimal', [0, 2]))],
            'regional_prices.*.amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:99999999'],
        ];

        if (! $updating) {
            $rules['status'] = ['sometimes', 'boolean'];
        }

        return $rules;
    }
}
