<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminCmsBlogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Mews\Purifier\Facades\Purifier;

final class AdminCmsBlogController extends Controller
{
    public function index(Request $request, AdminCmsBlogService $blogs): JsonResponse
    {
        return response()->json($blogs->blogs($request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['published', 'inactive'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ])));
    }

    public function revisions(Request $request, AdminCmsBlogService $blogs): JsonResponse
    {
        return response()->json($blogs->revisions($request->validate([
            'search' => ['sometimes', 'string', 'max:120'],
            'status' => ['sometimes', Rule::in(['draft', 'pending_approval', 'published', 'rejected'])],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ])));
    }

    public function show(Request $request, string $slug, AdminCmsBlogService $blogs): JsonResponse
    {
        return response()->json(['data' => $blogs->blogBySlug($slug)]);
    }

    public function showRevision(Request $request, string $revision, AdminCmsBlogService $blogs): JsonResponse
    {
        return response()->json(['data' => $blogs->revisionById($revision)]);
    }

    public function createRevision(Request $request, AdminCmsBlogService $blogs): JsonResponse
    {
        $currentBlogId = $request->input('operation') === 'update'
            ? DB::table('blogs')->where('slug', $request->input('blog_slug'))->whereNull('deleted_at')->value('id')
            : null;
        $data = $this->validatedRevision($request, creating: true, currentBlogId: $currentBlogId === null ? null : (int) $currentBlogId);
        return response()->json(['data' => $blogs->createDraft($request->user(), $data)], 201);
    }

    public function updateRevision(Request $request, string $revision, AdminCmsBlogService $blogs): JsonResponse
    {
        $current = DB::table('admin_cms_blog_revisions')->where('id', $revision)->first();
        abort_unless($current, 404);
        $data = $this->validatedRevision($request, creating: false, currentBlogId: $current->blog_id);
        return response()->json(['data' => $blogs->updateDraft($request->user(), $revision, $data)]);
    }

    public function submit(Request $request, string $revision, AdminCmsBlogService $blogs): JsonResponse
    {
        return response()->json(['data' => $blogs->submit($request->user(), $revision)]);
    }

    public function approve(Request $request, string $revision, AdminCmsBlogService $blogs): JsonResponse
    {
        $data = $request->validate(['review_note' => ['nullable', 'string', 'max:1000']]);
        return response()->json(['data' => $blogs->decide($request->user(), $revision, 'approve', $data['review_note'] ?? null)]);
    }

    public function reject(Request $request, string $revision, AdminCmsBlogService $blogs): JsonResponse
    {
        $data = $request->validate(['review_note' => ['required', 'string', 'min:5', 'max:1000']]);
        $data['review_note'] = trim($data['review_note']);
        abort_if(mb_strlen($data['review_note']) < 5, 422, 'Reviewer feedback must contain at least five non-space characters.');
        return response()->json(['data' => $blogs->decide($request->user(), $revision, 'reject', $data['review_note'])]);
    }

    private function validatedRevision(Request $request, bool $creating, ?int $currentBlogId = null): array
    {
        $slugRule = Rule::unique('blogs', 'slug');
        if ($currentBlogId !== null) $slugRule->ignore($currentBlogId);
        $data = $request->validate([
            ...($creating ? [
                'operation' => ['required', Rule::in(['create', 'update'])],
                'blog_slug' => ['nullable', 'string', 'max:255', Rule::exists('blogs', 'slug')->whereNull('deleted_at')],
            ] : []),
            'title' => ['required', 'string', 'max:255'], 'title_bn' => ['nullable', 'string', 'max:255'],
            'slug' => ['required', 'string', 'max:255', 'alpha_dash', $slugRule],
            'summary' => ['nullable', 'string', 'max:10000'], 'summary_bn' => ['nullable', 'string', 'max:10000'],
            'content' => ['required', 'string', 'max:1000000'], 'content_bn' => ['nullable', 'string', 'max:1000000'],
            'seo_title' => ['nullable', 'string', 'max:255'], 'seo_title_bn' => ['nullable', 'string', 'max:255'],
            'seo_description' => ['nullable', 'string', 'max:500'], 'seo_description_bn' => ['nullable', 'string', 'max:500'],
            'image_url' => ['nullable', 'string', 'max:255'], 'category' => ['nullable', 'string', 'max:128'],
            'category_bn' => ['nullable', 'string', 'max:128'],
            'tags' => ['sometimes', 'array', 'max:30'], 'tags.*' => ['string', 'max:64', 'distinct'],
            'tags_bn' => ['sometimes', 'array', 'max:30'], 'tags_bn.*' => ['string', 'max:64', 'distinct'],
            'author_name' => ['required', 'string', 'max:191'], 'author_avatar' => ['nullable', 'string', 'max:255'],
            'reading_time' => ['required', 'integer', 'min:1', 'max:600'],
            'is_featured' => ['sometimes', 'boolean'], 'publish_status' => ['required', 'boolean'],
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
        ]);
        foreach (['title', 'title_bn', 'slug', 'category', 'category_bn', 'author_name', 'reason', 'seo_title', 'seo_title_bn'] as $field) {
            if (isset($data[$field])) $data[$field] = trim($data[$field]);
        }
        foreach (['seo_title', 'seo_title_bn', 'seo_description', 'seo_description_bn'] as $field) {
            if (isset($data[$field])) $data[$field] = trim(strip_tags($data[$field]));
        }
        abort_if(mb_strlen($data['title']) < 2 || mb_strlen($data['reason']) < 5, 422, 'Title and reason must contain meaningful text.');
        if ($creating) {
            abort_if(($data['operation'] === 'create') !== empty($data['blog_slug']), 422, 'Create revisions cannot reference a blog; update revisions must reference one.');
        }
        $data['content'] = Purifier::clean($data['content']);
        $data['content_bn'] = isset($data['content_bn']) ? Purifier::clean($data['content_bn']) : null;
        $data['publish_status'] = (bool) $data['publish_status'];
        $data['is_featured'] = (bool) ($data['is_featured'] ?? false);
        $data['category'] = trim((string) ($data['category'] ?? '')) ?: 'General';
        foreach (['image_url', 'author_avatar'] as $field) {
            if (! empty($data[$field])) {
                $scheme = parse_url($data[$field], PHP_URL_SCHEME);
                abort_if(($scheme !== null && ! in_array(strtolower($scheme), ['http', 'https'], true))
                    || ($scheme === null && (! str_starts_with($data[$field], '/') || str_starts_with($data[$field], '//'))),
                    422, 'Artwork must use an HTTP(S) URL or an application-relative path.');
            }
        }
        $data['tags'] = array_values(array_unique(array_map('trim', $data['tags'] ?? [])));
        $data['tags_bn'] = array_values(array_unique(array_map('trim', $data['tags_bn'] ?? [])));
        abort_if(! $data['tags'] && array_key_exists('tags', $request->all()) && $request->input('tags') !== [], 422, 'Tags cannot contain blank entries only.');

        return $data;
    }
}
