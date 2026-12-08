<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

final class AdminSupportResponseTemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $this->authorizePermission($request, 'support.templates.view');

        $query = DB::table('support_response_templates');
        if (! ExplicitPermission::allows($request->user(), 'support.templates.manage')) $query->where('is_active', true);

        return response()->json(['data' => $query->select(['id', 'title', 'title_bn', 'category', 'body_en', 'body_bn', 'is_active'])
            ->orderBy('category')->orderBy('title')->orderBy('id')->get()]);
    }

    public function store(Request $request, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'support.templates.manage');
        $data = $this->validated($request);
        $now = now('UTC');
        $template = DB::transaction(function () use ($data, $request, $audit, $now): object {
            $record = [
                'id' => (string) Str::uuid7(), 'title' => trim($data['title']), 'title_bn' => trim($data['title_bn']),
                'category' => $data['category'] ?? null, 'body_en' => trim($data['body_en']), 'body_bn' => trim($data['body_bn']),
                'is_active' => $data['is_active'] ?? true, 'created_by' => $request->user()->getKey(),
                'updated_by' => $request->user()->getKey(), 'created_at' => $now, 'updated_at' => $now,
            ];
            DB::table('support_response_templates')->insert($record);
            $audit->record($request->user(), 'support.response_template.created', 'support_response_template', $record['id'], null, $this->auditValues($record, $data['reason']));

            return (object) $record;
        }, 3);

        return response()->json(['data' => $template], 201);
    }

    public function update(Request $request, string $template, AdminAuditLogger $audit): JsonResponse
    {
        $this->authorizePermission($request, 'support.templates.manage');
        $data = $this->validated($request);
        $updated = DB::transaction(function () use ($data, $request, $audit, $template): object {
            $row = DB::table('support_response_templates')->where('id', $template)->lockForUpdate()->first();
            abort_if($row === null, 404);
            $before = $this->auditValues((array) $row);
            $changes = [
                'title' => trim($data['title']), 'title_bn' => trim($data['title_bn']),
                'category' => $data['category'] ?? null, 'body_en' => trim($data['body_en']), 'body_bn' => trim($data['body_bn']),
                'is_active' => $data['is_active'] ?? (bool) $row->is_active, 'updated_by' => $request->user()->getKey(), 'updated_at' => now('UTC'),
            ];
            DB::table('support_response_templates')->where('id', $template)->update($changes);
            $after = array_merge((array) $row, $changes);
            $audit->record($request->user(), 'support.response_template.updated', 'support_response_template', $template, $before, $this->auditValues($after, $data['reason']));

            return (object) $after;
        }, 3);

        return response()->json(['data' => $updated]);
    }

    private function validated(Request $request): array
    {
        $data = $request->validate([
            'title' => ['required', 'string', 'max:120'], 'title_bn' => ['required', 'string', 'max:120'],
            'category' => ['nullable', Rule::in(['account', 'billing', 'playback', 'device', 'subscription', 'general'])],
            'body_en' => ['required', 'string', 'min:3', 'max:5000'], 'body_bn' => ['required', 'string', 'min:3', 'max:5000'],
            'is_active' => ['sometimes', 'boolean'], 'reason' => ['required', 'string', 'min:8', 'max:500'],
        ]);

        foreach (['title', 'title_bn', 'body_en', 'body_bn', 'reason'] as $field) {
            $data[$field] = trim($data[$field]);
            if ($data[$field] === '') throw ValidationException::withMessages([$field => ['This field cannot contain only whitespace.']]);
        }

        return $data;
    }

    private function auditValues(array $values, ?string $reason = null): array
    {
        return collect($values)->only(['title', 'title_bn', 'category', 'body_en', 'body_bn', 'is_active'])
            ->when($reason !== null, fn ($items) => $items->put('reason', $reason))->all();
    }

    private function authorizePermission(Request $request, string $permission): void
    {
        abort_unless($request->user() && ExplicitPermission::allows($request->user(), $permission), 403);
    }
}
