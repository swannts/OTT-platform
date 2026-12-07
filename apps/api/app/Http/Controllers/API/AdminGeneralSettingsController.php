<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Support\Rbac\AdminAuditLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AdminGeneralSettingsController extends Controller
{
    /** Settings exposed here are intentionally limited to public business identity and contact data. */
    private const FIELDS = [
        'app_name' => ['label' => 'Business name', 'rules' => 'required|string|min:2|max:100'],
        'user_app_name' => ['label' => 'Customer-facing app name', 'rules' => 'required|string|min:2|max:100'],
        'helpline_number' => ['label' => 'Support phone', 'rules' => 'nullable|string|max:40'],
        'inquriy_email' => ['label' => 'Contact email', 'rules' => 'nullable|email|max:191'],
        'short_description' => ['label' => 'Short description', 'rules' => 'nullable|string|max:500'],
    ];

    public function show()
    {
        $stored = Setting::query()->whereIn('name', array_keys(self::FIELDS))
            ->where('datatype', 'bussiness')->orderBy('id')->get(['name', 'val'])->keyBy('name');
        $definitions = collect(config('setting_fields'))->pluck('elements')->flatten(1)->keyBy('name');

        $fields = [];
        foreach (self::FIELDS as $name => $definition) {
            $fields[$name] = [
                'label' => $definition['label'],
                'value' => $stored->get($name)?->val ?? ($definitions->get($name)['value'] ?? ''),
            ];
        }

        return response()->json(['data' => $fields]);
    }

    public function update(Request $request, AdminAuditLogger $audit)
    {
        $data = $request->validate([
            'settings' => ['required', 'array', 'min:1'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);

        $unknown = array_diff(array_keys($data['settings']), array_keys(self::FIELDS));
        if ($unknown !== []) {
            throw ValidationException::withMessages(['settings' => 'One or more setting keys are not editable here.']);
        }

        $rules = [];
        foreach (self::FIELDS as $name => $definition) {
            if (array_key_exists($name, $data['settings'])) $rules["settings.{$name}"] = $definition['rules'];
        }
        $validated = validator($data, $rules)->validate();
        $actor = $request->user();
        $reason = trim($data['reason']);
        $changes = $validated['settings'];

        DB::transaction(function () use ($changes, $actor, $reason, $audit): void {
            $before = [];
            foreach ($changes as $name => $value) {
                $record = Setting::query()->where('name', $name)->where('datatype', 'bussiness')
                    ->orderBy('id')->lockForUpdate()->first(['id', 'val']);
                $before[$name] = $record?->val;

                if ($record) {
                    DB::table('settings')->where('id', $record->getKey())->update([
                        'val' => $value,
                        'updated_by' => $actor->getKey(),
                        'updated_at' => now(),
                    ]);
                } else {
                    DB::table('settings')->insert([
                        'name' => $name,
                        'val' => $value,
                        'type' => 'string',
                        'datatype' => 'bussiness',
                        'created_by' => $actor->getKey(),
                        'updated_by' => $actor->getKey(),
                        'created_at' => now(),
                        'updated_at' => now(),
                    ]);
                }
            }

            $audit->record($actor, 'settings.general.updated', Setting::class, 'general', $before,
                $changes + ['reason' => $reason]);
            DB::afterCommit(static fn () => Cache::forget('settings.all'));
        }, 3);

        return $this->show();
    }
}
