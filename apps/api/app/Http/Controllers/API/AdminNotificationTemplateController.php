<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Support\Rbac\AdminAuditLogger;
use App\Support\Rbac\ExplicitPermission;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Modules\NotificationTemplate\Models\NotificationTemplate;

final class AdminNotificationTemplateController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'marketing.notifications.manage'), 403);
        $filters = $request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', 'boolean'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);
        $query = NotificationTemplate::query()->orderBy('type')->orderBy('id');
        if (! empty($filters['search'])) {
            $term = '%'.addcslashes(trim($filters['search']), '%_\\').'%';
            $query->where(fn ($builder) => $builder->where('type', 'like', $term)->orWhere('name', 'like', $term)->orWhere('label', 'like', $term));
        }
        if (array_key_exists('status', $filters)) $query->where('status', (bool) $filters['status']);

        $page = $query->paginate($filters['per_page'] ?? 25)->withQueryString();
        $ids = $page->getCollection()->pluck('id');
        $mappings = DB::table('notification_template_content_mapping')->whereIn('template_id', $ids)
            ->whereNull('deleted_at')->orderBy('language')->orderBy('user_type')->get(['template_id', 'language', 'user_type', 'subject', 'notification_subject', 'status']);

        return response()->json([
            'data' => $page->getCollection()->map(fn (NotificationTemplate $template): array => [
                'id' => $template->id, 'name' => $template->name, 'label' => $template->label, 'type' => $template->type,
                'status' => (bool) $template->status, 'channels' => $template->channels ?? [],
                'mappings' => $mappings->where('template_id', $template->id)->values(),
                'updated_at' => $template->updated_at?->toIso8601String(),
            ])->values(),
            'meta' => ['current_page' => $page->currentPage(), 'last_page' => $page->lastPage(), 'per_page' => $page->perPage(), 'total' => $page->total()],
            'channels' => config('notificationtemplate.channels', []),
        ]);
    }

    public function show(Request $request, int $template): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'marketing.notifications.manage'), 403);
        $record = NotificationTemplate::query()->findOrFail($template);
        $mappings = DB::table('notification_template_content_mapping')->where('template_id', $record->id)
            ->whereNull('deleted_at')->orderBy('language')->orderBy('user_type')->get([
                'id', 'language', 'user_type', 'subject', 'template_detail', 'notification_subject',
                'notification_template_detail', 'notification_message', 'notification_link', 'status',
            ]);

        return response()->json(['data' => [
            'id' => $record->id, 'name' => $record->name, 'label' => $record->label, 'type' => $record->type,
            'description' => $record->description, 'status' => (bool) $record->status,
            'channels' => $record->channels ?? [], 'mappings' => $mappings,
        ], 'channel_options' => config('notificationtemplate.channels', [])]);
    }

    public function update(Request $request, int $template, AdminAuditLogger $audit): JsonResponse
    {
        abort_unless(ExplicitPermission::allows($request->user(), 'marketing.notifications.manage'), 403);
        $data = $request->validate([
            'status' => ['sometimes', 'boolean'],
            'channels' => ['sometimes', 'array'],
            'channels.IS_MAIL' => ['sometimes', 'boolean'],
            'channels.PUSH_NOTIFICATION' => ['sometimes', 'boolean'],
            'language' => ['required', Rule::in(['en', 'bn'])],
            'user_type' => ['required', Rule::in(['user', 'admin', 'demo_admin'])],
            'mapping.subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mapping.template_detail' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'mapping.notification_subject' => ['sometimes', 'nullable', 'string', 'max:255'],
            'mapping.notification_template_detail' => ['sometimes', 'nullable', 'string', 'max:20000'],
            'mapping.notification_message' => ['sometimes', 'nullable', 'string', 'max:4000'],
            'mapping.notification_link' => ['sometimes', 'nullable', 'string', 'max:2048'],
            'mapping.status' => ['sometimes', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        abort_if(empty($data['mapping']), 422, 'Template content is required.');
        $reason = trim($data['reason']);

        DB::transaction(function () use ($request, $template, $data, $reason, $audit): void {
            $record = NotificationTemplate::query()->lockForUpdate()->findOrFail($template);
            $before = ['status' => (bool) $record->status, 'channels' => $record->channels ?? []];
            if (array_key_exists('status', $data)) $record->status = $data['status'];
            if (array_key_exists('channels', $data)) $record->channels = $data['channels'];
            $record->updated_by = $request->user()->getKey();
            $record->save();

            $key = ['template_id' => $record->id, 'language' => $data['language'], 'user_type' => $data['user_type']];
            $mapping = DB::table('notification_template_content_mapping')->where($key)->whereNull('deleted_at')->lockForUpdate()->first();
            $mappingValues = $data['mapping'] + ['updated_at' => now(), 'updated_by' => $request->user()->getKey()];
            if ($mapping) DB::table('notification_template_content_mapping')->where('id', $mapping->id)->update($mappingValues);
            else DB::table('notification_template_content_mapping')->insert($key + $mappingValues + [
                'status' => true, 'created_at' => now(), 'created_by' => $request->user()->getKey(),
            ]);

            $audit->record($request->user(), 'notification.template.updated', NotificationTemplate::class, $record->id,
                $before, ['language' => $data['language'], 'user_type' => $data['user_type'], 'fields' => array_keys($data['mapping']), 'reason' => $reason]);
        }, 3);

        return $this->show($request, $template);
    }
}
